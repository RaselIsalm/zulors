<?php

namespace App\Console\Commands;

use App\Enums\Ad\AdEventType;
use App\Models\AdDelivery;
use App\Models\AdEvent;
use App\Services\Ad\AdChargeReceiptService;
use App\Services\Ad\FixedViewCampaignBudget;
use Illuminate\Console\Command;

class BackfillAdChargeReceipts extends Command
{
    protected $signature = 'ads:backfill-charge-receipts';
    protected $description = 'Copy retained fixed-campaign charges into the permanent receipt ledger';

    public function handle(AdChargeReceiptService $receipts): int
    {
        $views = 0;
        AdDelivery::query()->where('charged_cents', '>', 0)->with(['ad.user.wallet', 'billableChargeEvent'])
            ->chunkById(500, function ($deliveries) use ($receipts, &$views) {
                foreach ($deliveries as $delivery) {
                    if (! $delivery->ad || ! FixedViewCampaignBudget::applies($delivery->ad)) continue;
                    $receipts->record(
                        $delivery->ad,
                        $delivery->delivery_id,
                        AdEventType::BILLABLE_IMPRESSION->value,
                        (int) $delivery->charged_cents,
                        $delivery->billableChargeEvent?->billing_allocation_id,
                        $delivery->billableChargeEvent?->id,
                        $delivery->approved_creative_version,
                        $delivery,
                    );
                    $views++;
                }
            });

        $clicks = 0;
        AdEvent::query()->where('event_type', AdEventType::CTA_CLICK->value)->where('charged_cents', '>', 0)
            ->whereNotNull('delivery_id')->with(['ad.user.wallet', 'delivery'])
            ->chunkById(500, function ($events) use ($receipts, &$clicks) {
                foreach ($events as $event) {
                    if (! $event->ad || ! FixedViewCampaignBudget::applies($event->ad)) continue;
                    $receipts->record(
                        $event->ad,
                        $event->delivery_id,
                        AdEventType::CTA_CLICK->value,
                        (int) $event->charged_cents,
                        $event->billing_allocation_id,
                        $event->id,
                        $event->delivery?->approved_creative_version,
                        $event->delivery,
                    );
                    $clicks++;
                }
            });

        $this->info("Backfilled {$views} view receipt candidates and {$clicks} CTA receipt candidates.");

        return self::SUCCESS;
    }
}
