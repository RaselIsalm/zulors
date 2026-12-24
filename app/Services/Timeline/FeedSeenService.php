<?php

namespace App\Services\Timeline;

use App\Database\Configs\Table;
use App\Models\FeedEvent;
use Illuminate\Database\Eloquent\Builder;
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

    public function backfill(FeedEvent $event): void
    {
        if (!$event->user_id || !$event->post_id || !in_array($event->event_type, FeedTelemetryService::SEEN_EVENT_TYPES, true)) return;

        $key = ['user_id' => $event->user_id, 'post_id' => $event->post_id];
        $at = Carbon::parse($event->created_at);

        DB::table('feed_seen_summaries')->insertOrIgnore($key + [
            'last_seen_at' => $at,
            'exposures_count' => 1,
        ]);
        DB::table('feed_seen_summaries')->where($key)
            ->where('last_seen_at', '<', $at)
            ->update(['last_seen_at' => $at]);
    }

    public function excludeHomeSeen(Builder $query, int $userId): Builder
    {
        // A Home post is unseen only when it has never been exposed to this
        // viewer. Cooldown-only filtering made older seen posts look new again
        // and could starve the explicit least-recently-seen refill path.
        $query->whereNotExists(function ($seen) use ($userId) {
            $seen->selectRaw('1')
                ->from('feed_seen_summaries as feed_seen')
                ->whereColumn('feed_seen.post_id', Table::POSTS.'.id')
                ->where('feed_seen.user_id', $userId);
        });

        if(!config('feed.seen_once_backfill_complete')) {
            // During backfill, use the legacy event table as the same durable
            // seen ledger so old impressions do not re-enter the unseen pool.
            $query->whereNotExists(function ($events) use ($userId) {
                $events->selectRaw('1')
                    ->from(Table::FEED_EVENTS.' as seen_events')
                    ->whereColumn('seen_events.post_id', Table::POSTS.'.id')
                    ->where('seen_events.user_id', $userId)
                    ->whereIn('seen_events.event_type', FeedTelemetryService::SEEN_EVENT_TYPES);
            });
        }

        return $query;
    }

    public function recentIds(int $userId): array
    {
        return DB::table('feed_seen_summaries')->where('user_id', $userId)
            ->where('last_seen_at', '>=', now()->subHours((int) config('feed.seen_cooldown_hours', 24)))
            ->orderByDesc('last_seen_at')->pluck('post_id')->map(fn ($id) => (int) $id)->all();
    }
}
