<?php

namespace App\Services\Ad;

use App\Enums\Ad\AdEventType;
use App\Models\Ad;
use App\Models\AdDelivery;
use App\Models\CampaignAdSet;
use App\Models\CampaignCreativeVariant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CampaignExperiments
{
    public function defaultSet(Ad $ad): CampaignAdSet
    {
        return $ad->adSets()->firstOrCreate(['is_default' => true], [
            'name' => 'Default ad set', 'placements' => $ad->placement_flags ?: ['sidebar'],
        ]);
    }

    public function assignment(Ad $ad, string $placement, string $viewerKey, Request $request): array
    {
        if (! config('ads.campaign_advanced')) return [];

        $now = now();
        $context = (array) $request->input('context_topics', []);
        $sets = $ad->adSets()->where('enabled', true)
            ->where(fn ($query) => $query->where('is_default', true)->orWhereJsonContains('placements', $placement))
            ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', $now))
            ->orderBy('id')->with(['variants' => fn ($query) => $query
                ->where('state', 'approved')->whereNotNull('experiment_started_at')->whereNull('experiment_ended_at')])->get()
            ->filter(fn ($set) => ! $set->category || in_array($set->category, $context, true));
        if ($sets->isEmpty()) {
            $default = DB::transaction(fn () => $this->defaultSet(Ad::query()->lockForUpdate()->findOrFail($ad->id)), 3);

            return $default->enabled ? ['campaign_ad_set_id' => $default->id] : [];
        }

        $group = $this->bucket($viewerKey, 'set-'.$ad->id, $sets->sum('weight'));
        $selected = $sets->first();
        foreach ($sets as $set) {
            if ($group < $set->weight) {
                $selected = $set;
                break;
            }
            $group -= $set->weight;
        }

        $variant = $selected->variants->first();
        if ($variant?->creative_asset_id && (! $ad->rotatesPlacementCreative($placement)
            || ! $ad->placementMedia($placement)->skip(1)->contains('id', $variant->creative_asset_id))) $variant = null;
        return [
            'campaign_ad_set_id' => $selected->id,
            'campaign_variant_id' => $variant?->id,
            'experiment_arm' => $variant ? ($this->bucket($viewerKey, 'variant-'.$variant->id, 2) === 0 ? 'A' : 'B') : null,
        ];
    }

    public function comparisons(Ad $ad): array
    {
        $metric = CampaignOutcome::metric($ad);
        $outcome = match ($metric) {
            'reach' => 'viewable_at IS NOT NULL',
            'clicks' => 'cta_clicked_at IS NOT NULL',
            'landing_visits' => "EXISTS (SELECT 1 FROM ad_events WHERE ad_events.delivery_id = ad_deliveries.delivery_id AND event_type = '".AdEventType::LANDING_VISIT->value."')",
            'first_messages' => 'EXISTS (SELECT 1 FROM ad_messenger_attributions WHERE ad_messenger_attributions.delivery_id = ad_deliveries.delivery_id AND first_message_id IS NOT NULL)',
            default => null,
        };

        $receipts = DB::table('ad_charge_receipts')->selectRaw('delivery_id, SUM(amount_cents) as spent_cents')
            ->groupBy('delivery_id');

        return AdDelivery::query()->where('ad_id', $ad->id)->whereNotNull('campaign_variant_id')
            ->leftJoinSub($receipts, 'charge_receipts', 'charge_receipts.delivery_id', '=', 'ad_deliveries.delivery_id')
            ->selectRaw('ad_deliveries.campaign_variant_id, ad_deliveries.experiment_arm,
                COUNT(DISTINCT viewer_key) as served_viewers,
                COUNT(DISTINCT CASE WHEN viewable_at IS NOT NULL THEN viewer_key END) as views,
                COUNT(DISTINCT CASE WHEN viewable_at IS NOT NULL AND cta_clicked_at IS NOT NULL THEN viewer_key END) as clicks,
                SUM(COALESCE(charge_receipts.spent_cents, ad_deliveries.charged_cents, 0)) as spent_cents')
            ->selectRaw($outcome ? "COUNT(DISTINCT CASE WHEN ($outcome) THEN viewer_key END) as outcomes" : 'NULL as outcomes')
            ->groupBy('ad_deliveries.campaign_variant_id', 'ad_deliveries.experiment_arm')->get()
            ->groupBy('campaign_variant_id')->map(fn ($rows) => $rows->keyBy('experiment_arm'))->all();
    }

    public function result(array $comparison): ?string
    {
        $a = $comparison['A'] ?? null;
        $b = $comparison['B'] ?? null;
        if (! $a || ! $b || $a->outcomes === null || $b->outcomes === null
            || min($a->served_viewers, $b->served_viewers) < 100 || $a->outcomes + $b->outcomes < 20) return null;
        $pooled = ($a->outcomes + $b->outcomes) / ($a->served_viewers + $b->served_viewers);
        $difference = $b->outcomes / $b->served_viewers - $a->outcomes / $a->served_viewers;
        $error = sqrt($pooled * (1 - $pooled) * (1 / $a->served_viewers + 1 / $b->served_viewers));
        if (! $error || abs($difference) / $error < 1.96) return null;

        return $difference > 0 ? 'B' : 'A';
    }

    public function toggle(Ad $ad, int $variantId, bool $start): void
    {
        DB::transaction(function () use ($ad, $variantId, $start) {
            $ad = Ad::query()->where('user_id', $ad->user_id)->lockForUpdate()->findOrFail($ad->id);
            $variant = CampaignCreativeVariant::query()
                ->whereIn('campaign_ad_set_id', $ad->adSets()->select('id'))->lockForUpdate()->findOrFail($variantId);
            abort_unless($variant->state === 'approved', 409);
            if (! $start) {
                abort_unless($variant->experiment_started_at, 409);
                if (! $variant->experiment_ended_at) $variant->update(['experiment_ended_at' => now()]);
                return;
            }
            if ($variant->experiment_started_at && ! $variant->experiment_ended_at) return;
            abort_if($variant->experiment_started_at || $ad->archived_at || $ad->end_at?->lte(now())
                || $ad->isPostSourced() || $ad->promoted_product_id || CampaignCreativeVariant::query()
                ->where('campaign_ad_set_id', $variant->campaign_ad_set_id)->whereNotNull('experiment_started_at')
                ->whereNull('experiment_ended_at')->exists(), 409);
            $variant->update(['experiment_started_at' => now()]);
        }, 3);
    }

    private function bucket(string $viewerKey, string $salt, int $buckets): int
    {
        return hexdec(substr(hash('sha256', $viewerKey.'|'.$salt), 0, 7)) % max(1, $buckets);
    }
}
