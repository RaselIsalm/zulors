<?php

namespace App\Services\Ad;

use App\Models\Ad;
use Illuminate\Support\Facades\DB;

final class FixedCampaignFundingLedger
{
    // The campaign row is locked by the caller. Its metadata holds the current
    // allocation for delivery queries, while the ledger retains each allocation.
    public static function record(Ad $ad, array $funding, ?array $refund = null): void
    {
        if (! FixedViewCampaignBudget::applies($ad) || empty($funding['allocation_id'])) {
            return;
        }

        $at = now();
        DB::table('ad_funding_allocations')->updateOrInsert(['id' => $funding['allocation_id']], fn (bool $exists) => [
            ...($exists ? [] : ['created_at' => $at]),
            'ad_id' => $ad->id,
            'cash_cents' => BangladeshAdBudget::cents($funding['cash_amount'] ?? 0),
            'reward_cents' => BangladeshAdBudget::cents($funding['reward_amount'] ?? 0),
            'spent_before_cents' => BangladeshAdBudget::cents($funding['spent_at_allocation'] ?? 0),
            'spent_cents' => max(0, BangladeshAdBudget::cents($ad->spent_budget)
                - BangladeshAdBudget::cents($funding['spent_at_allocation'] ?? 0)),
            'cash_refunded_cents' => BangladeshAdBudget::cents($refund['cash'] ?? 0),
            'reward_refunded_cents' => BangladeshAdBudget::cents($refund['reward'] ?? 0),
            'is_open' => $refund === null ? true : null,
            'settled_at' => $refund === null ? null : $at,
            'updated_at' => $at,
        ]);
    }
}
