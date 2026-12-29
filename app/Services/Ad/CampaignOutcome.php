<?php

namespace App\Services\Ad;

use App\Models\Ad;

final class CampaignOutcome
{
    public static function metric(Ad $ad): ?string
    {
        return match ($ad->objective) {
            'awareness' => 'reach',
            'engagement' => 'engaged_viewers',
            'traffic' => $ad->promoted_product_id ? 'landing_visits' : 'clicks',
            'message' => 'first_messages',
            'lead' => 'leads',
            default => null,
        };
    }

    public static function count(Ad $ad, array $metrics): ?int
    {
        $metric = self::metric($ad);

        return $metric === null ? null : (int) ($metrics[$metric] ?? 0);
    }
}
