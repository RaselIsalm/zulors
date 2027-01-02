<?php

namespace App\Services\Issuing;

use App\Events\Wallet\CardChanged;
use App\Enums\Wallet\TransactionDirection;
use App\Enums\Wallet\TransactionType;
use App\Models\User;
use App\Models\VirtualCard;
use App\Models\VirtualCardProfile;
use App\Models\Wallet;
use App\Services\Wallet\WalletPostingService;
use App\Services\Wallet\LinkedWalletDebits;
use App\Settings\VirtualCardSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class CardOrders
{
    public function __construct(
        private VirtualCardSettings $settings,
        private Airwallex $airwallex,
        private CardReservations $reservations,
        private WalletPostingService $ledger,
        private CompanyCards $company,
        private CardBudgets $budgets,
    ) {}

    public function create(Request $request, string $requestId): VirtualCard
    {
        $user = $request->user();

        return DB::transaction(function () use ($request, $user, $requestId) {
            $wallet = $user->wallet()->lockForUpdate()->firstOrFail();
            $cards = VirtualCard::where('user_id', $user->id)->where('wallet_id', $wallet->id);
            $existing = (clone $cards)->where('client_request_id', $requestId)->first();
            if ($existing) {
                abort_if(!$this->settings->matchesIssuer($existing->provider_mode, $existing->issuer_account), 409);
                return $existing;
            }
            $mode = $this->settings->airwallex_mode;
            $config = $this->settings->profile($mode);
            $input = $this->company->draft($request, $requestId);
            $this->check($input && $input['wallet_id'] === $wallet->id && $input['issuer_account'] === $config['account_id'],
                'request_id', 'expired_review');
            $blocker = $this->company->orderAccess($user, $mode);
            if ($blocker) {
                abort(403, __('virtual_cards.'.$blocker));
            }
            $active = $cards->where('provider_mode', $mode)->whereNotIn('status', VirtualCard::TERMINAL);
            abort_if((clone $active)->whereNotNull('issuer_account')->where('issuer_account', '!=', '')
                ->where('issuer_account', '!=', $config['account_id'])->exists(), 409);
            $this->check(! (clone $active)->where('status', 'processing')->exists(), 'request_id', 'order_processing');
            $this->check($active->count() < VirtualCard::MAX_OPEN_PER_USER, 'request_id', 'quota');
            $this->check($input['fee_cents'] === $config['company_fee_cents'] && $input['limit_cents'] === $config['company_limit_cents'],
                'request_id', 'expired_review');
            $budget = $input['budget_cents'] ?? null;
            $this->check(match ($config['funding']) {
                'reserved' => $budget > 0 && $budget <= $input['limit_cents'],
                'linked' => $budget === null,
                default => $budget === null,
            }, 'request_id', 'expired_review');
            $this->check($wallet->currency === 'USD' && ! $wallet->payment_review_required
                && $this->company->available($wallet, $mode) >= $input['fee_cents'] + (int) $budget,
                'fee_cents', $budget === null ? 'balance_low' : 'budget_invalid');

            $owner = ['user_id' => $user->id, 'provider_mode' => $mode, 'issuer_account' => $config['account_id']];
            $profile = VirtualCardProfile::firstOrCreate($owner, [
                'submission' => ['type' => 'DELEGATE', 'email' => $user->email],
                'status' => 'queued', 'consented_at' => now(),
            ]);
            $this->check(($profile->submission['email'] ?? null) === $user->email
                && ! in_array($profile->status, ['incomplete', 'disabled', 'deleted', 'rejected'], true), 'holder', 'holder_review');
            $card = VirtualCard::create($owner + [
                'id' => (string) Str::uuid(), 'wallet_id' => $wallet->id, 'wallet_posting' => $mode === 'live',
                'client_request_id' => $requestId, 'status' => 'processing', 'nickname' => $input['nickname'],
                'funded_limit_cents' => $config['funding'] === 'linked' ? 0 : $budget,
                'purpose' => 'business', 'billing' => $input['billing'], 'limit_cents' => $input['limit_cents'],
                'interval' => 'MONTHLY', 'fee_cents' => $input['fee_cents'], 'program' => ['purpose' => 'COMMERCIAL'],
            ]);
            $this->reservations->set($wallet, $card, 'fee:'.$card->id, $card->fee_cents);
            if ($budget !== null && $config['funding'] === 'reserved') {
                $this->reservations->set($wallet, $card, 'budget:'.$card->id, $budget);
            }
            DB::table('virtual_card_drafts')->where('id', $requestId)->delete();
            $this->company->audit($request, $card, 'order');

            return $card;
        }, 3);
    }

    public function sync(VirtualCard $card): void
    {
        if (! $this->settings->configured($card->provider_mode)) {
            return;
        }
        Cache::lock('virtual-card:'.$card->id, 180)->get(function () use ($card) {
            $card->refresh();
            if (!$this->settings->matchesIssuer($card->provider_mode, $card->issuer_account)
                || !Wallet::where('user_id', $card->user_id)->whereKey($card->wallet_id)->exists()) {
                return;
            }
            try {
                if (($card->issuer_account || $card->funded_limit_cents !== null) && $card->provider_id && $card->status === 'active') {
                    $owner = User::find($card->user_id);
                    $wallet = Wallet::find($card->wallet_id);
                    if (!$owner || !$wallet || (int) $wallet->user_id !== (int) $card->user_id
                        || !$this->company->eligible($owner, $card->provider_mode)
                        || $wallet->payment_review_required || $wallet->currency !== 'USD') {
                        $card->update(['freeze_requested' => true]);
                    }
                }
                if ($card->funded_limit_cents > 0 && CardBudgets::pending($card->id) && !$card->freeze_requested) return;
                if ($card->provider_id) {
                    $this->apply($card, $this->airwallex->request('GET', 'cards/'.rawurlencode($card->provider_id), mode: $card->provider_mode));
                } elseif ($card->status === 'processing') {
                    $this->issue($card);
                    // The create response already confirmed the new limit. Skip redundant reads.
                    if ($card->funded_limit_cents === 0 && $card->provider_mode === 'live'
                        && $card->status === 'active' && !$card->issue && !$card->freeze_requested
                        && !$card->limit_request_id) return;
                }
                $card->refresh();
                try {
                    if ($card->funded_limit_cents === 0 && $card->provider_id && !in_array($card->status, VirtualCard::TERMINAL, true)) {
                        $this->syncLinkedLimit($card);
                    }
                } finally {
                    $card->refresh();
                    // If the issuer did not confirm the zero-spend block, fail closed.
                    if ($card->status === 'active' && !$card->freeze_requested && $card->limit_request_id
                        && (int) $card->limit_target_cents === 0 && !LinkedWalletDebits::pending($card->id)) {
                        $card->update(['freeze_requested' => true, 'wallet_auto_frozen' => true]);
                    }
                    // A failed limit read must not prevent a requested issuer freeze.
                    if ($card->provider_id && $card->freeze_requested
                        && in_array($card->status, ['active', 'processing'], true)) {
                        $response = $this->airwallex->request('POST', 'cards/'.rawurlencode($card->provider_id).'/update',
                            ['card_status' => 'INACTIVE', 'request_id' => (string) Str::uuid()], $card->provider_mode);
                        $this->apply($card, $response);
                    }
                }
                if ($card->funded_limit_cents === 0 && in_array($card->status, VirtualCard::TERMINAL, true)) {
                    LinkedWalletDebits::cancelClosed($card);
                }
                $this->budgets->releaseClosed($card);
            } catch (AirwallexUnavailable) {
                $card->update(['last_synced_at' => now()]);
            }
        });
    }

    private static function spendingBlocked(array $provider): bool
    {
        foreach ($provider['authorization_controls']['blocked_transaction_usages'] ?? [] as $rule) {
            if (($rule['transaction_scope'] ?? null) === 'ALL_TRANSACTIONS'
                && ($rule['usage_scope'] ?? null) === 'ALL') return true;
        }
        return false;
    }

    private static function linkedMatches(array $provider, VirtualCard $card, int $target): bool
    {
        return $target >= 0 && CardBudgets::matches($provider, $card, max(1, $target))
            && self::spendingBlocked($provider) === ($target === 0);
    }

    private function syncLinkedLimit(VirtualCard $card): bool
    {
        $wallet = Wallet::where('user_id', $card->user_id)->findOrFail($card->wallet_id);
        $intent = LinkedWalletDebits::pending($card->id);
        $owner = User::find($card->user_id);
        if (!$owner || !$this->company->eligible($owner, $card->provider_mode)
            || $wallet->payment_review_required || $wallet->currency !== 'USD') {
            $card->update(['freeze_requested' => true, 'wallet_auto_frozen' => false]);
            return false;
        }
        $available = min($card->limit_cents, $this->company->available($wallet, $card->provider_mode));
        $path = 'cards/'.rawurlencode($card->provider_id);
        $limits = $this->airwallex->request('GET', $path.'/limits', mode: $card->provider_mode);
        $remaining = CardBudgets::remaining($limits);
        $provider = $this->airwallex->request('GET', $path, mode: $card->provider_mode);
        $repairingOrder = $card->status === 'processing' && $card->issue === 'issuer_limit_unconfirmed';
        if ($card->status === 'processing' && (!$repairingOrder || ($provider['card_status'] ?? null) !== 'INACTIVE')) {
            return false;
        }
        $current = CardActivity::cents(collect($provider['authorization_controls']['transaction_limits']['limits'] ?? [])
            ->firstWhere('interval', 'ALL_TIME')['amount'] ?? null);
        if ($remaining === null || $current === null || $remaining > $current
            || ($provider['card_id'] ?? null) !== $card->provider_id) {
            if (!$repairingOrder) {
                $card->update(['freeze_requested' => true, 'issue' => 'limit_invalid']);
            }
            return false;
        }
        $spent = $current - $remaining;
        $consumed = LinkedWalletDebits::consumed($card);

        // Never restore a stale limit while an authorization is missing locally or at the issuer.
        // A provider total already includes spent money, so subtract pending payments only once.
        $target = min($spent, $consumed) + $available;
        if ($spent !== $consumed && $target >= $current) return false;
        if (($card->issue && !$repairingOrder) || ($card->freeze_requested && !$card->wallet_auto_frozen)) return false;
        // An earlier timeout can leave an update in flight. Never send a competing target.
        if ($card->limit_request_id && (int) $card->limit_target_cents !== $target) {
            if (!self::linkedMatches($provider, $card, (int) $card->limit_target_cents)) return false;
            $card->update(['limit_request_id' => null, 'limit_target_cents' => null]);
        }
        // Never remove an issuer restriction that Zulors did not request.
        if (self::spendingBlocked($provider) && !$card->wallet_spending_paused) return false;
        if ($target === 0 && $spent !== $consumed) return false;
        if (!self::linkedMatches($provider, $card, $target)) {
            if ($target === 0 && !$card->wallet_spending_paused) {
                $card->update(['wallet_spending_paused' => true]);
            }
            if (!$card->limit_request_id) {
                $card->update(['limit_request_id' => (string) Str::uuid(), 'limit_target_cents' => $target]);
            }
            $this->airwallex->request('POST', $path.'/update', [
                'request_id' => $card->limit_request_id,
                'authorization_controls' => self::controls($card->limit_cents, 'MONTHLY', 'USD', $target),
            ], $card->provider_mode);
            $provider = $this->airwallex->request('GET', $path, mode: $card->provider_mode);
            if (!self::linkedMatches($provider, $card, $target)) return false;
            $remaining = CardBudgets::remaining($this->airwallex->request('GET', $path.'/limits', mode: $card->provider_mode));
        }
        if ($card->limit_request_id) {
            if (!self::linkedMatches($provider, $card, $target)) return false;
            $card->update(['limit_request_id' => null, 'limit_target_cents' => null]);
        }
        if ($target === 0 && $remaining === 1 && self::linkedMatches($provider, $card, 0)) {
            $remaining = 0; // The issuer's one-cent minimum is fully blocked.
        }
        if ($remaining === null || $remaining !== $available || $target - $remaining !== $consumed
            || !self::linkedMatches($provider, $card, $target)) return false;
        if ($repairingOrder) {
            $this->apply($card, $provider);
            if ($card->refresh()->issue || $card->status !== 'inactive') return false;
        }
        if ($target > 0 && $card->wallet_spending_paused) {
            $card->update(['wallet_spending_paused' => false]);
            CardChanged::notify($card->user_id);
        }
        if ($intent && in_array($provider['card_status'] ?? null, ['ACTIVE', 'INACTIVE'], true)) {
            LinkedWalletDebits::confirm($card, $intent->id, $remaining, $consumed);
        }
        if (!$intent && $card->wallet_auto_frozen && $card->status === 'inactive'
            && ($provider['card_status'] ?? null) === 'INACTIVE') {
            $response = $this->airwallex->request('POST', $path.'/update', [
                'request_id' => (string) Str::uuid(), 'card_status' => 'ACTIVE',
            ], $card->provider_mode);
            $this->apply($card, $response);
            if ($card->refresh()->status === 'active' && !$card->issue && $card->wallet_auto_frozen) {
                $card->update(['freeze_requested' => false, 'wallet_auto_frozen' => false]);
                CardChanged::notify($card->user_id);
            }
        }
        return true;
    }

    private function canSubmit(VirtualCard $card): bool
    {
        $state = $this->settings->orderingState($card->provider_mode);
        if (in_array($state['provider'], ['unchecked', 'unreachable'], true)
            && $state['enabled'] && $state['active_mode'] && $state['funding_allowed']) {
            // A stalled probe must never release the fee or cause an unsafe issuance.
            throw new AirwallexUnavailable;
        }

        return $state['ordering'];
    }

    private function issue(VirtualCard $card): void
    {
        if ($card->issue !== 'issuance_submitted' && !$this->canSubmit($card)) {
            $this->fail($card, 'ordering_off');
            return;
        }
        $profile = VirtualCardProfile::where('user_id', $card->user_id)->where('provider_mode', $card->provider_mode)
            ->where('issuer_account', $card->issuer_account ?? '')->firstOrFail();
        if ($card->issuer_account) {
            // Never resubmit an ambiguous order after a pause or a membership change.
            if ($card->issue === 'issuance_submitted') {
                $this->findSubmittedCard($card, $profile);
                return;
            }
            $owner = User::find($card->user_id);
            if (! $owner || ! $this->company->eligible($owner, $card->provider_mode)
                || $owner->email !== ($profile->submission['email'] ?? null)) {
                $this->fail($card, 'ineligible');
                return;
            }
        }
        try {
            $profile = $this->syncHolder($profile);
        } catch (AirwallexUnavailable $error) {
            if ($profile->status === 'rejected') {
                $this->fail($card, 'holder_review');
                return;
            }
            throw $error;
        }
        if (in_array($profile->status, ['incomplete', 'disabled', 'deleted', 'rejected'], true)) {
            $this->fail($card, 'holder_review');
            return;
        }
        if ($profile->status !== 'ready') {
            $card->update(['issue' => 'holder_'.$profile->status, 'last_synced_at' => now()]);
            return;
        }

        // An ambiguous initial request remains recoverable, including after ordering is paused.
        if ($card->issue !== 'issuance_submitted' && !$this->canSubmit($card)) {
            $this->fail($card, 'ordering_off');
            return;
        }
        $wasSubmitted = $card->issue === 'issuance_submitted';
        $method = $card->funded_limit_cents === null ? 'remote' : ($card->funded_limit_cents === 0 ? 'linked' : 'reserved');
        if (!$wasSubmitted) {
            $issue = $method !== $this->settings->profile($card->provider_mode)['funding']
                ? 'ordering_off'
                : ($this->airwallex->fundingIssues($card->provider_mode, $method)[0] ?? null);
            if ($issue !== null) {
                $this->fail($card, $issue);
                return;
            }
        }
        $config = $this->settings->profile($card->provider_mode);
        $linked = $method === 'linked';
        $available = 0;
        if ($linked) {
            $wallet = Wallet::findOrFail($card->wallet_id);
            $available = min($card->limit_cents, $this->company->available($wallet, $card->provider_mode));
            if ($available === 0) {
                $card->update(['wallet_spending_paused' => true]);
            }
        }
        $card->update(['issue' => 'issuance_submitted', 'last_synced_at' => now()]);
        try {
            $response = $this->airwallex->request('POST', 'cards/create', [
                'request_id' => $card->id,
                'cardholder_id' => $profile->provider_id,
                'created_by' => $config['created_by'] ?: ($card->issuer_account ? $card->billing['name'] : implode(' ', $profile->submission['individual']['name'])),
                'form_factor' => 'VIRTUAL',
                'is_personalized' => ! $card->issuer_account,
                'program' => $card->program,
                'nick_name' => $card->nickname,
                'authorization_controls' => self::controls($card->limit_cents, $card->interval, $config['limit_currency'],
                    $linked ? $available : ($card->funded_limit_cents > 0 ? $card->funded_limit_cents : null)),
            ], $card->provider_mode);
        } catch (AirwallexUnavailable $error) {
            if ($error->rejected && ! $wasSubmitted) {
                $this->fail($card, 'issuer_rejected');
            } elseif ($wasSubmitted && in_array($error->status, [400, 409, 422], true) && $this->findSubmittedCard($card, $profile)) {
                return;
            }
            throw $error;
        }
        if (!CardActivity::validId($response['card_id'] ?? null)) {
            if ($profile->provider_id) {
                $this->findSubmittedCard($card, $profile);
            }
            return;
        }
        if ($card->issuer_account && ((isset($response['request_id']) && $response['request_id'] !== $card->id)
            || (isset($response['cardholder_id']) && $response['cardholder_id'] !== $profile->provider_id)
            || ($response['is_personalized'] ?? false) !== false)) {
            return;
        }
        // Some create responses omit controls. Read this exact card before requesting a freeze.
        if ($linked && ($response['card_status'] ?? null) === 'ACTIVE'
            && !isset($response['authorization_controls']['transaction_limits']['limits'])) {
            try {
                $details = $this->airwallex->request('GET', 'cards/'.rawurlencode($response['card_id']), mode: $card->provider_mode);
                if (($details['card_id'] ?? null) === $response['card_id']
                    && ($details['card_status'] ?? null) === 'ACTIVE'
                    && ($details['cardholder_id'] ?? $profile->provider_id) === $profile->provider_id
                    && ($details['is_personalized'] ?? false) === false) {
                    $response = $details + $response;
                }
            } catch (AirwallexUnavailable) {
                // Preserve the issuer ID and let the normal verification path protect the wallet.
            }
        }
        $this->apply($card, $response);
    }

    private function findSubmittedCard(VirtualCard $card, VirtualCardProfile $profile): bool
    {
        $result = $this->airwallex->request('GET', 'cards', [
            'cardholder_id' => $profile->provider_id,
            'nick_name' => $card->nickname,
            'from_created_at' => $card->created_at->copy()->subMinutes(5)->utc()->toIso8601String(),
            'to_created_at' => now()->utc()->toIso8601String(),
            'page_size' => 10,
        ], $card->provider_mode);
        foreach ($result['items'] ?? [] as $item) {
            if (! CardActivity::validId($item['card_id'] ?? null)) {
                continue;
            }
            $details = $this->airwallex->request('GET', 'cards/'.rawurlencode($item['card_id']), mode: $card->provider_mode);
            if (($details['request_id'] ?? null) === $card->id && ($details['cardholder_id'] ?? null) === $profile->provider_id) {
                $this->apply($card, $details);

                return true;
            }
        }

        return false;
    }

    private function syncHolder(VirtualCardProfile $profile): VirtualCardProfile
    {
        if ($profile->status === 'ready' || in_array($profile->status, ['incomplete', 'disabled', 'deleted', 'rejected'], true)) {
            return $profile;
        }
        if ($profile->provider_id) {
            $response = $this->airwallex->request('GET', 'cardholders/'.rawurlencode($profile->provider_id), mode: $profile->provider_mode);
        } elseif ($profile->status === 'queued') {
            $profile->update(['status' => 'submitted']);
            try {
                $response = $this->airwallex->request('POST', 'cardholders/create', $profile->submission, $profile->provider_mode);
            } catch (AirwallexUnavailable $error) {
                if ($error->rejected) {
                    $profile->update(['status' => 'rejected', 'submission' => null]);
                }
                throw $error;
            }
        } elseif ($profile->issuer_account) {
            // No safe provider identifier after a timeout. Do not attach by e-mail.
            $profile->update(['status' => 'incomplete']);
            return $profile;
        } else {
            $search = $this->airwallex->request('GET', 'cardholders', ['email' => $profile->submission['email']], $profile->provider_mode);
            $matches = collect($search['items'] ?? [])->filter(function (array $item) use ($profile) {
                return strcasecmp($item['email'] ?? '', $profile->submission['email']) === 0
                    && ($item['individual']['date_of_birth'] ?? null) === $profile->submission['individual']['date_of_birth']
                    && ($item['individual']['name']['first_name'] ?? null) === $profile->submission['individual']['name']['first_name']
                    && ($item['individual']['name']['last_name'] ?? null) === $profile->submission['individual']['name']['last_name'];
            });
            if ($matches->count() !== 1 || ($search['has_more'] ?? false)) {
                return $profile;
            }
            $response = $matches->first();
        }
        if ($profile->issuer_account && (($response['type'] ?? null) !== 'DELEGATE'
            || strcasecmp($response['email'] ?? '', $profile->submission['email']) !== 0
            || ($profile->provider_id && $profile->provider_id !== ($response['cardholder_id'] ?? null)))) {
            $profile->update(['status' => 'incomplete']);
            return $profile;
        }
        if (CardActivity::validId($response['cardholder_id'] ?? null)) {
            $profile->update([
                'provider_id' => $response['cardholder_id'],
                'status' => strtolower($response['status'] ?? 'pending'),
            ]);
        }

        return $profile;
    }

    public static function controls(int $cents, string $interval, string $currency = 'USD', ?int $funded = null): array
    {
        $limits = [['amount' => $cents / 100, 'interval' => $interval]];
        if ($funded !== null) {
            // Issuer amounts must be positive. Block all usages atomically with the
            // minimum cap when there is no spendable cent, including on creation.
            $limits[] = ['amount' => max(1, $funded) / 100, 'interval' => 'ALL_TIME'];
        }
        return [
            'allowed_transaction_count' => 'MULTIPLE',
            'allowed_currencies' => ['USD'],
            'transaction_limits' => ['currency' => $currency, 'limits' => $limits],
            'blocked_transaction_usages' => $funded === 0 ? [
                ['transaction_scope' => 'ALL_TRANSACTIONS', 'usage_scope' => 'ALL'],
            ] : [
                ['transaction_scope' => 'CASH_WITHDRAWAL', 'usage_scope' => 'ALL'],
                ['transaction_scope' => 'ACCOUNT_FUNDING', 'usage_scope' => 'ALL'],
            ],
        ];
    }

    public function change(VirtualCard $card, array $payload): VirtualCard
    {
        $result = Cache::lock('virtual-card:'.$card->id, 180)->get(function () use ($card, $payload) {
            $card->refresh();
            if ($card->funded_limit_cents > 0 && ($payload['card_status'] ?? null) !== 'INACTIVE') {
                abort_if(CardBudgets::pending($card->id) || DB::table('virtual_card_transactions')
                    ->where('card_id', $card->id)->whereNotNull('issue')->exists(), 409, __('virtual_cards.action_unavailable'));
            }
            if ($card->funded_limit_cents === 0) {
                abort_if(LinkedWalletDebits::pending($card->id) && ($payload['card_status'] ?? '') !== 'INACTIVE',
                    409, __('virtual_cards.debit_busy'));
            }
            if (in_array($payload['card_status'] ?? '', ['INACTIVE', 'CLOSED'], true)) {
                $card->update(['freeze_requested' => true, 'wallet_auto_frozen' => false]);
            }
            if ($card->funded_limit_cents === 0 && ($payload['card_status'] ?? null) === 'ACTIVE') {
                // The previous manual freeze must not suppress verification before reactivation.
                $card->update(['freeze_requested' => false, 'wallet_auto_frozen' => false]);
                try {
                    abort_unless($this->syncLinkedLimit($card), 409, __('virtual_cards.action_unavailable'));
                } finally {
                    if ($card->refresh()->status !== 'active') $card->update(['freeze_requested' => true]);
                }
                abort_if($card->issue, 409, __('virtual_cards.action_unavailable'));
            }
            $provider = $this->airwallex->request('GET', 'cards/'.rawurlencode($card->provider_id), mode: $card->provider_mode);
            abort_unless(($provider['card_id'] ?? null) === $card->provider_id && filled($provider['card_status'] ?? null),
                409, __('virtual_cards.action_unavailable'));
            $this->apply($card, $provider);
            $card->refresh();
            $target = strtolower($payload['card_status'] ?? '');
            abort_if($target === 'active' && ($card->issue || ! in_array($provider['card_status'], ['ACTIVE', 'INACTIVE'], true)),
                409, __('virtual_cards.action_unavailable'));
            if ($card->status === $target) {
                if ($target === 'active') {
                    $card->update(['freeze_requested' => false]);
                }
                return $card;
            }
            $allowed = match ($payload['card_status'] ?? null) {
                'ACTIVE' => ['inactive'],
                'CLOSED' => ['active', 'inactive', 'blocked', 'lost', 'stolen'],
                default => ['active', 'inactive'],
            };
            abort_unless(in_array($card->status, $allowed, true), 409, __('virtual_cards.action_unavailable'));
            $response = $this->airwallex->request('POST', 'cards/'.rawurlencode($card->provider_id).'/update', $payload, $card->provider_mode);
            $this->apply($card, $response);

            $card->refresh();
            if ($target === 'active' && $card->status === 'active') {
                $card->update(['freeze_requested' => false]);
            }
            abort_if($target && $card->status !== $target, 409, __('virtual_cards.action_unavailable'));
            return $card;
        });
        abort_unless($result instanceof VirtualCard, 409, __('virtual_cards.order_processing'));

        $this->budgets->releaseClosed($result);
        return $result;
    }

    private function apply(VirtualCard $card, array $response): void
    {
        if (! CardActivity::validId($response['card_id'] ?? null)
            || (isset($response['form_factor']) && $response['form_factor'] !== 'VIRTUAL')
            || ($card->provider_id && $card->provider_id !== $response['card_id'])) {
            return;
        }

        DB::transaction(function () use ($card, $response) {
            $wallet = Wallet::lockForUpdate()->findOrFail($card->wallet_id);
            $card->refresh();
            if ((int) $wallet->user_id !== (int) $card->user_id || in_array($card->status, VirtualCard::TERMINAL, true)) {
                return;
            }
            $status = strtolower($response['card_status'] ?? 'pending');
            if (! in_array($status, ['active', 'inactive', 'failed', 'closed', 'blocked', 'lost', 'stolen', 'expired'], true)) {
                $status = $card->status === 'processing' ? 'processing' : $card->status;
            }
            $issue = $status === 'failed' ? 'issuer_rejected' : null;
            if ($card->issuer_account && DB::table('virtual_card_transactions')
                ->where('card_id', $card->id)->whereNotNull('issue')->exists()) {
                $issue = 'settlement_wallet_review';
                $card->freeze_requested = true;
            }
            if ($card->funded_limit_cents > 0 && $status === 'failed' && $card->status === 'processing') {
                $this->reservations->set($wallet, $card, 'budget:'.$card->id, 0);
            }
            if ($card->funded_limit_cents > 0 && !CardBudgets::pending($card->id) && !in_array($status, VirtualCard::TERMINAL, true)
                && !CardBudgets::matches($response, $card, $card->funded_limit_cents)) {
                $card->update(['provider_id' => $response['card_id'], 'issue' => 'limit_invalid',
                    'freeze_requested' => true, 'last_synced_at' => now()]);
                return;
            }
            if ($card->provider_mode === 'live' && $card->funded_limit_cents === 0 && $card->status === 'processing'
                && in_array($status, ['active', 'inactive'], true)) {
                $limits = data_get($response, 'authorization_controls.transaction_limits.limits', []);
                $cap = CardActivity::cents(collect($limits)->firstWhere('interval', 'ALL_TIME')['amount'] ?? null);
                $available = $this->company->available($wallet, 'live');
                $target = $card->wallet_spending_paused && self::spendingBlocked($response) ? 0 : $cap;
                if ($target === null || $target > $available || !self::linkedMatches($response, $card, $target)) {
                    // Keep the fee reserved and the card unavailable until the issuer confirms its controls.
                    $card->update(['provider_id' => $response['card_id'], 'issue' => 'issuer_limit_unconfirmed',
                        'wallet_auto_frozen' => !$issue && ($card->wallet_auto_frozen || ($status === 'active' && !$card->freeze_requested)),
                        'freeze_requested' => true, 'last_synced_at' => now()]);
                    CardChanged::notify($card->user_id);
                    return;
                }
            }
            if ($status === 'active' && $card->wallet_auto_frozen && !$issue
                && $card->funded_limit_cents === 0 && $card->status === 'processing') {
                $card->freeze_requested = false;
                $card->wallet_auto_frozen = false;
            }
            preg_match('/[0-9]{4}$/D', (string) ($response['card_number'] ?? ''), $digits);
            $feeRef = 'fee:'.$card->id;
            if ($this->reservations->held($feeRef) > 0) {
                if (in_array($status, VirtualCard::TERMINAL, true)) {
                    $this->reservations->set($wallet, $card, $feeRef, 0);
                } elseif (in_array($status, ['active', 'inactive'], true)) {
                    $this->reservations->set($wallet, $card, $feeRef, 0);
                    if (($card->wallet_posting || $card->issuer_account) && $this->company->available($wallet, $card->provider_mode) < $card->fee_cents) {
                        $this->reservations->set($wallet, $card, $feeRef, $card->fee_cents);
                        $status = 'processing';
                        $issue = 'fee_review';
                        $card->freeze_requested = true;
                    } elseif ($card->wallet_posting) {
                        $this->ledger->postLocked($wallet, $card->fee_cents, TransactionDirection::OUTGOING,
                            TransactionType::PAYMENT, ['source' => ['name' => 'Airwallex'], 'reason' => 'virtual_card_order',
                                'card_id' => $card->id, 'last_four' => $digits[0] ?? $card->last_four], 'virtual-card:'.$feeRef, 'USD');
                    } elseif ($card->issuer_account) {
                        $this->company->demoPosting($wallet, $feeRef, -$card->fee_cents);
                    }
                }
            }
            $limits = $response['authorization_controls']['transaction_limits']['limits'] ?? [];
            $limit = $card->issuer_account ? (collect($limits)->firstWhere('interval', 'MONTHLY') ?? []) : ($limits[0] ?? []);
            if ($card->issuer_account && $limits && (($limit['interval'] ?? '') !== 'MONTHLY'
                || round(($limit['amount'] ?? 0) * 100) != $card->limit_cents)) {
                $card->freeze_requested = true;
                $issue = 'limit_invalid';
            }
            $card->update([
                'provider_id' => $response['card_id'],
                'status' => $status,
                'issue' => $issue,
                'last_four' => $digits[0] ?? $card->last_four,
                'name_on_card' => Str::limit((string) ($response['name_on_card'] ?? $card->name_on_card), 160, ''),
                'brand' => Str::limit((string) ($response['brand'] ?? $card->brand), 24, ''),
                'limit_cents' => ! $card->issuer_account && isset($limit['amount']) ? (int) round($limit['amount'] * 100) : $card->limit_cents,
                'interval' => $card->issuer_account ? 'MONTHLY' : ($limit['interval'] ?? $card->interval),
                'last_synced_at' => now(),
            ]);
            if ($card->wasChanged(['status', 'issue', 'last_four', 'freeze_requested'])) {
                CardChanged::notify($card->user_id);
            }
        }, 3);
    }

    private function fail(VirtualCard $card, string $issue): void
    {
        DB::transaction(function () use ($card, $issue) {
            $wallet = Wallet::lockForUpdate()->findOrFail($card->wallet_id);
            $this->reservations->set($wallet, $card, 'fee:'.$card->id, 0);
            $this->reservations->set($wallet, $card, 'budget:'.$card->id, 0);
            CardChanged::notify($card->user_id);
            $card->update(['status' => 'failed', 'issue' => $issue, 'last_synced_at' => now()]);
        }, 3);
    }

    private function check(bool $valid, string $field, string $message): void
    {
        if (! $valid) {
            throw ValidationException::withMessages([$field => __('virtual_cards.'.$message)]);
        }
    }
}
