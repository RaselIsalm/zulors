<?php

namespace App\Services\Issuing;

use App\Enums\User\UserStatus;
use App\Jobs\SyncVirtualCard;
use App\Models\User;
use App\Models\VirtualCard;
use App\Models\Wallet;
use App\Services\Wallet\WalletPostingService;
use App\Settings\VirtualCardSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class CompanyCards
{
    public function __construct(private VirtualCardSettings $settings, private WalletPostingService $ledger) {}

    public function memberships(string $mode): \Illuminate\Database\Query\Builder
    {
        return DB::table('virtual_card_memberships')->where('provider_mode', $mode)
            ->where('issuer_account', config("issuing.$mode.account"));
    }

    public function hasMembers(string $mode): bool
    {
        $members = $this->memberships($mode);
        if ((clone $members)->where('approved', true)->exists()) {
            return true;
        }
        $roster = array_filter(config("issuing.$mode.members", []), fn ($id) => ctype_digit((string) $id));
        return (bool) array_diff($roster, $members->whereIn('user_id', $roster)->pluck('user_id')->all());
    }

    public function orderAccess(User $user, string $mode): ?string
    {
        return $this->settings->orderingState($mode)['order_blocker'] ?? $this->membershipIssue($user, $mode);
    }

    public function membershipIssue(User $user, string $mode): ?string
    {
        if ($user->status !== UserStatus::ACTIVE) {
            return 'ineligible';
        }
        if (blank($user->email_verified_at) || !filter_var($user->email, FILTER_VALIDATE_EMAIL)) {
            return 'verify_email';
        }
        if (!$this->settings->companyReady($mode)) {
            return 'ineligible';
        }

        if ($this->approved($user, $mode)) {
            return null;
        }

        return $this->settings->profile($mode)['funding'] === 'linked' ? 'access_restricted' : 'approval_required';
    }

    public function approved(User $user, string $mode): bool
    {
        // An explicit restriction still wins over automatic access and the legacy roster.
        return (bool) ($this->memberships($mode)->where('user_id', $user->id)->value('approved')
            ?? ($this->settings->profile($mode)['funding'] === 'linked'
                || in_array((string) $user->id, config("issuing.$mode.members", []), true)));
    }

    public function setMembership(string $mode, int $userId, bool $approved): void
    {
        $account = config("issuing.$mode.account");
        if (blank($account)) throw new \InvalidArgumentException('Missing issuing account.');

        DB::transaction(function () use ($mode, $userId, $approved, $account) {
            DB::table('virtual_card_memberships')->upsert([[
                'provider_mode' => $mode, 'issuer_account' => $account, 'user_id' => $userId,
                'approved' => $approved, 'created_at' => now(), 'updated_at' => now(),
            ]], ['provider_mode', 'issuer_account', 'user_id'], ['approved', 'updated_at']);

            if (!$approved) {
                VirtualCard::where('user_id', $userId)->where('provider_mode', $mode)
                    ->where('issuer_account', $account)->whereNotIn('status', VirtualCard::TERMINAL)
                    ->eachById(function ($card) {
                        $card->update(['freeze_requested' => true, 'wallet_auto_frozen' => false]);
                        SyncVirtualCard::dispatch($card->id)->afterCommit();
                    });
            }
        }, 3);
    }

    public function eligible(User $user, string $mode): bool
    {
        return $this->membershipIssue($user, $mode) === null;
    }

    public function available(Wallet $wallet, string $mode): int
    {
        if ($mode === 'live') {
            return $this->ledger->availableCents($wallet);
        }
        // The demo ledger never reads or changes the user's real USD balance.
        $held = DB::table('virtual_card_reservations')->where('wallet_id', $wallet->id)
            ->whereIn('card_id', VirtualCard::where('provider_mode', 'test')->select('id'))->sum('held_cents');

        return max(0, 1000 + (int) DB::table('virtual_card_test_postings')->where('wallet_id', $wallet->id)->sum('delta_cents') - $held);
    }

    public function demoPosting(Wallet $wallet, string $reference, int $delta): void
    {
        DB::table('virtual_card_test_postings')->insert([
            'reference' => $reference, 'wallet_id' => $wallet->id, 'delta_cents' => $delta, 'created_at' => now(),
        ]);
    }

    public function monthlyRemaining(VirtualCard $card): int
    {
        $period = now('UTC')->format('Y-m');
        $spent = DB::table('virtual_card_transactions')->where('card_id', $card->id)->where('period', $period)->sum('debited_cents');
        $held = DB::table('virtual_card_reservations')->where('card_id', $card->id)->where('period', $period)->sum('held_cents');

        return max(0, min(500000, $card->limit_cents) - $spent - $held);
    }

    public function billingDefaults(Request $request, array $countries): array
    {
        $user = $request->user();
        $address = $user->businessAccount;
        $country = strtoupper(trim((string) $address?->country));
        if (!isset($countries[$country])) {
            $country = strtoupper(trim((string) $user->country));
        }
        if (!isset($countries[$country])) {
            $country = app(\App\Services\Ad\BangladeshAdBudget::class)->trustedCountry($request);
        }

        $billing = $address?->billing_address;
        $street = is_string($billing) ? $billing : ($billing['line1'] ?? null);

        return [
            'name' => trim($user->name),
            'country' => isset($countries[$country]) ? $country : '',
            'line1' => $street ?: ($address?->address_line1 ?? ''),
            'line2' => $address?->address_line2 ?? '',
            'city' => $address?->city ?: ($user->city ?? ''),
            'state' => $address?->state ?? '',
            'postcode' => $address?->postal_code ?? '',
        ];
    }

    public function saveDraft(Request $request, array $input): array
    {
        $mode = $this->settings->airwallex_mode;
        $config = $this->settings->profile($mode);
        $user = $request->user();
        $blocker = $this->orderAccess($user, $mode);
        if ($blocker) {
            abort(403, __('virtual_cards.'.$blocker));
        }
        $id = (string) Str::uuid();
        $payload = [
            'request_id' => $id, 'provider_mode' => $mode, 'issuer_account' => $config['account_id'],
            'wallet_id' => $user->wallet()->firstOrFail()->id, 'email' => $user->email,
            'billing' => $input['billing'], 'nickname' => $input['billing']['name'],
            'fee_cents' => $config['company_fee_cents'], 'limit_cents' => $config['company_limit_cents'],
            'funding' => $config['funding'],
            'budget_cents' => $config['funding'] === 'reserved' ? (int) $input['budget_cents'] : null,
            'session' => $this->sessionHash($request),
        ];
        DB::table('virtual_card_drafts')->upsert([[
            'id' => $id, 'user_id' => $user->id, 'mode' => $mode, 'payload' => Crypt::encrypt($payload),
            'expires_at' => now()->addMinutes(30),
        ]], ['user_id', 'mode'], ['id', 'payload', 'expires_at']);

        return $this->review($payload);
    }

    public function draft(Request $request, ?string $id = null): ?array
    {
        $row = DB::table('virtual_card_drafts')->where('user_id', $request->user()->id)
            ->where('mode', $this->settings->airwallex_mode)->where('expires_at', '>', now())
            ->when($id, fn ($q) => $q->where('id', $id)->lockForUpdate())->first();
        if (! $row) {
            return null;
        }
        $payload = Crypt::decrypt($row->payload);
        $profile = $this->settings->profile();
        if ($payload['issuer_account'] !== $profile['account_id']
            || $payload['fee_cents'] !== $profile['company_fee_cents']
            || $payload['limit_cents'] !== $profile['company_limit_cents']
            || $payload['wallet_id'] !== $request->user()->wallet()->value('id')
            || ($payload['billing']['name'] ?? null) !== trim($request->user()->name)
            || $payload['nickname'] !== trim($request->user()->name)
            || ($payload['funding'] ?? 'remote') !== $profile['funding']
            || $payload['email'] !== $request->user()->email
            || $payload['session'] !== $this->sessionHash($request)) {
            return null;
        }

        return $id ? $payload : $this->review($payload);
    }

    private function review(array $payload): array
    {
        return array_intersect_key($payload, array_flip(['request_id', 'provider_mode', 'billing', 'nickname', 'fee_cents', 'limit_cents', 'funding', 'budget_cents']));
    }

    private function sessionHash(Request $request): string
    {
        $session = $request->hasSession() ? $request->session()->getId() : $request->bearerToken();

        return hash_hmac('sha256', $session.'|'.$request->userAgent(), config('app.key'));
    }

    public function audit(Request $request, VirtualCard $card, string $action): void
    {
        DB::table('virtual_card_audit')->insert([
            'user_id' => $request->user()->id, 'card_id' => $card->id, 'action' => $action,
            'network_hash' => hash_hmac('sha256', (string) $request->ip(), config('app.key')),
            'session_hash' => $this->sessionHash($request), 'created_at' => now(),
        ]);
    }
}
