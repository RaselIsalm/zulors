<?php

namespace App\Services\Timeline;

use App\Models\FeedEvent;
use App\Models\Media;
use App\Models\Post;
use App\Models\PostVideoMetric;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;

class VideoIntelligenceService
{
    public const EVENT_PLAY = 'video_play';
    public const EVENT_WATCH = 'video_watch';
    public const EVENT_SKIP = 'video_skip';
    public const EVENT_COMPLETE = 'video_complete';
    public const EVENT_LOOP = 'video_loop';

    public function __construct(private UserInterestService $userInterestService)
    {
    }

    public function record(User|int|null $user, Post $post, ?Media $media, array $payload, ?CarbonInterface $occurredAt = null): PostVideoMetric
    {
        return DB::transaction(fn () => $this->recordEvent($user, $post, $media, $payload, $occurredAt), 3);
    }

    private function recordEvent(User|int|null $user, Post $post, ?Media $media, array $payload, ?CarbonInterface $occurredAt): PostVideoMetric
    {
        $durationSeconds = $this->positiveFloat(data_get($payload, 'duration_seconds', 0));
        $watchTimeSeconds = $this->positiveFloat(data_get($payload, 'watch_time_seconds', 0));
        // Keep the raw ratio for loop classification, but persist a true
        // completion percentage. A looped 10s Reel watched for 22s is still
        // 100% complete, never 220% complete.
        $rawCompletionRate = $this->rawCompletionRate($watchTimeSeconds, $durationSeconds, $payload);
        $completionRate = min(1.0, $rawCompletionRate);
        $loopCount = max(0, (int) data_get($payload, 'loop_count', 0));
        $clockVersion = (int) data_get($payload, 'playback_clock_version', 0);
        $requestedType = (string) data_get($payload, 'event_type', self::EVENT_WATCH);
        $eventType = $clockVersion === 2 && $requestedType === self::EVENT_WATCH
            ? self::EVENT_WATCH
            : $this->normalizeEventType($requestedType, $rawCompletionRate, $watchTimeSeconds, $loopCount);
        $userId = $user instanceof User ? $user->id : $user;
        $metric = PostVideoMetric::query()->firstOrCreate(['post_id' => $post->id], ['media_id' => $media?->id]);
        $metric = PostVideoMetric::query()->whereKey($metric->id)->lockForUpdate()->firstOrFail();
        $playbackSession = data_get($payload, 'playback_session_id');
        $previous = $clockVersion === 2 && filled($playbackSession)
            ? FeedEvent::query()->where('user_id', $userId)->where('post_id', $post->id)
                ->where('metadata->playback_session_id', $playbackSession)
                ->where('metadata->playback_clock_version', 2)
                ->where('created_at', '>=', now()->subDay())
                ->get(['event_type', 'completion_rate'])
            : null;

        $feedEvent = FeedEvent::query()->create([
            'user_id' => $userId,
            'post_id' => $post->id,
            'media_id' => $media?->id,
            'event_type' => $eventType,
            'watch_time_seconds' => $watchTimeSeconds,
            'duration_seconds' => $durationSeconds,
            'completion_rate' => round($completionRate, 4),
            'session_id' => data_get($payload, 'session_id'),
            'metadata' => [
                'current_time_seconds' => $this->positiveFloat(data_get($payload, 'current_time_seconds', 0)),
                'loop_count' => $loopCount,
                'raw_completion_rate' => round($rawCompletionRate, 4),
                'source' => data_get($payload, 'source', 'video_player'),
                'feed_type' => data_get($payload, 'feed_type'),
                'position' => data_get($payload, 'position'),
                'playback_session_id' => data_get($payload, 'playback_session_id'),
                'exposure_id' => data_get($payload, 'exposure_id'),
                'occurred_at' => data_get($payload, 'occurred_at'),
                'playback_clock_version' => $clockVersion,
                'is_muted' => data_get($payload, 'is_muted'),
                'first_frame_ms' => $this->positiveFloat(data_get($payload, 'first_frame_ms', 0)),
                'stall_count' => (int) data_get($payload, 'stall_count', 0),
                'swipe_away_ms' => (int) data_get($payload, 'swipe_away_ms', 0),
                '3s_view' => data_get($payload, '3s_view'),
                '50p_complete' => data_get($payload, '50p_complete'),
                '95p_complete' => data_get($payload, '95p_complete'),
                'follow_after_view' => data_get($payload, 'follow_after_view'),
                'share_after_view' => data_get($payload, 'share_after_view'),
                'mute_state' => data_get($payload, 'mute_state'),
                'visible_window_index' => data_get($payload, 'visible_window_index'),
            ],
        ]);

        app(FeedSeenService::class)->record($feedEvent, $payload);

        if ($previous !== null) {
            $lastCompletion = (float) $previous->max('completion_rate');
            $this->updatePlaybackMetric($metric, $eventType, $watchTimeSeconds, $completionRate, $loopCount, $previous);
            $updateInterest = $previous->isEmpty() || $eventType === self::EVENT_LOOP
                || ($eventType === self::EVENT_SKIP && !$previous->contains('event_type', self::EVENT_SKIP))
                || ($lastCompletion < 0.5 && $completionRate >= 0.5)
                || ($lastCompletion < 0.9 && $completionRate >= 0.9);
        } else {
            $this->updateMetric($metric, $eventType, $watchTimeSeconds, $completionRate, $loopCount);
            $updateInterest = true;
        }
        if ($updateInterest) {
            $this->updateInterest($user, $post, $eventType, $completionRate, $payload,
                $eventType === self::EVENT_SKIP || $watchTimeSeconds < 2 ? 0 : ($completionRate >= 0.5 ? 2 : 1), $occurredAt);
        }
        Log::channel('timeline')->info('feed.video.recorded', [
            'user_id' => $userId,
            'post_id' => $post->id,
            'media_id' => $media?->id,
            'event_type' => $eventType,
            'watch_time_seconds' => $watchTimeSeconds,
            'duration_seconds' => $durationSeconds,
            'completion_rate' => round($completionRate, 4),
            'loop_count' => $loopCount,
            'session_id' => data_get($payload, 'session_id'),
            'feed_type' => data_get($payload, 'feed_type'),
            'source' => data_get($payload, 'source', 'video_player'),
            'position' => data_get($payload, 'position'),
            'metric_score' => $metric->intelligence_score,
        ]);

        return $metric->refresh();
    }

    private function updatePlaybackMetric(PostVideoMetric $metric, string $eventType, float $watchTimeSeconds,
        float $completionRate, int $loopCount, \Illuminate\Support\Collection $previous): void
    {
        $prior = (float) $previous->max('completion_rate');
        $oldPlays = (int) $metric->plays_count;
        $metric->plays_count += (int) $previous->isEmpty();
        $metric->completions_count += (int) ($prior < 0.9 && $completionRate >= 0.9);
        $metric->skips_count += (int) ($eventType === self::EVENT_SKIP && !$previous->contains('event_type', self::EVENT_SKIP));
        $metric->loops_count += max($loopCount, (int) ($eventType === self::EVENT_LOOP));
        $metric->rewatches_count += (int) ($loopCount > 0 || $eventType === self::EVENT_LOOP);
        $metric->watch_time_seconds = round($metric->watch_time_seconds + $watchTimeSeconds, 3);
        $plays = max(1, $metric->plays_count);
        $metric->avg_completion_rate = round(($metric->avg_completion_rate * $oldPlays + max(0, min(1, $completionRate) - min(1, $prior))) / $plays, 4);
        $metric->completion_rate = round(min(1, $metric->completions_count / $plays), 4);
        $metric->skip_rate = round(min(1, $metric->skips_count / $plays), 4);
        $metric->rewatch_rate = round(min(1, $metric->rewatches_count / $plays), 4);
        $metric->intelligence_score = round($this->intelligenceScore($metric), 4);
        $metric->last_event_at = now();
        $metric->save();
    }

    private function updateMetric(PostVideoMetric $metric, string $eventType, float $watchTimeSeconds, float $completionRate, int $loopCount): void
    {
        $playsIncrement = $eventType === self::EVENT_PLAY ? 1 : 0;
        $completionsIncrement = $eventType === self::EVENT_COMPLETE || $completionRate >= 0.9 ? 1 : 0;
        $loopsIncrement = max(0, $loopCount, $eventType === self::EVENT_LOOP ? 1 : 0);
        $skipsIncrement = $eventType === self::EVENT_SKIP ? 1 : 0;
        $rewatchesIncrement = $loopCount > 0 || $eventType === self::EVENT_LOOP ? 1 : 0;

        $totalMeasuredEvents = max(1, $metric->plays_count + $metric->completions_count + $metric->skips_count);
        $nextMeasuredEvents = $totalMeasuredEvents + 1;
        $avgCompletionRate = (($metric->avg_completion_rate * $totalMeasuredEvents) + $completionRate) / $nextMeasuredEvents;

        $metric->plays_count = $metric->plays_count + $playsIncrement + ($eventType !== self::EVENT_PLAY ? 1 : 0);
        $metric->completions_count = $metric->completions_count + $completionsIncrement;
        $metric->skips_count = $metric->skips_count + $skipsIncrement;
        $metric->loops_count = $metric->loops_count + $loopsIncrement;
        $metric->rewatches_count = $metric->rewatches_count + $rewatchesIncrement;
        $metric->watch_time_seconds = round($metric->watch_time_seconds + $watchTimeSeconds, 3);
        $metric->avg_completion_rate = round($avgCompletionRate, 4);
        $metric->completion_rate = round($metric->plays_count > 0 ? $metric->completions_count / $metric->plays_count : 0, 4);
        $metric->skip_rate = round($metric->plays_count > 0 ? $metric->skips_count / $metric->plays_count : 0, 4);
        $metric->rewatch_rate = round($metric->plays_count > 0 ? $metric->rewatches_count / $metric->plays_count : 0, 4);
        $metric->intelligence_score = round($this->intelligenceScore($metric), 4);
        $metric->last_event_at = now();
        $metric->save();
    }

    private function updateInterest(User|int|null $user, Post $post, string $eventType, float $completionRate, array $payload,
        int $adViewWeight, ?CarbonInterface $occurredAt): void
    {
        if(empty($user)) {
            return;
        }

        $delta = match(true) {
            $eventType === self::EVENT_SKIP => -8.0,
            $eventType === self::EVENT_LOOP || (int) data_get($payload, 'loop_count', 0) > 0 => 12.0,
            $eventType === self::EVENT_COMPLETE || $completionRate >= 0.9 => 8.0,
            $completionRate >= 0.5 => 4.0,
            default => 1.0,
        };

        if(filter_var(data_get($payload, 'follow_after_view', false), FILTER_VALIDATE_BOOLEAN)) {
            $delta += 6.0;
        }

        if(filter_var(data_get($payload, 'share_after_view', false), FILTER_VALIDATE_BOOLEAN)) {
            $delta += 4.0;
        }

        $this->userInterestService->recordPostInteraction($user, $post, UserInterestService::EVENT_VIEW, $delta, $adViewWeight, $occurredAt);
    }

    private function normalizeEventType(string $eventType, float $completionRate, float $watchTimeSeconds, int $loopCount = 0): string
    {
        if(in_array($eventType, [self::EVENT_PLAY, self::EVENT_SKIP, self::EVENT_COMPLETE, self::EVENT_LOOP], true)) {
            return $eventType;
        }

        if($loopCount > 0 || $completionRate > 1.05) {
            return self::EVENT_LOOP;
        }

        if($completionRate >= 0.9) {
            return self::EVENT_COMPLETE;
        }

        if($watchTimeSeconds > 0 && $completionRate < 0.35) {
            return self::EVENT_SKIP;
        }

        return self::EVENT_WATCH;
    }

    private function rawCompletionRate(float $watchTimeSeconds, float $durationSeconds, array $payload): float
    {
        $explicitRate = data_get($payload, 'completion_rate');

        if(is_numeric($explicitRate)) {
            return max(0.0, min(5.0, (float) $explicitRate));
        }

        if($durationSeconds <= 0) {
            return 0.0;
        }

        return max(0.0, min(5.0, $watchTimeSeconds / $durationSeconds));
    }

    private function intelligenceScore(PostVideoMetric $metric): float
    {
        return max(-45, min(65,
            ($metric->avg_completion_rate * 30)
            + ($metric->completion_rate * 24)
            + ($metric->rewatch_rate * 22)
            + (min(10, $metric->loops_count) * 3)
            - ($metric->skip_rate * 42)
        ));
    }

    private function positiveFloat($value): float
    {
        return is_numeric($value) ? max(0.0, (float) $value) : 0.0;
    }
}
