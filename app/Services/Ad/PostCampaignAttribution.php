<?php

namespace App\Services\Ad;

use App\Models\Ad;
use App\Models\AdDelivery;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PostCampaignAttribution
{
    public function enqueue(Request $request, int $postId, string $eventType, string $eventId): void
    {
        if (! $request->filled('campaign_id') && ! $request->filled('ad_id')) return;
        $adId = (int) $request->input('campaign_id', $request->input('ad_id'));
        $delivery = AdDelivery::where('delivery_id', (string) $request->input('delivery_id'))->where('ad_id', $adId)->first();
        $ad = Ad::find($adId);
        if (! $ad || ! $delivery || $delivery->user_id !== $request->user()?->id
            || (int) ($ad->source_post_id ?: $ad->engagement_post_id) !== $postId
            || $delivery->served_at->lt(now()->subDays(7))) {
            logger()->notice('campaign.attribution.rejected', ['post_id' => $postId, 'ad_id' => $adId]);
            return;
        }
        $id = DB::table('post_campaign_outbox')->insertGetId([
            'event_id' => $eventId, 'actor_id' => $request->user()->id, 'post_id' => $postId,
            'ad_id' => $adId, 'delivery_id' => $delivery->delivery_id, 'placement' => $delivery->placement,
            ...(config('campaign_delivery.enabled') ? ['entity_id'=>$request->attributes->get('campaign_entity_id')] : []),
            'event_type' => $eventType, 'next_attempt_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::afterCommit(function () use ($id) {
            try { \App\Jobs\Ad\ProcessPostCampaignAttribution::dispatch($id); } catch (\Throwable $error) { report($error); }
        });
    }

    public function process(int $id): void
    {
        DB::transaction(function () use ($id) {
            $row = DB::table('post_campaign_outbox')->where('id', $id)->lockForUpdate()->first();
            if (! $row || $row->processed_at) return;
            // Attribution was authorized alongside the committed post mutation. It cannot charge funds.
            if (Ad::whereKey($row->ad_id)->exists()) {
                DB::table('ad_events')->insertOrIgnore([
                    'ad_id' => $row->ad_id, 'campaign_id' => $row->ad_id, 'user_id' => DB::table('users')->where('id', $row->actor_id)->exists() ? $row->actor_id : null,
                    'event_id' => $row->event_id, 'delivery_id' => $row->delivery_id,
                    ...(config('campaign_delivery.enabled') ? ['entity_id'=>$row->entity_id ?? null] : []),
                    'event_type' => $row->event_type, 'placement' => $row->placement,
                    'created_at' => $row->created_at, 'updated_at' => now(),
                ]);
            }
            DB::table('post_campaign_outbox')->where('id', $id)->update(['processed_at' => now(), 'last_error' => null, 'updated_at' => now()]);
        }, 3);
    }
}
