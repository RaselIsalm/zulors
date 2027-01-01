<?php

namespace App\Services\Wallet;

use App\Enums\Wallet\TransactionDirection;
use App\Enums\Wallet\TransactionType;
use App\Jobs\SyncVirtualCard;
use App\Models\User;
use App\Models\VirtualCard;
use App\Services\Issuing\CompanyCards;
use App\Settings\VirtualCardSettings;
use App\Models\Wallet;
use App\Services\Issuing\CardReservations;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class LinkedWalletDebits
{
    public static function cards(Wallet $wallet): \Illuminate\Database\Eloquent\Builder
    {
        return VirtualCard::where('wallet_id', $wallet->id)->where('user_id', $wallet->user_id)
            ->where('provider_mode', 'live')->where('funded_limit_cents', 0)
            ->whereNotIn('status', VirtualCard::TERMINAL);
    }

    public static function resync(Wallet $wallet): void
    {
        VirtualCard::where('wallet_id', $wallet->id)->where('user_id', $wallet->user_id)
            ->where('funded_limit_cents', 0)->whereNotIn('status', VirtualCard::TERMINAL)
            ->pluck('id')->each(fn ($id) => SyncVirtualCard::dispatch($id)->afterCommit());
    }

    // Always called after the sender wallet is locked and the original request validated.
    public static function stage(Wallet $wallet, int $cents, ?string $key, string $operation, array $payload): bool
    {
        $card = self::cards($wallet)->lockForUpdate()->first();
        if (!$card) {
            if (DB::table('linked_wallet_debits')->where('wallet_id', $wallet->id)->where('status', 'pending')->exists()) {
                throw ValidationException::withMessages(['amount' => __('virtual_cards.debit_busy')]);
            }
            return false;
        }

        if (!DB::transactionLevel()) {
            throw new \LogicException('Wallet must be locked in a transaction.');
        }
        if (!app(VirtualCardSettings::class)->matchesIssuer('live', $card->issuer_account)
            || !$key || strlen($key) > 160 || $cents < 1 || !$card->wallet_posting || !$card->provider_id
            || $wallet->currency !== 'USD' || $wallet->payment_review_required
            || !in_array($card->status, ['active', 'inactive'], true) || $card->issue
            || ($card->freeze_requested && !$card->wallet_auto_frozen)
            || self::cards($wallet)->count() !== 1) {
            throw ValidationException::withMessages(['amount' => __('virtual_cards.action_unavailable')]);
        }

        $pending = DB::table('linked_wallet_debits')->where('wallet_id', $wallet->id)
            ->whereIn('status', ['pending', 'posting'])->lockForUpdate()->first();
        if ($pending) {
            if ($pending->request_key !== $key || $pending->card_id !== $card->id
                || $pending->operation !== $operation || (int) $pending->amount_cents !== $cents
                || Crypt::decrypt($pending->payload) !== $payload) {
                throw ValidationException::withMessages(['amount' => __('virtual_cards.debit_busy')]);
            }
            return $pending->status === 'pending';
        }
        if (DB::table('linked_wallet_debits')->where('request_key', $key)->exists()) {
            throw ValidationException::withMessages(['amount' => __('virtual_cards.action_unavailable')]);
        }
        if ($cents > app(WalletPostingService::class)->availableCents($wallet)) {
            throw ValidationException::withMessages(['amount' => __('business/wallet.validation.amount.insufficient_balance')]);
        }

        $id = (string) Str::uuid();
        DB::table('linked_wallet_debits')->insert([
            'id' => $id, 'request_key' => $key, 'card_id' => $card->id, 'wallet_id' => $wallet->id,
            'amount_cents' => $cents, 'operation' => $operation, 'payload' => Crypt::encrypt($payload),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        app(CardReservations::class)->set($wallet, $card, 'debit:'.$id, $cents);
        \App\Events\Wallet\CardChanged::notify($wallet->user_id);
        SyncVirtualCard::dispatch($card->id)->afterCommit();

        return true;
    }

    public static function pending(string $cardId): ?object
    {
        return DB::table('linked_wallet_debits')->where('card_id', $cardId)->where('status', 'pending')->first();
    }

    // The caller owns the same card mutex as limit updates. Never hold a SQL lock during HTTP.
    public static function confirm(VirtualCard $card, string $id, int $remaining, int $spent): void
    {
        DB::transaction(function () use ($card, $id, $remaining, $spent) {
            $wallet = Wallet::where('user_id', $card->user_id)->lockForUpdate()->findOrFail($card->wallet_id);
            $locked = VirtualCard::lockForUpdate()->findOrFail($card->id);
            $row = DB::table('linked_wallet_debits')->where('id', $id)->where('wallet_id', $wallet->id)
                ->where('card_id', $card->id)->where('status', 'pending')->lockForUpdate()->first();
            $user = User::findOrFail($wallet->user_id);
            $ledger = app(WalletPostingService::class);
            $holds = app(CardReservations::class);
            if (!$row || $locked->limit_request_id || !app(CompanyCards::class)->eligible($user, 'live')
                || !app(VirtualCardSettings::class)->matchesIssuer('live', $locked->issuer_account)
                || !in_array($locked->status, ['active', 'inactive'], true) || $wallet->currency !== 'USD' || (int) $locked->user_id !== (int) $wallet->user_id
                || (int) $locked->wallet_id !== (int) $wallet->id || $wallet->payment_review_required || $locked->issue || $locked->provider_id !== $card->provider_id
                || $locked->issuer_account !== $card->issuer_account || !$locked->wallet_posting
                || !self::cards($wallet)->whereKey($card->id)->exists()
                || $holds->held('debit:'.$id) !== (int) $row->amount_cents
                || (int) $wallet->virtual_card_debt_cents > 0
                || $spent !== self::consumed($locked)
                || $remaining < 0 || $remaining > $ledger->availableCents($wallet)
                || (int) $wallet->virtual_card_reserved_cents + (int) $wallet->payment_hold_cents
                    > (int) round((float) $wallet->balance->getAmount() * 100)) {
                return;
            }

            // The hold becomes a posting atomically, including the recipient or withdrawal record.
            $input = Crypt::decrypt($row->payload);
            $holds->set($wallet, $locked, 'debit:'.$id, 0);
            DB::table('linked_wallet_debits')->where('id', $id)->update(['status' => 'posting']);
            switch ($row->operation) {
                case 'transfer':
                    $recipient = Wallet::where('user_id', $input['owner'])->findOrFail($input['recipient']);
                    $posted = $ledger->transfer($user, $recipient, $row->amount_cents, $input['commissionPercentage'], $input['requestKey'], $input['message']);
                    break;
                case 'cashout':
                    $posted = (new CashoutService($user->id))->createCashout($input);
                    break;
                case 'creator':
                    $posted = $ledger->postLocked($wallet, $row->amount_cents, TransactionDirection::OUTGOING, TransactionType::ADJUSTMENT,
                        $input['metadata'], $row->request_key, $wallet->currency);
                    DB::table('creator_earning_adjustments')->insert($input['adjustment'] + ['created_at' => now(), 'updated_at' => now()]);
                    break;
                case 'adjustment':
                    $posted = $ledger->post($user, $row->amount_cents, TransactionDirection::OUTGOING, TransactionType::ADJUSTMENT,
                        $input['metadata'], $row->request_key, $input['currency'], $input['commission']);
                    break;
                default:
                    throw new \LogicException('Unknown linked debit operation.');
            }
            if ($posted instanceof PendingWalletDebit || $posted === null) {
                throw new \LogicException('Linked debit was not posted.');
            }
            \App\Events\Wallet\CardChanged::notify($wallet->user_id);
            DB::table('linked_wallet_debits')->where('id', $id)->update([
                'status' => 'completed', 'payload' => null, 'confirmed_cents' => $remaining, 'updated_at' => now(),
            ]);
        }, 3);
    }

    public static function cancelClosed(VirtualCard $card): void
    {
        DB::transaction(function () use ($card) {
            $wallet = Wallet::where('user_id', $card->user_id)->lockForUpdate()->findOrFail($card->wallet_id);
            $locked = VirtualCard::where('wallet_id', $wallet->id)->where('user_id', $wallet->user_id)
                ->lockForUpdate()->findOrFail($card->id);
            $intent = self::pending($locked->id);
            if (!$intent || !in_array($locked->status, VirtualCard::TERMINAL, true)) return;

            app(CardReservations::class)->set($wallet, $locked, 'debit:'.$intent->id, 0);
            \App\Events\Wallet\CardChanged::notify($wallet->user_id);
            DB::table('linked_wallet_debits')->where('id', $intent->id)->update([
                'status' => 'cancelled', 'payload' => null, 'updated_at' => now(),
            ]);
        }, 3);
    }

    public static function consumed(VirtualCard $card): int
    {
        $net = DB::table('virtual_card_transactions')->where('card_id', $card->id)
            ->selectRaw('COALESCE(SUM(debited_cents - credited_cents), 0) AS net')->value('net');
        $held = DB::table('virtual_card_reservations')->where('card_id', $card->id)
            ->where('reference', 'like', 'spend:%')->sum('held_cents');

        return max(0, (int) $net + (int) $held);
    }
}
