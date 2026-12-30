<?php

namespace App\Services\Issuing;

use App\Enums\Wallet\TransactionDirection;
use App\Enums\Wallet\TransactionType;
use App\Models\User;
use App\Models\VirtualCard;
use App\Models\Wallet;
use App\Services\Wallet\WalletPostingService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class CardActivity
{
    private const STATES = ['AUTHORIZED', 'CLEARED', 'REVERSED', 'EXPIRED', 'DECLINED', 'VERIFIED'];

    public function __construct(
        private Airwallex $airwallex,
        private WalletPostingService $ledger,
        private CardReservations $reservations,
        private CompanyCards $company,
    ) {}

    public function authorize(array $data, string $nonce, string $mode): bool
    {
        $card = VirtualCard::where('provider_mode', $mode)->where('provider_id', $data['card_id'])->first();
        if (! $card) {
            return false;
        }

        return DB::transaction(function () use ($card, $data, $nonce, $mode) {
            $wallet = Wallet::lockForUpdate()->find($card->wallet_id);
            if (! $wallet || (int) $wallet->user_id !== (int) $card->user_id) {
                return false;
            }
            $card->refresh();
            if (($mode === 'live') !== $card->wallet_posting) {
                return false;
            }
            $event = $data['card_transaction_event_id'];
            $transaction = $data['card_transaction_id'];
            $transactionKey = self::modeKey($mode, $transaction);
            $nonceKey = self::modeKey($mode, 'nonce:'.hash('sha256', $nonce));
            if ($record = DB::table('virtual_card_receipts')->where('id', $nonceKey)->first()) {
                if ($record->resource_id !== $event) {
                    return false;
                }
            } elseif (! $this->record($nonceKey, $event, 'nonce')) {
                return false;
            }

            $key = self::modeKey($mode, 'auth:'.$event);
            $fingerprint = hash('sha256', json_encode([$card->id, $transaction, $data['transaction_type'],
                $data['transaction_category'] ?? '', $data['transaction_currency'], self::cents($data['transaction_amount']),
                $data['billing_order'] ?? []], JSON_THROW_ON_ERROR));
            if ($record = DB::table('virtual_card_receipts')->where('id', $key)->first()) {
                return $record->resource_id === $transaction && $record->fingerprint === $fingerprint && $record->result === 'authorized';
            }

            if (! $this->record($key, $transaction, 'authorization', $fingerprint)) {
                return false;
            }
            $amount = self::cents($data['transaction_amount']);
            $stored = DB::table('virtual_card_transactions')->where('id', $transactionKey)->first();
            $reference = 'spend:'.$transactionKey;
            $reservation = DB::table('virtual_card_reservations')->where('reference', $reference)->first();
            $held = (int) ($reservation->held_cents ?? 0);
            // Clearing can consume an existing authorization. Only reserve the uncovered amount.
            $delta = $data['transaction_type'] === 'CLEARING' ? max(0, $amount - $held) : $amount;
            $owner = $card->issuer_account ? User::find($card->user_id) : null;
            $approve = $card->status === 'active' && ! $card->freeze_requested
                && (! $reservation || ($reservation->card_id === $card->id
                    && ($delta === 0 || $reservation->period === now('UTC')->format('Y-m'))))
                && (! $card->issuer_account || ($card->issuer_account === ($data['account_id'] ?? null)
                    && $owner && $this->company->eligible($owner, $mode)
                    && $delta <= $this->company->monthlyRemaining($card)))
                && $wallet->currency === 'USD' && ! $wallet->payment_review_required
                && $data['transaction_currency'] === 'USD'
                && collect($data['billing_order'] ?? [])->every(fn ($item) => ($item['currency'] ?? '') === 'USD')
                && in_array($data['transaction_type'], ['AUTHORIZATION', 'CLEARING'], true)
                && ($data['transaction_category'] ?? '') === 'PURCHASE'
                && $amount !== null && $amount > 0
                && ($card->wallet_posting ? $this->ledger->availableCents($wallet) >= $delta : $this->company->available($wallet, $mode) >= $delta)
                && (! $stored || ($stored->card_id === $card->id && $stored->status === 'AUTHORIZED'));
            if ($approve) {
                $this->reservations->set($wallet, $card, $reference, $held + $delta);
            }
            $this->complete($key, $approve ? 'authorized' : 'declined');
            $this->complete($nonceKey, 'used');

            return $approve;
        }, 2);
    }

    public function reconcile(string $transactionId, string $mode): bool
    {
        $data = $this->airwallex->request('GET', 'card_transactions/'.rawurlencode($transactionId), mode: $mode);
        if (($data['id'] ?? null) !== $transactionId) {
            return false;
        }
        $this->apply($data, $mode);

        return DB::table('virtual_card_transactions')->where('id', self::modeKey($mode, $transactionId))->exists();
    }

    public function reconcileRecent(string $mode): void
    {
        // Open authorizations can outlive the provider's default list date window.
        $prefix = 'spend:'.self::modeKey($mode, '');
        DB::table('virtual_card_reservations')->where('reference', 'like', $prefix.'%')
            ->whereIn('card_id', VirtualCard::where('provider_mode', $mode)->select('id'))
            ->chunkById(100, function ($rows) use ($mode, $prefix) {
                foreach ($rows as $row) {
                    try {
                        $this->reconcile(substr($row->reference, strlen($prefix)), $mode);
                    } catch (AirwallexUnavailable $error) {
                        if ($error->status !== 404) {
                            throw $error;
                        }
                    }
                }
            }, 'reference');
        $query = ['from_created_at' => now()->subDays(2)->utc()->toIso8601String(), 'page_size' => 100];
        do {
            $page = $this->airwallex->request('GET', 'card_transactions', $query, $mode);
            foreach ($page['items'] ?? [] as $transaction) {
                $this->apply($transaction, $mode);
            }
            $next = $page['page_after'] ?? null;
            if ($next === ($query['page'] ?? null)) {
                break;
            }
            $query['page'] = $next;
        } while (filled($next));
    }

    public function apply(array $data, string $mode): void
    {
        $id = $data['id'] ?? null;
        $status = $data['status'] ?? null;
        if (! self::validId($id) || ! filled($data['card_id'] ?? null) || ! in_array($status, self::STATES, true)) {
            return;
        }
        $card = VirtualCard::where('provider_mode', $mode)->where('provider_id', $data['card_id'])->first();
        if (! $card) {
            return;
        }

        $id = self::modeKey($mode, $id);
        DB::transaction(function () use ($card, $data, $id, $status, $mode) {
            $wallet = Wallet::lockForUpdate()->findOrFail($card->wallet_id);
            if ((int) $wallet->user_id !== (int) $card->user_id
                || ($card->issuer_account && $card->issuer_account !== config("issuing.$mode.account"))) {
                return;
            }
            $entry = DB::table('virtual_card_transactions')->where('id', $id)->first();
            $updated = isset($data['updated_at']) ? Carbon::parse($data['updated_at'])->utc() : null;
            if ($entry && ($entry->card_id !== $card->id
                || (! $updated && $entry->provider_updated_at)
                || ($updated && $entry->provider_updated_at && $updated->lt(Carbon::parse($entry->provider_updated_at, 'UTC')))
                || ($status === 'AUTHORIZED' && $entry->status !== 'AUTHORIZED'))) {
                return;
            }
            $amounts = $data['billing_amounts'] ?? [];
            $debit = self::cents($amounts['total_debited'] ?? 0);
            $credit = self::cents($amounts['total_credited'] ?? 0);
            $pending = self::cents($amounts['total_pending'] ?? 0);
            $postedDebit = (int) ($entry->debited_cents ?? 0);
            $postedCredit = (int) ($entry->credited_cents ?? 0);
            $ref = 'spend:'.$id;
            $reservation = DB::table('virtual_card_reservations')->where('reference', $ref)->first();
            if ($reservation && $reservation->card_id !== $card->id) {
                return;
            }
            $held = (int) ($reservation->held_cents ?? 0);
            $issue = null;

            if (($card->provider_mode === 'live') !== $card->wallet_posting) {
                $issue = 'settlement_wallet_review';
            } elseif (($amounts['currency'] ?? null) !== 'USD' || $wallet->currency !== 'USD'
                || ($status === 'AUTHORIZED' && ! isset($amounts['total_pending']))
                || $debit === null || $credit === null || $pending === null) {
                $issue = 'unsupported_billing';
            } elseif ($debit < $postedDebit || $credit < $postedCredit) {
                $issue = 'provider_totals_changed';
            } elseif ($debit > $postedDebit + $held || $pending > $held - ($debit - $postedDebit)) {
                $issue = 'unreserved_settlement';
            } elseif ($debit > $postedDebit && $wallet->payment_review_required) {
                $issue = 'settlement_wallet_review';
            } else {
                $this->reservations->set($wallet, $card, $ref, $pending);
                $meta = ['source' => ['name' => 'Airwallex'], 'reason' => 'virtual_card_activity', 'issuer_transaction_id' => $data['id'], 'card_id' => $card->id, 'last_four' => $card->last_four];
                if ($debit > $postedDebit) {
                    if ($card->wallet_posting) {
                        $this->ledger->postLocked($wallet, $debit - $postedDebit, TransactionDirection::OUTGOING,
                            TransactionType::PAYMENT, $meta, 'virtual-card:'.$id.':debit:'.$debit, 'USD');
                    }
                    if (! $card->wallet_posting && $card->issuer_account) {
                        $this->company->demoPosting($wallet, $id.':debit:'.$debit, $postedDebit - $debit);
                    }
                    $postedDebit = $debit;
                }
                if ($credit > $postedCredit) {
                    if ($card->wallet_posting) {
                        $this->ledger->postLocked($wallet, $credit - $postedCredit, TransactionDirection::INCOMING,
                            TransactionType::REFUND, $meta, 'virtual-card:'.$id.':credit:'.$credit, 'USD');
                    }
                    if (! $card->wallet_posting && $card->issuer_account) {
                        $this->company->demoPosting($wallet, $id.':credit:'.$credit, $credit - $postedCredit);
                    }
                    $postedCredit = $credit;
                }
            }
            $merchant = data_get($data, 'merchant.name') ?? data_get($data, 'merchant.full_name') ?? data_get($data, 'merchant.additional_merchant_info.merchant_brand_name');
            DB::table('virtual_card_transactions')->updateOrInsert(['id' => $id], [
                'card_id' => $card->id,
                'status' => $status,
                'merchant' => is_string($merchant) ? Str::limit($merchant, 250, '') : null,
                'currency' => ($amounts['currency'] ?? null) === 'USD' ? 'USD' : null,
                'amount_cents' => max($debit ?? 0, $credit ?? 0, self::cents($amounts['total_authorized'] ?? 0) ?? 0,
                    self::cents($amounts['total_declined'] ?? 0) ?? 0),
                'period' => $entry->period ?? $reservation->period ?? Carbon::parse($data['created_at'] ?? 'now')->utc()->format('Y-m'),
                'debited_cents' => $postedDebit,
                'credited_cents' => $postedCredit,
                'issue' => $issue,
                'occurred_at' => isset($data['created_at']) ? Carbon::parse($data['created_at'])->utc() : null,
                'provider_updated_at' => $updated,
                'created_at' => $entry->created_at ?? now(),
                'updated_at' => now(),
            ]);
        }, 3);
    }

    public function record(string $key, string $resource, string $kind, ?string $fingerprint = null): bool
    {
        return DB::table('virtual_card_receipts')->insertOrIgnore([
            'id' => $key, 'resource_id' => $resource, 'kind' => $kind, 'fingerprint' => $fingerprint, 'created_at' => now(), 'updated_at' => now(),
        ]) === 1;
    }

    public function complete(string $key, string $result): void
    {
        DB::table('virtual_card_receipts')->where('id', $key)->update([
            'result' => $result, 'processed_at' => now(), 'updated_at' => now(),
        ]);
    }

    public static function modeKey(string $mode, string $id): string
    {
        return $mode === 'live' ? 'live:'.$id : $id;
    }

    public static function validId(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-zA-Z0-9_-]{1,100}$/D', $value) === 1;
    }

    private static function cents(mixed $amount): ?int
    {
        if (! is_numeric($amount) || ! preg_match('/^\d{1,10}(\.\d{1,2})?$/D', (string) $amount)) {
            return null;
        }

        return (int) round((float) $amount * 100);
    }
}
