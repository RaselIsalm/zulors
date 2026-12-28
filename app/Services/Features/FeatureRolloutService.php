<?php

namespace App\Services\Features;

use App\Models\FeatureRollout;
use Illuminate\Support\Facades\Cache;
use Throwable;

class FeatureRolloutService
{
    private const CACHE_TTL_SECONDS = 10;

    public function enabled(string $key, int|string|null $subjectId = null): bool
    {
        $fallback = (bool) config("features.{$key}.enabled", false);

        try {
            $cacheKey = 'feature-rollout:'.$key;
            $missing = new \stdClass();
            $cached = Cache::get($cacheKey, $missing);

            if ($cached === $missing) {
                $rollout = FeatureRollout::query()->where('feature_key', $key)->first();
                $cached = $rollout?->toArray() ?? ['_missing' => true];
                Cache::put($cacheKey, $cached, now()->addSeconds(self::CACHE_TTL_SECONDS));
            }
        } catch (Throwable) {
            return $fallback;
        }

        if (data_get($cached, '_missing')) {
            return $fallback;
        }

        if (data_get($cached, 'kill_switched_at') || ! (bool) data_get($cached, 'enabled')) {
            return false;
        }

        $subjectId = $subjectId ?: auth()->id();
        if (in_array((string) $subjectId, array_map('strval', config("features.{$key}.qa_user_ids", [])), true)) {
            return true;
        }

        $percentage = max(0, min(100, (int) data_get($cached, 'rollout_percentage', 0)));

        if ($percentage >= 100) {
            return true;
        }

        if ($percentage === 0) {
            return false;
        }

        $subjectId = $subjectId ?: auth()->id();
        $cohortKey = in_array($key, ['reels_compact_feed', 'reels_home_handoff', 'reels_smooth_playback'], true)
            ? 'reels_compact_feed' : $key;
        $bucket = hexdec(substr(hash('sha256', $cohortKey.'|'.($subjectId ?: 'guest')), 0, 8)) % 100;

        return $bucket < $percentage;
    }

    public function update(string $key, bool $enabled, int $percentage = 100, ?int $updatedBy = null, ?string $modelVersion = null): FeatureRollout
    {
        $rollout = FeatureRollout::query()->updateOrCreate(
            ['feature_key' => $key],
            [
                'enabled' => $enabled,
                'rollout_percentage' => max(0, min(100, $percentage)),
                'model_version' => $modelVersion,
                'kill_switched_at' => $enabled ? null : now(),
                'updated_by' => $updatedBy,
            ]
        );

        Cache::forget('feature-rollout:'.$key);

        return $rollout;
    }

    public function kill(string $key, ?int $updatedBy = null): FeatureRollout
    {
        return $this->update($key, false, 0, $updatedBy);
    }
}
