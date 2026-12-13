<?php

namespace App\Services\Ad;

use App\Enums\Ad\AdEventType;
use App\Models\Ad;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class CampaignCreativeAnalytics
{
    public function forCampaign(Ad $ad, ?array $window): Collection
    {
        $engagement = DB::table('ad_events')->where('ad_id', $ad->id)->whereNotNull('delivery_id')
            ->whereIn('event_type', AdEventType::values(
                AdEventType::COMPLETED_VIEW, AdEventType::HIDE, AdEventType::REPORT, AdEventType::LANDING_VISIT, AdEventType::CTA_CLICK,
            ))
            ->selectRaw('delivery_id,
                MAX(CASE WHEN event_type = ? THEN 1 ELSE 0 END) as completed,
                MAX(CASE WHEN event_type IN (?, ?) THEN 1 ELSE 0 END) as rejected,
                MAX(CASE WHEN event_type = ? THEN 1 ELSE 0 END) as landing,
                SUM(CASE WHEN event_type = ? THEN charged_cents ELSE 0 END) as click_spend', AdEventType::values(
                    AdEventType::COMPLETED_VIEW, AdEventType::HIDE, AdEventType::REPORT, AdEventType::LANDING_VISIT,
                    AdEventType::CTA_CLICK,
                ))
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
                COUNT(DISTINCT CASE WHEN delivery.viewable_at IS NOT NULL THEN delivery.viewer_key END) as reach,
                SUM(CASE WHEN delivery.charged_cents > 0 THEN 1 ELSE 0 END) as billable,
                SUM(CASE WHEN events.click_spend > 0 THEN 1 ELSE 0 END) as billable_clicks,
                SUM(COALESCE(delivery.charged_cents, 0) + COALESCE(events.click_spend, 0)) as charged_cents, SUM(delivery.watch_time_seconds) as watch_seconds,
                SUM(events.completed) as completions, COUNT(delivery.cta_clicked_at) as clicks,
                SUM(events.rejected) as hide_report, SUM(events.landing) as landing_visits, SUM(messages.total) as first_messages")
            ->orderByDesc('viewable')->orderBy('delivery.creative_asset_id')->limit(100)->get();

        return $rows->map(function ($row) use ($ad) {
            $row->ctr = $row->viewable ? 100 * $row->clicks / $row->viewable : 0;
            $row->outcomes = CampaignOutcome::count($ad, (array) $row);

            return $row;
        });
    }
}
