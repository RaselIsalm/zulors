<?php

namespace App\Services\Timeline;

use App\Database\Configs\Table;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class ReelQualityService
{
    private const CACHE_TTL_SECONDS = 3600;

    public function scoresForPosts(array $postIds): array
    {
        $postIds = collect($postIds)
            ->map(fn($postId) => (int) $postId)
            ->filter()
            ->unique()
            ->values();

        if($postIds->isEmpty()) {
            return [];
        }

        $keys = $postIds->mapWithKeys(fn ($postId) => [$postId => $this->cacheKey($postId)])->all();
        $cached = Cache::many(array_values($keys));
        $cachedScores = [];
        $missingPostIds = [];
        foreach ($keys as $postId => $key) {
            if (is_numeric($cached[$key] ?? null)) {
                $cachedScores[$postId] = (float) $cached[$key];
            } else {
                $missingPostIds[] = $postId;
            }
        }

        if(empty($missingPostIds)) {
            return $cachedScores;
        }

        $computedScores = $this->computeScores($missingPostIds);

        Cache::putMany(collect($computedScores)->mapWithKeys(
            fn ($score, $postId) => [$this->cacheKey($postId) => $score]
        )->all(), now()->addSeconds(self::CACHE_TTL_SECONDS));

        return $cachedScores + $computedScores;
    }

    public function warmRecent(int $limit = 500): int
    {
        $postIds = DB::table(Table::POSTS)
            ->where('type', \App\Enums\Post\PostType::VIDEO->value)
            ->where('created_at', '>=', now()->subDays(14))
            ->orderByDesc('created_at')
            ->limit(max(10, $limit))
            ->pluck('id')
            ->map(fn($postId) => (int) $postId)
            ->filter()
            ->values()
            ->all();

        return count($this->computeScores($postIds, true));
    }

    private function computeScores(array $postIds, bool $persist = false): array
    {
        $videoMetrics = DB::table(Table::POST_VIDEO_METRICS)
            ->select('post_id', 'intelligence_score', 'avg_completion_rate', 'completion_rate', 'skip_rate', 'rewatch_rate')
            ->whereIn('post_id', $postIds)
            ->get()
            ->keyBy('post_id');

        // Aggregate in the database so hot ranking paths never materialize
        // seven days of video events in PHP memory.
        $sqlite = DB::getDriverName() === 'sqlite';
        $firstFrame = $sqlite
            ? "CAST(json_extract(metadata, '$.first_frame_ms') AS REAL)"
            : "CAST(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.first_frame_ms')), 'null') AS DECIMAL(12,3))";
        $stallCount = $sqlite
            ? "CAST(json_extract(metadata, '$.stall_count') AS REAL)"
            : "CAST(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.stall_count')), 'null') AS DECIMAL(12,3))";
        $eventStats = DB::table(Table::FEED_EVENTS)
            ->select('post_id')
            ->selectRaw("AVG({$firstFrame}) as avg_first_frame_ms, AVG({$stallCount}) as avg_stall_count")
            ->whereIn('post_id', $postIds)
            ->whereIn('event_type', [
                VideoIntelligenceService::EVENT_PLAY,
                VideoIntelligenceService::EVENT_WATCH,
                VideoIntelligenceService::EVENT_SKIP,
                VideoIntelligenceService::EVENT_COMPLETE,
                VideoIntelligenceService::EVENT_LOOP,
            ])
            ->where('created_at', '>=', now()->subDays(7))
            ->groupBy('post_id')
            ->get()
            ->keyBy('post_id');

        $scores = [];

        foreach($postIds as $postId) {
            $metric = $videoMetrics->get($postId);
            $stats = $eventStats->get($postId);
            $firstFrameMs = (float) ($stats->avg_first_frame_ms ?? 0.0);
            $stallCount = (float) ($stats->avg_stall_count ?? 0.0);

            $score = (
                (float) ($metric->intelligence_score ?? 0.0)
                + ((float) ($metric->avg_completion_rate ?? 0.0) * 24.0)
                + ((float) ($metric->completion_rate ?? 0.0) * 18.0)
                + ((float) ($metric->rewatch_rate ?? 0.0) * 14.0)
                - ((float) ($metric->skip_rate ?? 0.0) * 35.0)
                - min(12.0, $stallCount * 4.0)
                - min(10.0, max(0.0, ($firstFrameMs - 450.0) / 120.0))
            );

            $scores[$postId] = round(max(-80.0, min(95.0, $score)), 4);

            if($persist) {
                Cache::put($this->cacheKey($postId), $scores[$postId], now()->addSeconds(self::CACHE_TTL_SECONDS));
            }
        }

        return $scores;
    }

    private function cacheKey(int $postId): string
    {
        return "timeline.reel_quality.v2.{$postId}";
    }
}
