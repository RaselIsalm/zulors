<?php

namespace App\Services\Payment\NowPayments;

use App\Settings\Acquiring\NowPaymentsSettings;
use Illuminate\Support\Facades\DB;
use Throwable;

final class NowPaymentsInbox
{
    // Only called after IPN authentication. Never persist a signature, address or customer information.
    public static function receive(array $data, string $mode): bool
    {
        $payload = self::safePayload($data);
        $key = ['provider' => 'nowpayments', 'provider_event_id' => hash('sha256', $mode.'|'.$payload)];
        DB::table('payment_webhook_events')->insertOrIgnore($key + [
            'object_id' => $data['order_id'], 'event_type' => 'ipn.'.substr(is_string($data['payment_status'] ?? null) ? $data['payment_status'] : 'unknown', 0, 48),
            'payload' => $payload, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $id = DB::table('payment_webhook_events')->where($key)->value('id');
        if (!$id) throw new \RuntimeException('Failed to persist NOWPayments receipt');

        return self::process($id);
    }

    public static function process(int $id): bool
    {
        if (!NowPaymentsSettings::available()) return false;
        $query = DB::table('payment_webhook_events')->where('provider','nowpayments')->where('id',$id);
        try {
            return DB::transaction(function () use ($query) {
                $row = (clone $query)->lockForUpdate()->firstOrFail();
                if ($row->status === 'processed') return true;
                if ($row->status === 'rejected') return false;
                $accepted = app(NowPaymentsCheckout::class)->applyStatus(json_decode($row->payload, true, 32, JSON_THROW_ON_ERROR));
                $query->update([
                    'status' => $accepted ? 'processed' : 'rejected', 'attempts' => $row->attempts + 1,
                    'processed_at' => now(), 'updated_at' => now(), 'last_error' => $accepted ? null : 'unmatched',
                ]);
                return $accepted;
            }, 3);
        } catch (Throwable $error) {
            $query->whereIn('status', ['pending','failed'])->update([
                'attempts' => DB::raw('attempts + 1'), 'last_error' => 'processing_failed',
                'status' => 'failed', 'updated_at' => now(),
            ]);
            throw $error;
        }
    }

    public static function safePayload(array $data): string
    {
        $payload = array_intersect_key($data, array_flip([
            'order_id','invoice_id','payment_id','payment_status','price_amount','price_currency',
            'pay_currency','actually_paid_currency','pay_amount','actually_paid','actually_paid_at_fiat',
            'outcome_amount','outcome_currency','network','payin_hash','transaction_hash','txid','updated_at',
        ]));
        ksort($payload);
        return json_encode($payload, JSON_THROW_ON_ERROR);
    }
}
