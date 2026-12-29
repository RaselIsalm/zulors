<?php

namespace App\Services\Payment\Binance;

use App\Enums\Payment\PaymentStatus;
use App\Models\BinanceDeposit;
use App\Models\BinanceMailNotice;
use App\Models\Payment;
use App\Models\User;
use App\Services\Payment\DTO\PaymentIntent;
use App\Services\Payment\Handlers\DepositPaymentHandler;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BinanceDepositService
{
    public static function validAddress(string $address): bool
    {
        return (bool) preg_match('/^0x[0-9a-fA-F]{40}$/D', $address) && strtolower($address) !== '0x'.str_repeat('0', 40);
    }

    public static function configured(array $provider): bool
    {
        return ($provider['coin'] ?? '') === 'USDT'
            && self::validAddress($provider['address'] ?? '')
            && (float) config('wallet.deposit.max_amount', 1000000) >= 5;
    }

    public static function validateAmount(string $amount): void
    {
        validator(['amount' => $amount], ['amount' => ['required', 'numeric', 'decimal:0,2',
            'min:5', 'max:'.config('wallet.deposit.max_amount', 1000000)]])->validate();
    }

    public function create(PaymentIntent $intent): BinanceDeposit
    {
        $provider = config('payment.providers.binance', []);
        abort_unless(! empty($provider['status']) && self::configured($provider), 422, __('binance.not_configured'));
        return DB::transaction(function () use ($intent, $provider) {
            $payment = Payment::where('payment_uuid', $intent->metadata['payment_uuid'])->lockForUpdate()->firstOrFail();
            abort_unless($payment->payment_method === 'binance' && $payment->status === PaymentStatus::PENDING, 409);
            abort_unless($payment->currency === 'USD' && $payment->user->wallet?->currency === 'USD', 422, __('binance.usd_wallet_required'));
            $existing = BinanceDeposit::where('payment_id', $payment->id)->first();
            if ($existing) return $existing;
            $amount = BigDecimal::of($payment->amount)->toScale(2, RoundingMode::Unnecessary);
            self::validateAmount((string) $amount);
            return BinanceDeposit::create([
                'payment_id' => $payment->id, 'coin' => 'USDT', 'network' => 'BSC',
                'address' => $provider['address'], 'usd_rate' => '1',
                'crypto_amount' => (string) $amount->strippedOfTrailingZeros(),
                'mail_checkout' => config('binance.mail_checkout'),
                'quote_expires_at' => now()->addMinutes(config('binance.mail_checkout') ? 10 : 30),
            ]);
        }, 3);
    }

    public function submit(BinanceDeposit $deposit, string $transactionHash): void
    {
        validator(['transaction_hash' => $transactionHash], ['transaction_hash' => ['required', 'regex:/^0x[0-9a-fA-F]{64}$/D']])->validate();
        DB::transaction(function () use ($deposit, $transactionHash) {
            $locked = BinanceDeposit::whereKey($deposit->id)->lockForUpdate()->firstOrFail();
            $hash = strtolower($transactionHash);
            if ($locked->transaction_hash === $hash && $locked->state === 'under_review') return;
            abort_unless(! $locked->mail_checkout && $locked->state === 'awaiting_payment', 409, __('binance.claim_locked'));
            // A late payment must still be reported and reviewed; never silently discard transferred funds.
            $locked->update(['transaction_hash' => $hash, 'state' => 'under_review', 'submitted_at' => now()]);
        }, 3);
    }

    public function review(BinanceDeposit $deposit, User $actor, bool $approve, string $note): void
    {
        validator(['review_note' => $note], ['review_note' => ['required', 'string', 'min:20', 'max:2000']])->validate();
        abort_unless($actor->isAdmin() || $actor->isRoot(), 403);
        abort_if($actor->id === $deposit->payment->user_id, 403, __('binance.no_self_approval'));
        DB::transaction(function () use ($deposit, $actor, $approve, $note) {
            $locked = BinanceDeposit::whereKey($deposit->id)->lockForUpdate()->firstOrFail();
            $payment = Payment::whereKey($locked->payment_id)->lockForUpdate()->firstOrFail();
            // A replay is a no-op and cannot change the audit trail or credit the wallet twice.
            if ($locked->state === ($approve ? 'credited' : 'rejected')) return;
            $canRejectUnverified = ! $approve && $locked->mail_checkout && $locked->state === 'awaiting_payment';
            abort_unless(($locked->state === 'under_review' || $canRejectUnverified)
                && $payment->status === PaymentStatus::PENDING, 409);
            if ($approve) {
                $this->reserveReceipt($locked, $locked->transaction_hash, 'bsc_tx');
                $locked->update(['state' => 'credited', 'reviewed_by' => $actor->id, 'review_note' => $note, 'reviewed_at' => now()]);
                (new DepositPaymentHandler($payment))->handleSuccess();
                abort_unless($payment->fresh()->status === PaymentStatus::COMPLETED, 409);
            } else {
                $payment->update(['status' => PaymentStatus::FAILED]);
                if ($canRejectUnverified) {
                    $locked->update(['submitted_at' => now()]);
                }
            }
            $locked->update(['state' => $approve ? 'credited' : 'rejected', 'reviewed_by' => $actor->id,
                'review_note' => $note, 'reviewed_at' => now()]);
        }, 3);
    }

    public function verifyInternal(
        BinanceDeposit $deposit, User $actor, string $reference, string $amount, Carbon $paidAt,
        string $note, ?int $noticeId
    ): void {
        abort_unless(config('binance.mail_checkout') && ($actor->isAdmin() || $actor->isRoot()), 403);
        $reference = preg_replace('/^Off-chain Transfer\s+/i', '', trim($reference));
        validator([
            'binance_reference' => $reference,
            'verified_amount' => $amount,
            'review_note' => $note,
        ], [
            'binance_reference' => ['required', 'regex:/^[1-9][0-9]{0,31}$/D'],
            'verified_amount' => ['required', 'numeric', 'decimal:0,18', 'gt:0'],
            'review_note' => ['required', 'string', 'min:20', 'max:2000'],
        ])->validate();

        DB::transaction(function () use ($deposit, $actor, $reference, $amount, $paidAt, $note, $noticeId) {
            $order = BinanceDeposit::whereKey($deposit->id)->lockForUpdate()->firstOrFail();
            $payment = Payment::whereKey($order->payment_id)->lockForUpdate()->firstOrFail();
            abort_if($actor->id === $payment->user_id, 403, __('binance.no_self_approval'));
            if (in_array($order->state, ['processing', 'credited'], true) && $order->binance_reference === $reference) {
                return;
            }
            abort_unless(in_array($order->state, ['awaiting_payment', 'rejected'], true)
                && in_array($payment->status, [PaymentStatus::PENDING, PaymentStatus::FAILED], true)
                && $payment->payment_method === 'binance' && $payment->currency === 'USD'
                && $order->coin === 'USDT' && $order->network === 'BSC' && $order->usd_rate === '1'
                && $order->transaction_hash === null, 409, __('binance.claim_locked'));

            if (! BigDecimal::of($amount)->isEqualTo($order->crypto_amount)
                || ! BigDecimal::of($amount)->isEqualTo($payment->amount)) {
                throw ValidationException::withMessages(['verified_amount' => __('binance.receipt_amount_mismatch')]);
            }
            if ($paidAt->lt($order->created_at) || $paidAt->gt(now())) {
                throw ValidationException::withMessages(['verified_paid_at' => __('binance.receipt_time_mismatch')]);
            }

            if ($noticeId !== null) {
                $notice = BinanceMailNotice::whereKey($noticeId)->lockForUpdate()->firstOrFail();
                if (! BigDecimal::of($notice->amount)->isEqualTo($amount)) {
                    throw ValidationException::withMessages(['verified_amount' => __('binance.receipt_amount_mismatch')]);
                }
            }

            $this->reserveReceipt($order, $reference, 'internal', $noticeId);
            $order->update([
                'state' => 'processing', 'binance_reference' => $reference,
                'binance_paid_at' => $paidAt->timestamp,
                'submitted_at' => now(), 'reviewed_at' => now(), 'reviewed_by' => $actor->id,
                'review_note' => $note, 'credit_after' => now()->addSeconds(5),
            ]);
        }, 3);
    }

    public function finalizeInternal(int $id): void
    {
        DB::transaction(function () use ($id) {
            $order = BinanceDeposit::whereKey($id)->lockForUpdate()->first();
            if (! $order || $order->state !== 'processing' || ! $order->credit_after
                || $order->credit_after->isFuture() || ! $order->binance_reference) {
                return;
            }
            $payment = Payment::whereKey($order->payment_id)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($payment->status, [PaymentStatus::PENDING, PaymentStatus::FAILED], true)
                && BigDecimal::of($payment->amount)->isEqualTo($order->crypto_amount), 409);
            $order->update(['state' => 'credited', 'credit_after' => null]);
            (new DepositPaymentHandler($payment))->handleSuccess();
            abort_unless($payment->fresh()->status === PaymentStatus::COMPLETED, 409);
        }, 3);
    }

    private function reserveReceipt(BinanceDeposit $order, string $reference, string $kind, ?int $noticeId = null): void
    {
        $key = ['network' => $order->network, 'transaction_hash' => $reference, 'kind' => $kind];
        DB::table('binance_deposit_receipts')->insertOrIgnore($key + [
            'mail_notice_id' => $noticeId,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $receipt = DB::table('binance_deposit_receipts')->where($key)->lockForUpdate()->first();
        if (! $receipt || ($receipt->payment_id !== null && (int) $receipt->payment_id !== $order->payment_id)) {
            throw ValidationException::withMessages([
                $kind === 'internal' ? 'binance_reference' : 'review_note' => __('binance.already_credited'),
            ]);
        }
        DB::table('binance_deposit_receipts')->where('id', $receipt->id)->update([
            'payment_id' => $order->payment_id, 'updated_at' => now(),
        ]);
    }
}
