<?php

namespace App\Services\Timeline;

use App\Enums\Post\PostStatus;
use App\Http\Resources\User\Timeline\ReactionCollection;
use App\Models\Block;
use App\Models\Post;
use App\Models\User;
use App\Support\Num;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class PostEngagementService
{
    public function visible(?User $viewer, bool $includeDeletedOwner = false): Builder
    {
        $query = Post::query()->where(function ($q) use ($viewer, $includeDeletedOwner) {
            $q->where('status', PostStatus::ACTIVE);
            if ($viewer && $includeDeletedOwner) $q->orWhere(fn ($own) => $own->where('user_id', $viewer->id)->where('status', PostStatus::DELETED));
        });
        if ($viewer) {
            $blocked = Block::where('blocker_id', $viewer->id)->pluck('blocked_id')
                ->merge(Block::where('blocked_id', $viewer->id)->pluck('blocker_id'));
            $query->whereNotIn('user_id', $blocked);
        }
        return $query;
    }

    public function snapshot(Post $post, Request $request): array
    {
        $count = fn ($value) => ['raw' => (int) $value, 'formatted' => Num::abbreviate((int) $value)];
        return [
            'id' => $post->id, 'hash_id' => $post->hash_id,
            'engagement_version' => (int) $post->engagement_version,
            'comments_count' => $count($post->comments_count),
            'shares_count' => $count($post->shares_count),
            'views_count' => $count($post->views_count),
            'bookmarks_count' => $count($post->bookmarks_count),
            'reactions' => ReactionCollection::forPost($post)->resolve($request),
            'bookmarked' => $request->user() ? $post->isBookmarkedBy($request->user()->id) : false,
        ];
    }

    public function qualify(array $payload, ?User $actor): void
    {
        if (! config('post_engagement.qualified_views') && ! config('post_engagement.view_shadow')) return;
        if ($actor?->is_feed_test_account || ($payload['object_type'] ?? null) !== 'post'
            || ($payload['event_name'] ?? null) !== 'qualified_view') return;
        $meta = $payload['metadata'] ?? [];
        if ((float) ($meta['viewport_ratio'] ?? 0) < .5 || (float) ($meta['viewport_ratio'] ?? 0) > 1
            || (int) ($meta['visible_ms'] ?? 0) < 3000 || (int) ($meta['visible_ms'] ?? 0) > 60000
            || empty($meta['exposure_id']) || empty($payload['viewer_key'])) return;
        $at = Carbon::parse($payload['occurred_at']);
        if ($at->gt(now()->addSeconds(5)) || $at->lt(now()->subDays(7))) return;
        DB::transaction(function () use ($payload, $meta, $at, $actor) {
            $post = $this->visible($actor)->whereKey((int) $payload['object_id'])->lockForUpdate()->first();
            if (! $post) return;
            if ($post->type->isVideo() && ((float) ($meta['watch_time_seconds'] ?? 0) < 3 || empty($meta['is_playing']))) return;
            // Serialize qualification per post and use current reads under MySQL REPEATABLE READ.
            // Block checks may have established an earlier snapshot while waiting for the post lock.
            $existing = DB::table('post_view_receipts')->where('event_id', $payload['event_id'])
                ->orWhere(fn ($q) => $q->where('post_id', $post->id)->where('viewer_key', $payload['viewer_key'])->where('exposure_id', $meta['exposure_id']))->lockForUpdate()->first();
            if ($existing) return;
            $last = DB::table('post_view_receipts')->where('post_id', $post->id)->where('viewer_key', $payload['viewer_key'])
                ->where('counted', true)->where('qualified_at', '>', $at->copy()->subDay())->where('qualified_at', '<', $at->copy()->addDay())->lockForUpdate()->first();
            $counted = config('post_engagement.qualified_views') && ! $last
                && $post->views_verified_since && $at->gte(Carbon::parse($post->views_verified_since));
            DB::table('post_view_receipts')->insert([
                'event_id' => $payload['event_id'], 'exposure_id' => $meta['exposure_id'],
                'post_id' => $post->id, 'viewer_key' => $payload['viewer_key'],
                'surface' => $payload['surface'], 'qualified_at' => $at, 'counted' => $counted,
            ]);
            if ($counted) {
                DB::table('posts')->where('id', $post->id)->increment('views_count', 1, ['engagement_version' => DB::raw('engagement_version + 1')]);
                DB::afterCommit(fn () => \App\Events\User\Timeline\PostUpdatedEvent::dispatchSafely($post));
            }
        }, 3);
    }
}
