<?php

namespace App\Services\Ad;

use App\Models\Ad;
use App\Models\AdDelivery;
use Illuminate\Support\Facades\DB;

final class AdChargeReceiptService
{
    public function record(
        Ad $ad,
        string $deliveryId,
        string $eventType,
        int $amountCents,
        ?string $allocationId,
        ?int $sourceEventId = null,
        ?string $creativeVersion = null,
        ?AdDelivery $delivery = null,
    ): void {
        if ($amountCents < 1 || ! FixedViewCampaignBudget::applies($ad)) return;

        $delivery ??= AdDelivery::query()->where('delivery_id', $deliveryId)->first();
        $occurredAt = $eventType === 'billable_impression' ? $delivery?->viewable_at : $delivery?->cta_clicked_at;
        $currency = $ad->user?->wallet?->currency ?: 'USD';
        $receiptKey = $eventType.':'.$deliveryId;

        DB::table('ad_charge_receipts')->insertOrIgnore([
            'ad_id' => $ad->id,
            'receipt_key' => $receiptKey,
            'delivery_id' => $deliveryId,
            'source_event_id' => $sourceEventId,
            'allocation_id' => $allocationId,
            'event_type' => $eventType,
            'amount_cents' => $amountCents,
            'currency' => strtoupper($currency),
            'billing_policy_version' => $ad->billing_policy_version,
            'creative_version' => $creativeVersion ?? $delivery?->approved_creative_version,
            'occurred_at' => $occurredAt ?? now(),
            'created_at' => now(),
        ]);
    }
}
