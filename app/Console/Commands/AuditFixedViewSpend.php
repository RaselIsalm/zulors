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
        $clicks = DB::table('ad_events')->selectRaw('COALESCE(SUM(charged_cents), 0)')
            ->whereColumn('ad_id', 'ads.id')->where('event_type', 'cta_click');
        $receipts = DB::table('ad_charge_receipts')->selectRaw('COALESCE(SUM(amount_cents), 0)')
            ->whereColumn('ad_id', 'ads.id');
        $retainedViewReceipts = DB::table('ad_charge_receipts')->join('ad_deliveries', function ($join): void {
            $join->on('ad_deliveries.delivery_id', '=', 'ad_charge_receipts.delivery_id')
                ->on('ad_deliveries.ad_id', '=', 'ad_charge_receipts.ad_id');
        })->selectRaw('COALESCE(SUM(ad_charge_receipts.amount_cents), 0)')
            ->whereColumn('ad_charge_receipts.ad_id', 'ads.id')
            ->where('ad_charge_receipts.event_type', 'billable_impression');
        $clickReceipts = DB::table('ad_charge_receipts')->selectRaw('COALESCE(SUM(amount_cents), 0)')
            ->whereColumn('ad_id', 'ads.id')->where('event_type', 'cta_click');
        $missingViewReceipts = DB::table('ad_deliveries')->selectRaw('COUNT(*)')
            ->whereColumn('ad_deliveries.ad_id', 'ads.id')->where('charged_cents', '>', 0)
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('ad_charge_receipts')
                ->whereColumn('ad_charge_receipts.delivery_id', 'ad_deliveries.delivery_id')
                ->where('ad_charge_receipts.event_type', 'billable_impression'));
        $missingClickReceipts = DB::table('ad_events')->selectRaw('COUNT(*)')
            ->whereColumn('ad_events.ad_id', 'ads.id')->where('event_type', 'cta_click')->where('charged_cents', '>', 0)
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('ad_charge_receipts')
                ->whereColumn('ad_charge_receipts.source_event_id', 'ad_events.id')
                ->where('ad_charge_receipts.event_type', 'cta_click'));
        $allocations = DB::table('ad_funding_allocations')->selectRaw('COALESCE(SUM(spent_cents), 0)')
            ->whereColumn('ad_id', 'ads.id');
        $spentBeforeLedger = DB::table('ad_funding_allocations')->selectRaw('MIN(spent_before_cents)')
            ->whereColumn('ad_id', 'ads.id');
        $invalidAllocations = DB::table('ad_funding_allocations')->selectRaw('COUNT(*)')->whereColumn('ad_id', 'ads.id')
            ->whereRaw('(spent_cents + cash_refunded_cents + reward_refunded_cents > cash_cents + reward_cents
                OR cash_refunded_cents > cash_cents OR reward_refunded_cents > reward_cents)');
        $openReserve = DB::table('ad_funding_allocations')->selectRaw('COALESCE(SUM(cash_cents + reward_cents - spent_cents), 0)')
            ->whereColumn('ad_id', 'ads.id')->where('is_open', true)
            ->whereRaw('cash_cents + reward_cents >= spent_cents');
        Ad::query()->whereIn('billing_policy_version', FixedViewCampaignBudget::VERSIONS)
            ->select(['ads.id', 'ads.spent_budget', 'ads.total_budget', 'ads.funding_metadata', 'ads.billing_policy_version'])
            ->addSelect(['recorded' => $daily])
            ->addSelect([
                'delivery_charges' => $deliveries,
                'unreconciled_deliveries' => $unreconciledDeliveries,
                'click_charges' => $clicks,
                'receipt_charges' => $receipts,
                'retained_view_receipt_charges' => $retainedViewReceipts,
                'click_receipt_charges' => $clickReceipts,
                'missing_view_receipts' => $missingViewReceipts,
                'missing_click_receipts' => $missingClickReceipts,
            ])
            ->addSelect(['ledger_spent' => $allocations, 'invalid_allocations' => $invalidAllocations, 'ledger_reserve' => $openReserve,
                'spent_before_ledger' => $spentBeforeLedger])
            ->eachById(function (Ad $ad) use (&$mismatches, &$unreconciled) {
                $spent = BangladeshAdBudget::cents($ad->spent_budget);
                $funded = BangladeshAdBudget::cents(data_get($ad->funding_metadata, 'total_amount'));
                $recorded = (int) $ad->recorded;
                $deliveryCharges = (int) $ad->delivery_charges;
                $clickCharges = (int) $ad->click_charges;
                $receiptCharges = (int) $ad->receipt_charges;
                $retainedViewReceiptCharges = (int) $ad->retained_view_receipt_charges;
                $clickReceiptCharges = (int) $ad->click_receipt_charges;
                $missingReceipts = (int) $ad->missing_view_receipts + (int) $ad->missing_click_receipts;
                $clickOnly = FixedViewCampaignBudget::billsClicks($ad) && ! FixedViewCampaignBudget::billsViews($ad);
                $unreconciledForCampaign = $clickOnly ? 0 : (int) $ad->unreconciled_deliveries;
                $unreconciled += $unreconciledForCampaign;
                $spentBeforeLedger = $ad->spent_before_ledger;
                $ledgerMatches = ! $ad->invalid_allocations && ($spentBeforeLedger === null
                    || ((int) $ad->ledger_spent + (int) $spentBeforeLedger === $spent
                        && (int) $ad->ledger_reserve === FixedViewCampaignBudget::reserved($ad)));
                $retainedChargesMatch = $deliveryCharges === $retainedViewReceiptCharges
                    && $clickCharges === $clickReceiptCharges
                    && (! $clickOnly || $deliveryCharges === 0);
                if ($ledgerMatches && $spent === $recorded && $spent === $receiptCharges && $missingReceipts === 0
                    && $retainedChargesMatch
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
                    'click_charge_cents' => $clickCharges,
                    'receipt_charge_cents' => $receiptCharges,
                    'retained_view_receipt_charge_cents' => $retainedViewReceiptCharges,
                    'click_receipt_charge_cents' => $clickReceiptCharges,
                    'missing_charge_receipts' => $missingReceipts,
                    'unreconciled_viewable_deliveries' => $unreconciledForCampaign,
                    'funded_cents' => $funded,
                    'ledger_spent_cents' => (int) $ad->ledger_spent,
                    'ledger_reserve_cents' => (int) $ad->ledger_reserve,
                    'invalid_allocations' => (int) $ad->invalid_allocations,
                ]);
            }, 500, 'ads.id', 'id');

        $this->line("Fixed view spend mismatches: {$mismatches}");
        $this->line("Viewable deliveries without charge amounts: {$unreconciled}");

        return $mismatches === 0 ? self::SUCCESS : self::FAILURE;
    }
}
