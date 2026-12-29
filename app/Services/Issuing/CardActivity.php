<?php

namespace App\Services\Issuing;

use App\Enums\Wallet\TransactionDirection;
use App\Enums\Wallet\TransactionType;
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
    ) {}

    public function authorize(array $data, string $nonce): bool
    {
        $card = VirtualCard::where('provider_id', $data['card_id'])->first();
        if (! $card) {
            return false;
        }

        return DB::transaction(function () use ($card, $data, $nonce) {
            $wallet = Wallet::lockForUpdate()->find($card->wallet_id);
            if (! $wallet) {
                return false;
            }
            $card->refresh();
            $event = $data['card_transaction_event_id'];
            $transaction = $data['card_transaction_id'];
            $nonceKey = 'nonce:'.hash('sha256', $nonce);
            if ($record = DB::table('virtual_card_receipts')->where('id', $nonceKey)->first()) {
                if ($record->resource_id !== $event) {
                    return false;
                }
            } elseif (! $this->record($nonceKey, $event, 'nonce')) {
                return false;
            }

            $key = 'auth:'.$event;
            if ($record = DB::table('virtual_card_receipts')->where('id', $key)->first()) {
                return $record->resource_id === $transaction && $record->result === 'authorized';
            }

            if (! $this->record($key, $transaction, 'authorization')) {
                return false;
            }
            $amount = self::cents($data['transaction_amount']);
            $stored = DB::table('virtual_card_transactions')->where('id', $transaction)->first();
            $approve = $card->status === 'active' && $wallet->currency === 'USD' && ! $wallet->payment_review_required
                && $data['transaction_currency'] === 'USD'
                && data_get($data, 'billing_order.0.currency', 'USD') === 'USD' && in_array($data['transaction_type'], ['AUTHORIZATION', 'CLEARING'], true)
                && ($data['transaction_category'] ?? '') === 'PURCHASE'
                && $amount !== null && $amount > 0 && $this->ledger->availableCents($wallet) >= $amount
                && (! $stored || ($stored->card_id === $card->id && $stored->status === 'AUTHORIZED'));
            if ($approve) {
                $reference = 'spend:'.$transaction;
                $this->reservations->set($wallet, $card, $reference, $this->reservations->held($reference) + $amount);
            }
            $this->complete($key, $approve ? 'authorized' : 'declined');
            $this->complete($nonceKey, 'used');

            return $approve;
        }, 2);
    }

    public function reconcile(string $transactionId): void
    {
        $this->apply($this->airwallex->request('GET', 'card_transactions/'.rawurlencode($transactionId)));
    }

    public function reconcileRecent(): void
    {
        // Open authorizations can outlive the provider's default list date window.
        DB::table('virtual_card_reservations')->where('reference', 'like', 'spend:%')
            ->chunkById(100, function ($rows) {
                foreach ($rows as $row) {
                    try {
                        $this->reconcile(substr($row->reference, strlen('spend:')));
                    } catch (AirwallexUnavailable $error) {
                        if ($error->status !== 404) {
                            throw $error;
                        }
                    }
                }
            }, 'reference');
        $query = ['from_created_at' => now()->subDays(2)->utc()->toIso8601String(), 'page_size' => 100];
        do {
            $page = $this->airwallex->request('GET', 'card_transactions', $query);
            foreach ($page['items'] ?? [] as $transaction) {
                $this->apply($transaction);
            }
            $next = $page['page_after'] ?? null;
            if ($next === ($query['page'] ?? null)) {
                break;
            }
            $query['page'] = $next;
        } while (filled($next));
    }

    public function apply(array $data): void
    {
        $id = $data['id'] ?? null;
        $status = $data['status'] ?? null;
        if (! self::validId($id) || ! filled($data['card_id'] ?? null) || ! in_array($status, self::STATES, true)) {
            return;
        }
        $card = VirtualCard::where('provider_id', $data['card_id'])->first();
        if (! $card) {
            return;
        }

        DB::transaction(function () use ($card, $data, $id, $status) {
            $wallet = Wallet::lockForUpdate()->findOrFail($card->wallet_id);
            $entry = DB::table('virtual_card_transactions')->where('id', $id)->first();
            $updated = isset($data['updated_at']) ? Carbon::parse($data['updated_at'])->utc() : null;
            if ($entry && ($entry->card_id !== $card->id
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
            $held = $this->reservations->held($ref);
            $issue = null;

            if (($amounts['currency'] ?? null) !== 'USD' || $wallet->currency !== 'USD'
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
                $meta = ['source' => ['name' => 'Airwallex'], 'reason' => 'virtual_card_activity', 'issuer_transaction_id' => $id];
                if ($debit > $postedDebit) {
                    $this->ledger->postLocked($wallet, $debit - $postedDebit, TransactionDirection::OUTGOING,
                        TransactionType::PAYMENT, $meta, 'virtual-card:'.$id.':debit:'.$debit, 'USD');
                    $postedDebit = $debit;
                }
                if ($credit > $postedCredit) {
                    $this->ledger->postLocked($wallet, $credit - $postedCredit, TransactionDirection::INCOMING,
                        TransactionType::REFUND, $meta, 'virtual-card:'.$id.':credit:'.$credit, 'USD');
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

    public function record(string $key, string $resource, string $kind): bool
    {
        return DB::table('virtual_card_receipts')->insertOrIgnore([
            'id' => $key, 'resource_id' => $resource, 'kind' => $kind, 'created_at' => now(), 'updated_at' => now(),
        ]) === 1;
    }

    public function complete(string $key, string $result): void
    {
        DB::table('virtual_card_receipts')->where('id', $key)->update([
            'result' => $result, 'processed_at' => now(), 'updated_at' => now(),
        ]);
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
