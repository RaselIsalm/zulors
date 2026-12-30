<?php

namespace App\Services\Payment\NowPayments;

use App\Models\Payment;
use Illuminate\Support\Facades\DB;

final class NowPaymentsAttempt
{
    public const STATUSES = [
        'waiting','confirming','confirmed','sending','finished','failed','expired',
        'partially_paid','refunded','wrong_asset_confirmed','cancelled',
    ];
    public const PROCESSING = ['confirming','confirmed','sending'];
    public const CLOSED = ['failed','expired','cancelled'];

    public static function record(Payment $payment, array $payload, bool $sameQuote, array $previous): ?array
    {
        $id = (string) $payload['payment_id'];
        $status = $payload['payment_status'];
        $mode = data_get($payment->metadata, 'nowpayments.mode', 'sandbox');
        $prior = $previous['status'] ?? '';
        // A late, less informative notification must not reopen a terminal attempt.
        if (($prior === 'refunded' && $status !== 'refunded')
            || ($prior === 'finished' && !in_array($status, ['finished','refunded'], true))
            || (in_array($prior, ['partially_paid','wrong_asset_confirmed'], true)
                && !in_array($status, ['finished','refunded','partially_paid','wrong_asset_confirmed','cancelled'], true))
            || ($prior === 'sending' && in_array($status, ['confirming','confirmed'], true))
            || ($prior === 'confirmed' && $status === 'confirming')
            || ($status === 'waiting' && in_array($prior, [...self::PROCESSING, ...self::CLOSED], true))) {
            return $previous;
        }

        $details = NowPaymentsAmounts::details($payload);
        $asset = $details['pay_currency'] ?? null;
        $sameAsset = filled($asset) && (!isset($previous['currency']) || $previous['currency'] === $asset)
            && (!isset($payload['actually_paid_currency']) || $asset === $payload['actually_paid_currency']);
        $paid = NowPaymentsAmounts::amount($payload['actually_paid'] ?? null);
        $expected = NowPaymentsAmounts::amount($payload['pay_amount'] ?? null);
        $funded = $paid?->isPositive() || ($previous['funded'] ?? false)
            || in_array($status, [...self::PROCESSING,'finished','partially_paid','wrong_asset_confirmed','refunded'], true);
        $reason = match (true) {
            !$sameQuote => 'quote_mismatch',
            $status === 'refunded' => 'refunded',
            $status === 'wrong_asset_confirmed' || ($funded && !$sameAsset) => 'wrong_asset',
            $status === 'partially_paid' => 'underpaid',
            in_array($status, self::CLOSED, true) && $funded => 'funds_on_closed_attempt',
            $status !== 'finished' => null,
            !$expected?->isPositive() || $paid === null => 'missing_amount',
            $paid->isLessThan($expected) => 'underpaid',
            $paid->isGreaterThan($expected) => 'overpaid',
            default => null,
        };

        $key = ['mode' => $mode, 'provider_id' => $id];
        $query = DB::table('nowpayment_attempts')->where($key);
        $stored = $query->first();
        if ($stored && (int) $stored->payment_id !== $payment->id) return null;
        $oldDetails = $stored ? json_decode($stored->details, true) : [];
        $details = array_replace($oldDetails, $details);
        $data = [
            'status' => $status, 'review_reason' => $reason, 'txid' => $details['txid'] ?? null,
            'details' => json_encode($details, JSON_THROW_ON_ERROR), 'updated_at' => now(),
        ];
        if ($stored) {
            $query->update($data);
        } else {
            DB::table('nowpayment_attempts')->insert($key + $data + ['payment_id' => $payment->id, 'created_at' => now()]);
        }

        return [
            'status' => $status, 'currency' => $previous['currency'] ?? $asset, 'funded' => $funded,
            'review' => $reason !== null && $reason !== 'overpaid', 'reason' => $reason,
            'eligible' => $status === 'finished' && ($reason === null || $reason === 'overpaid'),
            'details' => $details,
        ];
    }
}
