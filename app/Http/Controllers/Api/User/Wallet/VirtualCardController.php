<?php

namespace App\Http\Controllers\Api\User\Wallet;

use App\Jobs\SyncVirtualCard;
use App\Models\VirtualCard;
use App\Services\World\WorldService;
use App\Services\Issuing\Airwallex;
use App\Services\Issuing\AirwallexUnavailable;
use App\Services\Issuing\CardOrders;
use App\Services\Issuing\CardBudgets;
use App\Services\Issuing\CompanyCards;
use App\Settings\VirtualCardSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class VirtualCardController
{
    public function __construct(
        private VirtualCardSettings $settings,
        private Airwallex $airwallex,
        private CardOrders $orders,
        private CardBudgets $budgets,
        private CompanyCards $company,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->available();
        $user = $request->user();
        $wallet = $user->wallet()->firstOrFail();
        $cards = VirtualCard::where('user_id', $user->id)->where('wallet_id', $wallet->id)->latest()->orderByDesc('id')->get();
        $mode = $this->settings->airwallex_mode;
        $config = $this->settings->profile($mode);
        $memberIssue = $this->company->membershipIssue($user, $mode);
        $eligible = $memberIssue === null;
        $walletReady = $wallet->currency === 'USD' && !$wallet->payment_review_required;
        $available = $walletReady ? $this->company->available($wallet, $mode) : 0;
        $state = $this->settings->orderingState($mode);
        $ordering = $state['ordering'];
        $maximum = $config['funding'] === 'linked' ? 1 : $config['max_cards'];
        $active = $cards->where('provider_mode', $mode)->whereNotIn('status', VirtualCard::TERMINAL);
        $used = $active->count();
        $reason = match (true) {
            !$ordering && $state['enabled'] && $state['funding_allowed'] && $state['company_ready']
                && !$state['provider_ready'] => 'issuer_check_pending',
            !$ordering && $state['enabled'] && $config['funding'] === 'linked'
                && !$state['funding_allowed'] => 'linked_paused',
            !$ordering => 'ordering_closed',
            $active->contains('status', 'processing') => 'order_processing',
            $used >= $maximum => 'quota',
            $config['funding'] === 'remote' && $active->containsStrict('funded_limit_cents', 0) => 'legacy_card',
            !$eligible => $memberIssue,
            !$walletReady => 'wallet_ineligible',
            $available < $config['company_fee_cents'] => 'balance_low',
            default => null,
        };

        abort_if($cards->contains(fn ($card) => !$this->settings->matchesIssuer($card->provider_mode, $card->issuer_account)), 409);

        $countries = $eligible ? app(WorldService::class)->setLocale('en')->countries() : [];

        return $this->response([
            'cards' => $cards->map(fn (VirtualCard $card) => $this->cardData($card)),
            'ordering' => $ordering,
            'order_blocker' => $reason,
            'order_message' => $reason ? __('virtual_cards.'.$reason) : null,
            'can_apply' => $reason === null,
            'member_issue' => $memberIssue,
            'eligible_member' => $eligible,
            'funding' => $config['funding'],
            'draft' => $eligible ? $this->company->draft($request) : null,
            'countries' => $countries,
            'billing_defaults' => $eligible ? $this->company->billingDefaults($request, $countries) : null,
            'provider_mode' => $mode,
            'eligible_wallet' => $walletReady,
            'fee_cents' => $config['company_fee_cents'],
            'replacement_fee_cents' => $config['replacement_fee_cents'],
            'max_limit_cents' => $config['company_limit_cents'],
            'max_cards' => $maximum,
            'used_slots' => $used,
            'available_cents' => $available,
        ]);
    }

    public function draft(Request $request, WorldService $world): JsonResponse
    {
        $this->available();
        if (is_array($request->input('billing'))) {
            $request->merge(['billing' => ['name' => trim($request->user()->name)] + $request->input('billing')]);
        }
        [$postcode, $hint] = match ($request->input('billing.country')) {
            'BD' => ['/^\d{4}$/D', 'postcode_bd'],
            'US' => ['/^\d{5}(-\d{4})?$/D', 'postcode_us'],
            'IN' => ['/^\d{6}$/D', 'postcode_in'],
            default => ['/^[a-zA-Z0-9][a-zA-Z0-9 -]{0,15}$/D', 'postcode_format'],
        };
        $data = $request->validate([
            'budget_cents' => $this->settings->profile()['funding'] === 'reserved'
                ? ['required', 'integer', 'min:1', 'max:'.$this->settings->profile()['company_limit_cents']]
                : ['prohibited'],
            'billing' => ['required', 'array:name,country,line1,line2,state,city,postcode'],
            'billing.name' => ['required', 'string', 'max:50', "regex:/^[A-Za-z][A-Za-z .'-]+$/D"],
            'billing.country' => ['required', 'string', Rule::in($world->setLocale('en')->getCountryKeys())],
            'billing.line1' => ['required', 'string', 'max:100', 'regex:/^[ -~]+$/D'],
            'billing.line2' => ['nullable', 'string', 'max:100', 'regex:/^[ -~]+$/D'],
            'billing.city' => ['required', 'string', 'max:80', 'regex:/^[ -~]+$/D'],
            'billing.state' => ['nullable', 'required_if:billing.country,BD,US,IN,CA,AU', 'string', 'max:80', 'regex:/^[ -~]+$/D'],
            'billing.postcode' => ['nullable', 'required_unless:billing.country,AE,HK,MO', 'string', 'regex:'.$postcode],
        ], [
            'billing.name.*' => __('virtual_cards.profile_name_required'),
            'billing.postcode.regex' => __('virtual_cards.'.$hint),
        ], [
            'billing' => __('virtual_cards.dialog_billing'),
            'billing.name' => __('virtual_cards.name'),
            'billing.country' => __('virtual_cards.country'),
            'billing.line1' => __('virtual_cards.line1'),
            'billing.line2' => __('virtual_cards.line2'),
            'billing.city' => __('virtual_cards.city'),
            'billing.state' => __('virtual_cards.state'),
            'billing.postcode' => __('virtual_cards.postcode'),
        ]);

        return $this->response($this->company->saveDraft($request, $data));
    }

    public function store(Request $request): JsonResponse
    {
        $this->available();
        $data = $request->validate([
            'request_id' => ['required', 'uuid'],
            'budget_cents' => ['prohibited'], 'fee_cents' => ['prohibited'], 'limit_cents' => ['prohibited'], 'holder' => ['prohibited'],
            'provider_mode' => ['prohibited'], 'wallet_id' => ['prohibited'], 'user_id' => ['prohibited'],
        ]);
        $card = $this->orders->create($request, $data['request_id']);
        if ($card->status === 'processing') {
            try {
                SyncVirtualCard::dispatch($card->id);
            } catch (\Throwable $error) {
                // The order and hold already committed. Reconciliation owns the retry.
                report($error);
            }
        }

        return $this->response($this->cardData($card->refresh()), 202);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $card = $this->owned($request, $id);
        $data = $this->cardData($card);
        if ($card->provider_mode === 'live' && $card->issuer_account && config('issuing.live.monitor_balance')) {
            $data['funding_health'] = cache()->get('issuing:health:'.hash('sha256', $card->issuer_account), 'unknown');
        }
        $data['remaining_cents'] = null;
        $providerBalance = null;
        if ($card->funded_limit_cents > 0) {
            $data['budget_cents'] = $this->budgets->balance($card);
            $data['budget_pending'] = CardBudgets::pending($card->id);
            $data['moves'] = DB::table('virtual_card_moves')->where('wallet_id', $card->wallet_id)
                ->where(fn ($q) => $q->where('from_card', $card->id)->orWhere('to_card', $card->id))
                ->latest('created_at')->limit(10)->get(['id', 'from_card', 'to_card', 'amount_cents', 'phase', 'created_at']);
        }
        $utc = now('UTC');
        $data['resets_at'] = match ($card->interval) {
            'DAILY' => $utc->addDay()->startOfDay()->toIso8601String(),
            'WEEKLY' => $utc->next('Monday')->startOfDay()->toIso8601String(),
            'MONTHLY' => $utc->startOfMonth()->addMonth()->toIso8601String(),
            default => null,
        };
        if ($card->provider_id && $card->status === 'active' && $this->settings->configured($card->provider_mode)) {
            try {
                $limits = $this->airwallex->request('GET', 'cards/'.rawurlencode($card->provider_id).'/limits', mode: $card->provider_mode);
                $providerBalance = CardBudgets::remaining($limits);
                $limit = collect($limits['limits'] ?? [])->firstWhere('interval', $card->interval);
                if (($limits['currency'] ?? null) === 'USD' && isset($limit['remaining'])) {
                    $data['remaining_cents'] = (int) round($limit['remaining'] * 100);
                }
            } catch (AirwallexUnavailable) {
                // Show the last confirmed limit while the remaining amount is unavailable.
            }
        }

        $wallet = $request->user()->wallet()->firstOrFail();
        // A previously issued card can belong to a different mode than new orders.
        $data['available_cents'] = $wallet->currency === 'USD' ? $this->company->available($wallet, $card->provider_mode) : 0;
        if ($card->issuer_account && $card->funded_limit_cents === null && $data['remaining_cents'] !== null) {
            $data['remaining_cents'] = min($data['remaining_cents'], $this->company->monthlyRemaining($card));
        }
        $data['spendable_cents'] = $data['remaining_cents'] === null ? null : max(0, min(
            $data['remaining_cents'], $data['available_cents']
        ));
        if ($card->funded_limit_cents === 0) {
            $data['spendable_cents'] = $providerBalance === null || $data['remaining_cents'] === null
                ? null : max(0, min($data['remaining_cents'], $data['available_cents'], $providerBalance));
        }
        if ($card->funded_limit_cents > 0) {
            $data['spendable_cents'] = $providerBalance === null || $data['remaining_cents'] === null || $data['budget_pending']
                ? null : max(0, min($data['remaining_cents'], $providerBalance, $data['budget_cents']));
        }
        if ($data['status'] !== 'active' || $card->issue || $card->freeze_requested || $wallet->currency !== 'USD' || $wallet->payment_review_required
            || ($card->issuer_account && ! $this->company->eligible($request->user(), $card->provider_mode))) {
            $data['spendable_cents'] = 0;
        }
        $data['billing'] = $card->billing;
        $data['monthly'] = DB::table('virtual_card_transactions')->where('card_id', $card->id)
            ->where('period', '>=', now('UTC')->startOfMonth()->subMonths(11)->format('Y-m'))
            ->groupBy('period')->orderBy('period')->selectRaw('period, SUM(debited_cents) AS spent')->pluck('spent', 'period');

        return $this->response($data);
    }

    public function activity(Request $request, string $id): JsonResponse
    {
        $card = $this->owned($request, $id);
        $filters = $request->validate(['search' => ['nullable', 'string', 'max:80'],
            'status' => ['nullable', 'in:AUTHORIZED,CLEARED,REVERSED,DECLINED,REFUNDED,EXPIRED,VERIFIED']]);
        $items = DB::table('virtual_card_transactions')->where('card_id', $card->id)
            ->when($filters['search'] ?? null, fn ($q, $term) => $q->where('merchant', 'like', '%'.$term.'%'))
            ->when($filters['status'] ?? null, fn ($q, $status) => $status === 'REFUNDED'
                ? $q->where('credited_cents', '>', 0) : $q->where('status', $status))
            ->orderByDesc('occurred_at')->orderByDesc('id')->simplePaginate(20, [
                'id', 'merchant', 'status', 'currency', 'amount_cents', 'debited_cents', 'credited_cents', 'occurred_at', 'issue', 'receipt_details',
            ]);

        $holds = DB::table('virtual_card_reservations')->where('card_id', $card->id)
            ->whereIn('reference', $items->getCollection()->map(fn ($item) => 'spend:'.$item->id))
            ->pluck('held_cents', 'reference');
        foreach ($items as $item) {
            $item->details = json_decode($item->receipt_details ?? '{}', true);
            unset($item->receipt_details);
            $item->pending_cents = (int) ($holds['spend:'.$item->id] ?? 0);
        }

        return $this->response(['items' => $items->items(), 'has_more' => $items->hasMorePages()]);
    }

    public function reveal(Request $request, string $id): JsonResponse
    {
        $card = $this->owned($request, $id);
        $prefetch = $request->boolean('prefetch');
        abort_unless($card->provider_id && $card->status === 'active', 409, __('virtual_cards.action_unavailable'));
        abort_if($card->freeze_requested || ($card->issuer_account && ! $this->company->eligible($request->user(), $card->provider_mode)), 403);
        abort_if($prefetch && ! $card->issuer_account, 403);
        $this->company->audit($request, $card, $prefetch ? 'prefetch' : 'reveal');

        // Airwallex permits direct details for non-personalized cards. Verify the
        // issuer's card type on every reveal; never use this path for personal cards.
        if ($card->issuer_account) {
            try {
                $providerCard = $this->airwallex->request('GET', 'cards/'.rawurlencode($card->provider_id), mode: $card->provider_mode);
                if (($providerCard['is_personalized'] ?? null) === false
                    && ($providerCard['card_status'] ?? null) === 'ACTIVE') {
                    $details = $this->airwallex->request('GET', 'cards/'.rawurlencode($card->provider_id).'/details', mode: $card->provider_mode);
                    $number = (string) ($details['card_number'] ?? '');
                    $cvv = (string) ($details['cvv'] ?? '');
                    $month = $details['expiry_month'] ?? null;
                    $year = $details['expiry_year'] ?? null;
                    abort_unless(preg_match('/^[0-9]{12,19}$/D', $number)
                        && substr($number, -4) === $card->last_four
                        && preg_match('/^[0-9]{3,4}$/D', $cvv)
                        && is_numeric($month) && (int) $month >= 1 && (int) $month <= 12
                        && is_numeric($year) && (int) $year >= (int) now()->year, 502, __('virtual_cards.reveal_unavailable'));

                    return $this->response([
                        'kind' => 'direct',
                        'number' => $number,
                        'cvv' => $cvv,
                        'expiry_month' => (int) $month,
                        'expiry_year' => (int) $year,
                        'expires_at' => now()->addMinute()->toIso8601String(),
                    ]);
                }
            } catch (AirwallexUnavailable) {
                // A card without direct-details access may still have PAN delegation.
            }
        }

        if ($prefetch) {
            return $this->response(['kind' => 'unavailable']);
        }

        try {
            $result = $this->airwallex->request('POST', 'pantokens/create', [
                'card_id' => $card->provider_id,
            ], $card->provider_mode);
        } catch (AirwallexUnavailable $error) {
            abort($error->status === 403 ? 502 : ($error->rejected ? 422 : 503),
                __($error->status === 403 ? 'virtual_cards.pan_access_denied' : 'virtual_cards.provider_unavailable'));
        }
        abort_unless(is_string($result['token'] ?? null) && filled($result['token']), 502, __('virtual_cards.provider_unavailable'));

        return $this->response([
            'url' => 'https://airwallex.com/issuing/pci/v2/'.rawurlencode($card->provider_id).'/details#'
                .rawurlencode(json_encode(['token' => $result['token']])),
            'expires_at' => $result['expires_at'] ?? now()->addMinute()->toIso8601String(),
        ]);
    }

    public function status(Request $request, string $id): JsonResponse
    {
        $card = $this->owned($request, $id);
        abort_unless($card->provider_id && $card->status !== 'processing', 409, __('virtual_cards.action_unavailable'));
        $data = $request->validate([
            'action' => ['required', Rule::in(['freeze', 'unfreeze', 'cancel', 'reorder'])],
            'confirm' => ['accepted_if:action,cancel', 'accepted_if:action,reorder'],
            'replacement_acknowledged' => ['accepted_if:action,reorder'],
            'quoted_fee' => ['required_if:action,reorder', 'integer', 'min:0'],
        ]);
        if ($data['action'] !== 'freeze') {
            $request->validate(['current_password' => ['required', 'string', 'max:512', 'current_password']]);
        }
        if ($data['action'] === 'unfreeze' && $card->issuer_account) {
            abort_if($card->issue, 409, __('virtual_cards.'.$card->issue));
            abort_unless($this->company->eligible($request->user(), $card->provider_mode), 403, __('virtual_cards.action_unavailable'));
        }
        if ($data['action'] === 'reorder') {
            $mode = $card->provider_mode;
            $wallet = $request->user()->wallet()->firstOrFail();
            abort_unless($this->canReorder($card) && $this->company->eligible($request->user(), $mode)
                && $wallet->currency === 'USD' && !$wallet->payment_review_required
                && (int) $data['quoted_fee'] === $this->settings->profile($mode)['company_fee_cents']
                && $this->company->available($wallet, $mode) + $this->budgets->balance($card) >= (int) $data['quoted_fee']
                && !CardBudgets::pending($card->id) && !$this->company->draft($request)
                && !VirtualCard::where('user_id', $card->user_id)->where('provider_mode', $mode)
                    ->where('status', 'processing')->exists(), 409, __('virtual_cards.action_unavailable'));
        }
        $this->company->audit($request, $card, $data['action']);
        $status = ['freeze' => 'INACTIVE', 'unfreeze' => 'ACTIVE', 'cancel' => 'CLOSED', 'reorder' => 'CLOSED'][$data['action']];
        $card = $this->provider(fn () => $this->orders->change($card, ['card_status' => $status]));

        return $this->response($this->cardData($card));
    }

    public function move(Request $request, string $id): JsonResponse
    {
        $card = $this->owned($request, $id);
        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:512', 'current_password'],
            'request_id' => ['required', 'uuid'],
            'direction' => ['required', 'in:add,return,transfer'],
            'amount_cents' => ['required', 'integer', 'min:1', 'max:500000'],
            'destination' => ['required_if:direction,transfer', 'prohibited_unless:direction,transfer', 'uuid'],
        ]);
        $result = $this->budgets->move($request, $card, $data);
        $pending = in_array($result, ['reduce', 'increase'], true);
        return $this->response(['phase' => $pending ? 'pending' : $result], $pending ? 202 : 200);
    }

    public function limits(Request $request, string $id): JsonResponse
    {
        $card = $this->owned($request, $id);
        abort_unless($card->provider_id && in_array($card->status, ['active', 'inactive'], true), 409, __('virtual_cards.action_unavailable'));
        abort_if($card->issuer_account, 409, __('virtual_cards.limit_invalid'));
        $data = $request->validate($this->limitRules($card->provider_mode));
        $card = $this->provider(fn () => $this->orders->change($card, [
            'authorization_controls' => CardOrders::controls((int) $data['limit_cents'], $data['interval'], $this->settings->profile($card->provider_mode)['limit_currency']),
        ]));

        return $this->response($this->cardData($card));
    }

    private function limitRules(?string $mode = null): array
    {
        return [
            'limit_cents' => ['required', 'integer', 'min:1', 'max:'.($mode === null ? 10000000 : $this->settings->profile($mode)['limit_cents'])],
            'interval' => ['required', Rule::in(VirtualCard::INTERVALS)],
        ];
    }

    private function available(): void
    {
        abort_unless(VirtualCardSettings::available() && config('wallet.enabled'), 404);
    }

    private function owned(Request $request, string $id): VirtualCard
    {
        $this->available();

        $card = VirtualCard::where('user_id', $request->user()->id)
            ->where('wallet_id', $request->user()->wallet()->firstOrFail()->id)->findOrFail($id);
        abort_if(!$this->settings->matchesIssuer($card->provider_mode, $card->issuer_account), 409);

        return $card;
    }

    private function canReorder(VirtualCard $card): bool
    {
        return $card->issuer_account && $this->settings->airwallex_mode === $card->provider_mode
            && $this->settings->ordering() && !$card->issue && in_array($card->status, ['active', 'inactive'], true)
            && !($card->freeze_requested && $card->status === 'active');
    }

    private function cardData(VirtualCard $card): array
    {
        $status = $card->freeze_requested && $card->status === 'active' ? 'freezing' : $card->status;

        return ['reserved' => $card->funded_limit_cents > 0, 'wallet_linked' => $card->funded_limit_cents === 0,
            'company' => (bool) $card->issuer_account, 'issue' => $card->issue, 'status' => $status] + $card->only(['id', 'provider_mode', 'nickname', 'purpose', 'status', 'fee_cents', 'last_four', 'brand',
            'name_on_card', 'limit_cents', 'interval', 'created_at'])
            + ['message' => $card->issue ? __("virtual_cards.{$card->issue}") : null, 'replace_available' => $this->canReorder($card)];
    }

    private function provider(callable $callback): mixed
    {
        try {
            return $callback();
        } catch (AirwallexUnavailable $error) {
            abort($error->rejected ? 422 : 503, $error->getMessage());
        }
    }

    private function response(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $data], $status)->header('Cache-Control', 'private, no-store');
    }
}
