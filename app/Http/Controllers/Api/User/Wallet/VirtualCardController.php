<?php

namespace App\Http\Controllers\Api\User\Wallet;

use App\Jobs\SyncVirtualCard;
use App\Models\VirtualCard;
use App\Models\VirtualCardProfile;
use App\Services\Issuing\Airwallex;
use App\Services\Issuing\AirwallexUnavailable;
use App\Services\Issuing\CardOrders;
use App\Services\Wallet\WalletPostingService;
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
    ) {}

    public function index(Request $request, WalletPostingService $ledger): JsonResponse
    {
        $this->available();
        $user = $request->user();
        $wallet = $user->wallet()->firstOrFail();
        $cards = VirtualCard::where('user_id', $user->id)->latest()->orderByDesc('id')->get();
        $mode = $this->settings->airwallex_mode;
        $used = $cards->where('provider_mode', $mode)->whereNotIn('status', VirtualCard::TERMINAL)->count();
        $config = $this->settings->profile($mode);
        $holder = VirtualCardProfile::where('user_id', $user->id)->where('provider_mode', $mode)->value('status');

        return $this->response([
            'cards' => $cards->map(fn (VirtualCard $card) => $this->cardData($card)),
            'ordering' => $this->settings->ordering(),
            'provider_mode' => $mode,
            'eligible_wallet' => $wallet->currency === 'USD' && ! $wallet->payment_review_required,
            'fee_cents' => $config['fee_cents'],
            'replacement_fee_cents' => $config['replacement_fee_cents'],
            'max_limit_cents' => $config['limit_cents'],
            'max_cards' => $config['max_cards'],
            'used_slots' => $used,
            'available_cents' => $wallet->currency === 'USD' ? $ledger->availableCents($wallet) : 0,
            'needs_holder' => ! $holder || $holder === 'rejected',
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->available();
        $data = $request->validate([
            'request_id' => ['required', 'uuid'],
            'provider_mode' => ['sometimes', Rule::in(VirtualCardSettings::MODES)],
            'nickname' => ['required', 'string', 'max:50'],
            'purpose' => ['required', Rule::in(['shopping', 'subscriptions', 'business', 'other'])],
            'fee_cents' => ['required', 'integer', 'min:0'],
            ...$this->limitRules(),
            'holder' => ['sometimes', 'array:first_name,last_name,date_of_birth,country,city,line1,postcode,state,consent'],
            'holder.first_name' => ['required_with:holder', 'string', 'max:50', "regex:/^[A-Za-z][A-Za-z .'-]*$/D"],
            'holder.last_name' => ['required_with:holder', 'string', 'max:50', "regex:/^[A-Za-z][A-Za-z .'-]*$/D"],
            'holder.date_of_birth' => ['required_with:holder', 'date_format:Y-m-d', 'before:today'],
            'holder.country' => ['required_with:holder', 'regex:/^[A-Z]{2}$/D'],
            'holder.city' => ['required_with:holder', 'string', 'max:100'],
            'holder.line1' => ['required_with:holder', 'string', 'max:150'],
            'holder.postcode' => ['required_with:holder', 'string', 'max:24'],
            'holder.state' => ['nullable', 'string', 'max:100'],
            'holder.consent' => ['required_with:holder', 'accepted'],
        ]);
        $card = $this->orders->create($request->user(), $data);
        if ($card->status === 'processing') {
            SyncVirtualCard::dispatch($card->id);
        }

        return $this->response($this->cardData($card->refresh()), 202);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $card = $this->owned($request, $id);
        $data = $this->cardData($card);
        $data['remaining_cents'] = null;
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
                $limit = collect($limits['limits'] ?? [])->firstWhere('interval', $card->interval);
                if (($limits['currency'] ?? null) === 'USD' && isset($limit['remaining'])) {
                    $data['remaining_cents'] = (int) round($limit['remaining'] * 100);
                }
            } catch (AirwallexUnavailable) {
                // Show the last confirmed limit while the remaining amount is unavailable.
            }
        }

        return $this->response($data);
    }

    public function activity(Request $request, string $id): JsonResponse
    {
        $card = $this->owned($request, $id);
        $items = DB::table('virtual_card_transactions')->where('card_id', $card->id)
            ->orderByDesc('occurred_at')->orderByDesc('id')->simplePaginate(20, [
                'id', 'merchant', 'status', 'currency', 'amount_cents', 'credited_cents', 'occurred_at',
            ]);

        return $this->response(['items' => $items->items(), 'has_more' => $items->hasMorePages()]);
    }

    public function reveal(Request $request, string $id): JsonResponse
    {
        $card = $this->owned($request, $id);
        $request->validate(['current_password' => ['required', 'string', 'max:512', 'current_password']]);
        abort_unless($card->provider_id && $card->status === 'active', 409, __('virtual_cards.action_unavailable'));
        $result = $this->provider(fn () => $this->airwallex->request('POST', 'pantokens/create', [
            'card_id' => $card->provider_id,
        ], $card->provider_mode));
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
            'action' => ['required', Rule::in(['freeze', 'unfreeze', 'cancel'])],
            'confirm' => ['accepted_if:action,cancel'],
        ]);
        $status = ['freeze' => 'INACTIVE', 'unfreeze' => 'ACTIVE', 'cancel' => 'CLOSED'][$data['action']];
        $card = $this->provider(fn () => $this->orders->change($card, ['card_status' => $status]));

        return $this->response($this->cardData($card));
    }

    public function limits(Request $request, string $id): JsonResponse
    {
        $card = $this->owned($request, $id);
        abort_unless($card->provider_id && in_array($card->status, ['active', 'inactive'], true), 409, __('virtual_cards.action_unavailable'));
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

        return VirtualCard::where('user_id', $request->user()->id)->findOrFail($id);
    }

    private function cardData(VirtualCard $card): array
    {
        return $card->only(['id', 'provider_mode', 'nickname', 'purpose', 'status', 'fee_cents', 'last_four', 'brand',
            'name_on_card', 'limit_cents', 'interval', 'created_at'])
            + ['message' => $card->issue ? __("virtual_cards.{$card->issue}") : null, 'replace_available' => false];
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
