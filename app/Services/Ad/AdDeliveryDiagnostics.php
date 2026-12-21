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
        if (! self::enabled()) return;
        try {
            Log::channel('ad_delivery')->info('ads.delivery.'.$stage, array_replace([
                'placement' => $placement, 'ad_id' => $adId,
                ...self::dimensions($request),
            ], $data));
        } catch (\Throwable $error) {
            // A metrics sink failure must never change a delivery or a committed charge.
            rescue(fn () => report($error), report: false);
        }
    }
}
