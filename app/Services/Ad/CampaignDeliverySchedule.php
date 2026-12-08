<?php

namespace App\Services\Ad;

use App\Models\Ad;
use Carbon\CarbonInterface;

final class CampaignDeliverySchedule
{
    public const DAYS = [1 => 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

    public static function rules(string $field, bool $complete): array
    {
        return [
            $field => ['nullable', 'array:days,from,until'],
            $field.'.days' => ['nullable', 'array', 'list', 'max:7'],
            $field.'.days.*' => ['integer', 'between:1,7', 'distinct'],
            $field.'.from' => ['nullable', ...($complete ? ['required_with:'.$field.'.until'] : []), 'date_format:H:i'],
            $field.'.until' => ['nullable', ...($complete ? ['required_with:'.$field.'.from', 'after:'.$field.'.from'] : []), 'date_format:H:i'],
        ];
    }

    public static function zone(Ad $ad): string
    {
        if (FixedViewCampaignBudget::applies($ad)) return $ad->delivery_schedule['zone'] ?? 'UTC';

        return $ad->billing_policy_version === BangladeshAdBudget::VERSION
            ? BangladeshAdBudget::ZONE : config('app.timezone', 'UTC');
    }

    public static function allows(Ad $ad, ?CarbonInterface $at = null): bool
    {
        $schedule = $ad->delivery_schedule;
        if (! $schedule) return true;
        $at = ($at ?? now())->copy()->setTimezone($schedule['zone'] ?? self::zone($ad));
        $time = $at->format('H:i');
        $days = array_map('intval', $schedule['days'] ?? []);

        return (! $days || in_array($at->dayOfWeekIso, $days, true))
            && (empty($schedule['from']) || ($time >= $schedule['from'] && $time < $schedule['until']));
    }
}
