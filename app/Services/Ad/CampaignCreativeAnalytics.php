<?php

namespace App\Services\Ad;

use App\Models\Ad;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class CampaignCreativeAnalytics
{
    public function forCampaign(Ad $ad, ?array $window): Collection
    {
        $engagement = DB::table('ad_events')->where('ad_id', $ad->id)->whereNotNull('delivery_id')
            ->whereIn('event_type', ['completed_view', 'hide', 'report', 'landing_visit'])
            ->selectRaw("delivery_id,
                MAX(CASE WHEN event_type = 'completed_view' THEN 1 ELSE 0 END) as completed,
                MAX(CASE WHEN event_type IN ('hide', 'report') THEN 1 ELSE 0 END) as rejected,
                MAX(CASE WHEN event_type = 'landing_visit' THEN 1 ELSE 0 END) as landing")
            ->groupBy('delivery_id');
        $messages = DB::table('ad_messenger_attributions')->where('ad_id', $ad->id)->whereNotNull('delivery_id')
            ->whereNotNull('first_message_id')->selectRaw('delivery_id, COUNT(*) as total')->groupBy('delivery_id');
        $rows = DB::table('ad_deliveries as delivery')->where('delivery.ad_id', $ad->id)->whereNotNull('delivery.creative_asset_id')
            ->when($window, fn ($query) => $query->where('delivery.served_at', '>=', $window[0])->where('delivery.served_at', '<', $window[1]))
            ->leftJoinSub($engagement, 'events', 'events.delivery_id', '=', 'delivery.delivery_id')
            ->leftJoinSub($messages, 'messages', 'messages.delivery_id', '=', 'delivery.delivery_id')
            ->groupBy('delivery.placement', 'delivery.creative_asset_id', 'delivery.campaign_variant_id', 'delivery.experiment_arm')
            ->selectRaw("delivery.placement, delivery.creative_asset_id, delivery.campaign_variant_id, delivery.experiment_arm,
                COUNT(*) as served, COUNT(delivery.viewable_at) as viewable,
                SUM(CASE WHEN delivery.charged_cents > 0 THEN 1 ELSE 0 END) as billable,
                SUM(delivery.charged_cents) as charged_cents, SUM(delivery.watch_time_seconds) as watch_seconds,
                SUM(events.completed) as completions, COUNT(delivery.cta_clicked_at) as clicks,
                SUM(events.rejected) as hide_report, SUM(events.landing) as landing_visits, SUM(messages.total) as first_messages")
            ->orderByDesc('viewable')->orderBy('delivery.creative_asset_id')->limit(100)->get();

        return $rows->map(function ($row) use ($ad) {
            $row->ctr = $row->viewable ? 100 * $row->clicks / $row->viewable : 0;
            $row->outcomes = match ($ad->objective) {
                'message' => (int) $row->first_messages,
                'traffic' => (int) ($ad->promoted_product_id ? $row->landing_visits : $row->clicks),
                'awareness' => (int) $row->viewable,
                // A browser click or self-reported conversion cannot verify a booking or redemption.
                default => null,
            };

            return $row;
        });
    }
}
