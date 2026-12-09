<?php

namespace App\Console\Commands;

use App\Models\Ad;
use App\Services\Ad\BangladeshAdBudget;
use App\Services\Ad\FixedViewCampaignBudget;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class AuditFixedViewSpend extends Command
{
    protected $signature = 'ads:audit-fixed-view-spend';
    protected $description = 'Compare fixed-rate campaign spend with recorded daily charges and funding';

    public function handle(): int
    {
        $daily = DB::table('ad_daily_spend')->selectRaw('SUM(spent_cents)')->whereColumn('ad_id', 'ads.id');
        $deliveries = DB::table('ad_deliveries')->selectRaw('COALESCE(SUM(charged_cents), 0)')
            ->whereColumn('ad_id', 'ads.id')->whereNotNull('viewable_at');
        $unreconciledDeliveries = DB::table('ad_deliveries')->selectRaw('COUNT(*)')
            ->whereColumn('ad_id', 'ads.id')->whereNotNull('viewable_at')->whereNull('charged_cents');
        $mismatches = 0;
        $unreconciled = 0;
        Ad::query()->where('billing_policy_version', FixedViewCampaignBudget::VERSION)
            ->select(['ads.id', 'ads.spent_budget', 'ads.total_budget', 'ads.funding_metadata'])
            ->addSelect(['recorded' => $daily])
            ->addSelect(['delivery_charges' => $deliveries, 'unreconciled_deliveries' => $unreconciledDeliveries])
            ->eachById(function (Ad $ad) use (&$mismatches, &$unreconciled) {
                $spent = BangladeshAdBudget::cents($ad->spent_budget);
                $funded = BangladeshAdBudget::cents(data_get($ad->funding_metadata, 'total_amount'));
                $recorded = (int) $ad->recorded;
                $deliveryCharges = (int) $ad->delivery_charges;
                $unreconciledForCampaign = (int) $ad->unreconciled_deliveries;
                $unreconciled += $unreconciledForCampaign;
                if ($spent === $recorded
                    && ($unreconciledForCampaign > 0 || $spent === $deliveryCharges)
                    && $spent <= min($funded, BangladeshAdBudget::cents($ad->total_budget))) {
                    if ($unreconciledForCampaign > 0) {
                        logger()->warning('Fixed view delivery charge receipts need reconciliation', [
                            'campaign_id' => $ad->id,
                            'unreconciled_viewable_deliveries' => $unreconciledForCampaign,
                        ]);
                    }

                    return;
                }

                $mismatches++;
                logger()->error('Fixed view spend reconciliation mismatch', [
                    'campaign_id' => $ad->id,
                    'spent_cents' => $spent,
                    'recorded_cents' => $recorded,
                    'delivery_charge_cents' => $deliveryCharges,
                    'unreconciled_viewable_deliveries' => $unreconciledForCampaign,
                    'funded_cents' => $funded,
                ]);
            }, 500, 'ads.id', 'id');

        $this->line("Fixed view spend mismatches: {$mismatches}");
        $this->line("Viewable deliveries without charge receipts: {$unreconciled}");

        return $mismatches === 0 ? self::SUCCESS : self::FAILURE;
    }
}
