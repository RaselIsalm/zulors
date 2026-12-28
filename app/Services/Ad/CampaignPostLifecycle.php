<?php

namespace App\Services\Ad;

use App\Enums\Ad\AdStatus;
use App\Enums\Post\PostStatus;
use App\Models\Ad;
use App\Models\Post;
use Illuminate\Support\Facades\DB;

class CampaignPostLifecycle
{
    public function remove(Post $post): bool
    {
        return DB::transaction(function () use ($post) {
            $campaigns = Ad::where(fn ($q) => $q->where('source_post_id', $post->id)
                ->orWhere('engagement_post_id', $post->id))->orderBy('id')->lockForUpdate()->get();
            if ($campaigns->isEmpty()) return false;
            $locked = Post::whereKey($post->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === PostStatus::DELETED) return true;
            $locked->forceFill(['status' => PostStatus::DELETED, 'engagement_version' => $locked->engagement_version + 1])->saveQuietly();
            foreach ($campaigns as $ad) {
                if ($ad->status === AdStatus::DRAFT || $ad->status === AdStatus::COMPLETED || $ad->archived_at) continue;
                $ad->update(['status' => AdStatus::PAUSED, 'pause_reason' => 'post_unavailable']);
                $ad->recordCampaignActivity('delivery_blocked', 'post_unavailable');
            }
            DB::afterCommit(fn () => \App\Events\User\Timeline\PostUpdatedEvent::dispatchSafely($locked));
            return true;
        }, 3);
    }

    public function restore(Post $post): void
    {
        DB::transaction(function () use ($post) {
            $ads = Ad::where(fn ($q) => $q->where('source_post_id', $post->id)->orWhere('engagement_post_id', $post->id))->orderBy('id')->lockForUpdate()->get();
            $locked = Post::whereKey($post->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->status === PostStatus::DELETED, 409);
            $locked->forceFill(['status' => PostStatus::ACTIVE, 'engagement_version' => $locked->engagement_version + 1])->saveQuietly();
            foreach ($ads as $ad) if ($ad->pause_reason === 'post_unavailable') $ad->update(['pause_reason' => null]);
            $locked->user()->increment('publications_count');
            DB::afterCommit(fn () => \App\Events\User\Timeline\PostUpdatedEvent::dispatchSafely($locked));
        }, 3);
    }
}
