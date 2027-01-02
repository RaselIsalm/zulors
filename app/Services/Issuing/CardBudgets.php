<?php

namespace App\Services\Issuing;

use App\Events\Wallet\CardChanged;
use App\Models\VirtualCard;
use App\Models\Wallet;
use App\Settings\VirtualCardSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class CardBudgets
{
    public function __construct(
        private CardReservations $holds,
        private CompanyCards $company,
        private VirtualCardSettings $settings,
        private Airwallex $issuer,
    ) {}

    public static function matches(array $data, VirtualCard $card, int $target): bool
    {
        $controls = $data['authorization_controls'] ?? [];
        $limits = $controls['transaction_limits'] ?? [];
        // Airwallex may append the account's default per-transaction ceiling.
        // Require a single, unambiguous value for each interval.
        $amounts = [];
        if (!is_array($limits['limits'] ?? null)) return false;
        foreach ($limits['limits'] as $entry) {
            $interval = $entry['interval'] ?? null;
            $amount = CardActivity::cents($entry['amount'] ?? null);
            if (!in_array($interval, ['MONTHLY', 'ALL_TIME', 'PER_TRANSACTION'], true)
                || isset($amounts[$interval]) || !$amount) return false;
            $amounts[$interval] = $amount;
        }

        return CardActivity::validId($data['card_id'] ?? null)
            && (!$card->provider_id || $data['card_id'] === $card->provider_id)
            && ($limits['currency'] ?? null) === 'USD'
            && ($amounts['ALL_TIME'] ?? null) === $target
            && ($amounts['MONTHLY'] ?? null) === (int) $card->limit_cents;
    }

    public static function remaining(array $data): ?int
    {
        if (($data['currency'] ?? null) !== 'USD') return null;
        $entries = collect($data['limits'] ?? [])->whereStrict('interval', 'ALL_TIME');
        return $entries->count() === 1 ? CardActivity::cents($entries->first()['remaining'] ?? null) : null;
    }

    public function balance(VirtualCard $card): int
    {
        return $this->holds->held('budget:'.$card->id);
    }

    public function releaseClosed(VirtualCard $card): void
    {
        $mode = $card->provider_mode;
        if ($card->funded_limit_cents === null || $card->funded_limit_cents === 0 || $card->budget_released_at || !$card->provider_id
            || !in_array($card->status, ['closed', 'expired'], true) || self::pending($card->id)
            || $card->issuer_account !== $this->settings->profile($mode)['account_id']
            || $card->issuer_account !== config("issuing.$mode.account")) return;
        try {
            $limits = $this->issuer->request('GET', 'cards/'.rawurlencode($card->provider_id).'/limits', mode: $mode);
        } catch (AirwallexUnavailable) {
            return; // Retry reconciliation without undoing a confirmed closure.
        }
        DB::transaction(function () use ($card, $limits) {
            $wallet = Wallet::lockForUpdate()->findOrFail($card->wallet_id);
            $card->refresh();
            if ($card->budget_released_at || $this->underReview($card->id)
                || (int) $wallet->user_id !== (int) $card->user_id
                || self::remaining($limits) !== $this->balance($card)) return;
            // Outstanding merchant authorizations keep their own, separate reservations.
            $this->holds->set($wallet, $card, 'budget:'.$card->id, 0);
            $card->update(['budget_released_at' => now()]);
            CardChanged::notify($card->user_id);
        }, 3);
    }

    public static function pending(string $id): bool
    {
        return DB::table('virtual_card_moves')->whereIn('phase', ['reduce', 'increase'])
            ->where(fn ($q) => $q->where('from_card', $id)->orWhere('to_card', $id))->exists();
    }

    // Only transfer reserved spending rights within one owner's USD wallet.
    public function move(Request $request, VirtualCard $card, array $input): string
    {
        abort_unless($card->funded_limit_cents > 0, 409, __('virtual_cards.action_unavailable'));
        $from = $input['direction'] === 'add' ? null : $card->id;
        $to = match ($input['direction']) {
            'add' => $card->id, 'transfer' => $input['destination'], default => null,
        };
        $amount = (int) $input['amount_cents'];
        $id = $input['request_id'];
        $direction = $input['direction'];
        DB::transaction(function () use ($request, $card, $from, $to, $amount, $id, $direction) {
            $wallet = Wallet::where('user_id', $request->user()->id)->lockForUpdate()->findOrFail($card->wallet_id);
            $prior = DB::table('virtual_card_moves')->where('id', $id)->first();
            if ($prior) {
                abort_unless((int) $prior->wallet_id === (int) $wallet->id && $prior->from_card === $from
                    && $prior->to_card === $to && (int) $prior->amount_cents === $amount, 409);
                return;
            }
            $mode = $card->provider_mode;
            abort_unless($wallet->currency === 'USD' && !$wallet->payment_review_required
                && $this->company->eligible($request->user(), $mode) && $from !== $to, 403);
            $cards = [];
            foreach (array_filter([$from, $to]) as $key) {
                $item = VirtualCard::where('wallet_id', $wallet->id)->where('user_id', $wallet->user_id)
                    ->where('provider_mode', $mode)->where('issuer_account', $this->settings->profile($mode)['account_id'])
                    ->where('funded_limit_cents', '>', 0)->lockForUpdate()->findOrFail($key);
                abort_unless($item->provider_id && $item->wallet_posting === ($mode === 'live')
                    && $item->status === 'active' && !$item->freeze_requested && !$item->issue
                    && !self::pending($key) && !$this->underReview($key), 409, __('virtual_cards.action_unavailable'));
                $cards[$key] = $item;
            }
            if (($from && ($this->balance($cards[$from]) < $amount || $cards[$from]->funded_limit_cents <= $amount))
                || (!$from && $this->company->available($wallet, $mode) < $amount)
                || ($to && $this->balance($cards[$to]) + $amount > $cards[$to]->limit_cents)) {
                throw ValidationException::withMessages(['amount_cents' => __('virtual_cards.budget_invalid')]);
            }
            if (!$from) {
                $this->holds->set($wallet, $card, 'budget:'.$to, $this->balance($card) + $amount);
            }
            DB::table('virtual_card_moves')->insert([
                'id' => $id, 'wallet_id' => $wallet->id, 'from_card' => $from, 'to_card' => $to,
                'amount_cents' => $amount, 'phase' => $from ? 'reduce' : 'increase',
                'target_cents' => $from ? $cards[$from]->funded_limit_cents - $amount : $cards[$to]->funded_limit_cents + $amount,
                'provider_request_id' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->company->audit($request, $card, 'budget_'.$direction);
        }, 3);

        $this->resume($id);
        return DB::table('virtual_card_moves')->where('id', $id)->value('phase');
    }

    private function underReview(string $id): bool
    {
        return DB::table('virtual_card_transactions')->where('card_id', $id)->whereNotNull('issue')->exists();
    }

    public function resume(string $id): void
    {
        // Each phase commits independently. Never send a second update after an unknown outcome.
        for ($i = 0; $i < 2; $i++) {
            $move = DB::table('virtual_card_moves')->where('id', $id)->first();
            if (!$move || !in_array($move->phase, ['reduce', 'increase'], true)) return;
            $cardId = $move->phase === 'reduce' ? $move->from_card : $move->to_card;
            try {
                $next = Cache::lock('virtual-card:'.$cardId, 75)->get(fn () => $this->process($move, $cardId));
                if (!$next) return;
            } catch (AirwallexUnavailable) {
                return;
            }
        }
    }

    private function process(object $move, string $cardId): bool
    {
        $card = VirtualCard::findOrFail($cardId);
        $mode = $card->provider_mode;
        if (!$card->issuer_account || $card->issuer_account !== $this->settings->profile($mode)['account_id']
            || $card->issuer_account !== config("issuing.$mode.account") || $this->underReview($cardId)
            || !DB::table('virtual_card_moves')->where('id', $move->id)->where('phase', $move->phase)->exists()) return false;
        $path = 'cards/'.rawurlencode($card->provider_id);
        $target = (int) $move->target_cents;
        $provider = $this->issuer->request('GET', $path, mode: $mode);
        if (!$move->submitted_at) {
            $owner = \App\Models\User::find($card->user_id);
            $wallet = Wallet::findOrFail($move->wallet_id);
            if (!$owner || !$this->company->eligible($owner, $mode) || $wallet->payment_review_required
                || (int) $wallet->user_id !== (int) $card->user_id || $wallet->currency !== 'USD') {
                return $this->finish($move, $card, false);
            }
            if (!self::matches($provider, $card, $card->funded_limit_cents)) return false;
            $remaining = self::remaining($this->issuer->request('GET', $path.'/limits', mode: $mode));
            if ($remaining === null) return false;
            if (($provider['card_status'] ?? null) !== 'ACTIVE' || $card->freeze_requested || $card->issue
                || ($move->phase === 'reduce' && $remaining < $move->amount_cents)) {
                return $this->finish($move, $card, false);
            }
            $claimed = DB::table('virtual_card_moves')->where('id', $move->id)->where('phase', $move->phase)
                ->whereNull('submitted_at')->update(['submitted_at' => now(), 'updated_at' => now()]);
            if (!$claimed) return false;
            try {
                $this->issuer->request('POST', $path.'/update', [
                    'request_id' => $move->provider_request_id,
                    'authorization_controls' => CardOrders::controls($card->limit_cents, 'MONTHLY', 'USD', $target),
                ], $mode);
            } catch (AirwallexUnavailable $e) {
                if ($e->rejected) return $this->finish($move, $card, false);
                throw $e;
            }
            $provider = $this->issuer->request('GET', $path, mode: $mode);
        }
        if (!self::matches($provider, $card, $target)) return false;
        $remaining = self::remaining($this->issuer->request('GET', $path.'/limits', mode: $mode));
        return $remaining !== null && $this->finish($move, $card, true, $remaining);
    }

    private function finish(object $move, VirtualCard $card, bool $accepted, ?int $remaining = null): bool
    {
        return DB::transaction(function () use ($move, $card, $accepted, $remaining) {
            $wallet = Wallet::lockForUpdate()->findOrFail($move->wallet_id);
            $row = DB::table('virtual_card_moves')->where('id', $move->id)->where('phase', $move->phase);
            if (!$row->lockForUpdate()->first()) return false;
            $card->refresh();
            $reduce = $move->phase === 'reduce';
            $amount = (int) $move->amount_cents;
            $balance = $this->balance($card);
            // Confirmed reductions and rejected increases both free collateral.
            $release = ($reduce && $accepted) || (!$reduce && !$accepted) ? $amount : 0;
            if ($balance < $release || ($accepted && $remaining !== $balance - $release)
                || $this->underReview($card->id)) return false;
            if ($release) $this->holds->set($wallet, $card, 'budget:'.$card->id, $balance - $release);
            if ($accepted) $card->update(['funded_limit_cents' => $move->target_cents]);
            if ($accepted && $reduce && $move->to_card) {
                $dest = VirtualCard::where('wallet_id', $wallet->id)->where('user_id', $card->user_id)
                    ->where('provider_mode', $card->provider_mode)->lockForUpdate()->findOrFail($move->to_card);
                $this->holds->set($wallet, $dest, 'budget:'.$dest->id, $this->balance($dest) + $amount);
                $row->update(['phase' => 'increase', 'target_cents' => $dest->funded_limit_cents + $amount,
                    'provider_request_id' => (string) Str::uuid(), 'submitted_at' => null, 'updated_at' => now()]);
                return true;
            }
            CardChanged::notify($card->user_id);
            $phase = $accepted ? 'done' : (!$reduce && $move->from_card ? 'returned' : 'failed');
            $row->update(['phase' => $phase, 'updated_at' => now()]);
            return false;
        }, 3);
    }
}
