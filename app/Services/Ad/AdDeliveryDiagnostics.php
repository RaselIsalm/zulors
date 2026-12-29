<?php

namespace App\Services\Ad;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

final class AdDeliveryDiagnostics
{
    public static function enabled(): bool
    {
        return config('ads.campaign_delivery_diagnostics')
            && (app()->environment('staging', 'testing') || app(\App\Services\Timeline\FeedPolicy::class)->enabled(auth()->user()));
    }

    public static function dimensions(Request $request): array
    {
        $agent = (string) $request->userAgent();
        $client = match (true) {
            (bool) preg_match('/Android.*(?:; wv\)|Version\/4\.0)/i', $agent) => 'android_webview',
            (bool) preg_match('/Mobile|Android|iPhone|iPad/i', $agent) => 'mobile_web',
            default => 'desktop_web',
        };
        $viewer = $request->user();
        return [
            'relevance_arm' => $request->attributes->get('ad_relevance_arm', 'off'),
            'delivery_client' => $client,
            'account_cohort' => $viewer ? ($viewer->created_at?->gte(now()->subDays(7)) ? 'new' : 'established') : 'guest',
        ];
    }

    public static function record(Request $request, string $placement, string $stage, ?int $adId = null, array $data = []): void
    {
        if (! self::enabled() && !config('campaign_delivery.enabled')) return;
        try {
            if(config('campaign_delivery.enabled') && !$request->attributes->get('campaign_shadow_comparison') && $request->attributes->get('campaign_slot_id')) {
                $id=$request->attributes->get('campaign_slot_id');
                if($stage==='candidates') \Illuminate\Support\Facades\DB::table('ad_selection_receipts')->insertOrIgnore([
                    'id'=>$id,'viewer_key'=>$request->user()?'user:'.$request->user()->id:'guest',
                    'traffic_class'=>!$request->user()?'unknown':($request->user()->is_feed_test_account?'qa':'real'),
                    'arm'=>$request->attributes->get('ad_relevance_arm','off'),'goals'=>json_encode($data['goals']??[]),
                    'eligible'=>$data['eligible']??0,'created_at'=>now(),
                ]);
                if(in_array($stage,['selected','empty','deadline'],true)) \Illuminate\Support\Facades\DB::table('ad_selection_receipts')->where('id',$id)->update(['result'=>$stage,'latency_ms'=>$data['selection_ms']??null]);
            }

            Log::channel('ad_delivery')->info('ads.delivery.'.$stage, array_replace([
                'placement' => $placement, 'ad_id' => $adId,
                'request_id' => $request->attributes->get('campaign_slot_id'),
                ...self::dimensions($request),
            ], $data));
        } catch (\Throwable $error) {
            // A metrics sink failure must never change a delivery or a committed charge.
            rescue(fn () => report($error), report: false);
        }
    }
}
