<?php

namespace App\Services\Timeline;

use App\Models\FeedEvent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class FeedSeenService
{
    public function record(FeedEvent $event, array $payload = []): void
    {
        if (!$event->user_id || !in_array($event->event_type, FeedTelemetryService::SEEN_EVENT_TYPES, true)) return;
        $identity = $payload['exposure_id'] ?? $payload['playback_session_id'] ?? $event->session_id ?? 'event:'.$event->id;
        try {
            $at = Carbon::parse($payload['occurred_at'] ?? $event->created_at);
        } catch (\Throwable) {
            $at = now();
        }
        $at->setTimezone(config('app.timezone', 'UTC'));
        if ($at->greaterThan(now())) $at = now();
        if ($at->lessThan(now()->subDays(7))) return;
        DB::transaction(function () use ($event, $identity, $at) {
            $key = ['user_id' => $event->user_id, 'post_id' => $event->post_id];
            $inserted = DB::table('feed_exposures')->insertOrIgnore($key + [
                'exposure_key' => hash('sha256', (string) $identity), 'occurred_at' => $at,
            ]);
            // Progress/complete events in one exposure must not extend the cooldown.
            if (!$inserted) return;
            DB::table('feed_seen_summaries')->insertOrIgnore($key + ['last_seen_at' => $at, 'exposures_count' => 0]);
            $row = DB::table('feed_seen_summaries')->where($key)->lockForUpdate()->first();
            DB::table('feed_seen_summaries')->where($key)->update([
                'last_seen_at' => Carbon::parse($row->last_seen_at)->max($at),
                'exposures_count' => $row->exposures_count + 1,
            ]);
        }, 3);
    }

    public function recentIds(int $userId): array
    {
        return DB::table('feed_seen_summaries')->where('user_id', $userId)
            ->where('last_seen_at', '>=', now()->subHours((int) config('feed.seen_cooldown_hours', 24)))
            ->orderByDesc('last_seen_at')->pluck('post_id')->map(fn ($id) => (int) $id)->all();
    }
}
