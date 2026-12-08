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
        $mismatches = 0;
        Ad::query()->where('billing_policy_version', FixedViewCampaignBudget::VERSION)
            ->select(['ads.id', 'ads.spent_budget', 'ads.total_budget', 'ads.funding_metadata'])
            ->addSelect(['recorded' => $daily])
            ->eachById(function (Ad $ad) use (&$mismatches) {
                $spent = BangladeshAdBudget::cents($ad->spent_budget);
                $funded = BangladeshAdBudget::cents(data_get($ad->funding_metadata, 'total_amount'));
                if ($spent === (int) $ad->recorded && $spent <= min($funded, BangladeshAdBudget::cents($ad->total_budget))) return;

                $mismatches++;
                logger()->error('Fixed view spend reconciliation mismatch', [
                    'campaign_id' => $ad->id,
                    'spent_cents' => $spent,
                    'recorded_cents' => (int) $ad->recorded,
                    'funded_cents' => $funded,
                ]);
            }, 500, 'ads.id', 'id');

        $this->line("Fixed view spend mismatches: {$mismatches}");

        return $mismatches === 0 ? self::SUCCESS : self::FAILURE;
    }
}
