<?php

namespace App\Services\Ad;

use App\Enums\Post\PostStatus;
use App\Enums\Post\PostType;
use App\Models\Ad;
use App\Models\Post;
use Illuminate\Support\Facades\DB;

/** A creative campaign has one real publication, shared by every placement. */
class CampaignPost
{
    public function ensure(Ad $campaign, bool $sync = false): ?Post
    {
        if ($campaign->source_type === 'post') return $campaign->sourcePost;

        return DB::transaction(function () use ($campaign, $sync) {
            $ad = Ad::query()->lockForUpdate()->findOrFail($campaign->id);
            if ($ad->source_type === 'post') return $ad->sourcePost;
            if (config('post_engagement.lifecycle') && $ad->engagement_initialized_at && ! $ad->engagement_post_id) {
                $ad->forceFill(['status' => \App\Enums\Ad\AdStatus::PAUSED, 'pause_reason' => 'post_unavailable']);
                $ad->campaign_status = \App\Enums\Ad\CampaignStatus::fromCampaign($ad);
                $ad->saveQuietly();
                return null;
            }
            if ($ad->engagement_post_id && ! $sync) return $ad->engagementPost;
            $existing = $ad->engagementPost;
            if ($existing && $existing->status !== PostStatus::ACTIVE) return $existing;

            $media = $ad->mediaForPlacement('feed');
            if ($media->isEmpty() && $ad->displayMedia()) $media = collect([$ad->displayMedia()]);
            $post = $existing ?? new Post();
            if (! $existing && config('post_engagement.qualified_views')) {
                $post->historical_views = 0;
                $post->views_verified_since = now();
            }
            $post->forceFill([
                'user_id' => $ad->user_id,
                'title' => $ad->display_title ?: '',
                'content' => $ad->display_content ?: '',
                'type' => PostType::tryFrom($media->first()?->type->value ?? '') ?? PostType::TEXT,
                'status' => PostStatus::ACTIVE,
            ])->saveQuietly();
            if (! $existing) $ad->user()->increment('publications_count');
            $oldMedia = $post->media()->get();
            foreach ($media as $asset) {
                $copy = $asset->replicate();
                $copy->mediaable_type = $post->getMorphClass();
                $copy->mediaable_id = $post->id;
                // The approved file is immutable; reuse it with the standard shared-asset cleanup guard.
                $copy->saveQuietly();
            }
            foreach ($oldMedia as $old) {
                DB::afterCommit(fn () => (new \App\Actions\Media\DeleteMediaAction($old))->execute());
            }
            $ad->forceFill(['engagement_post_id' => $post->id, 'engagement_initialized_at' => $ad->engagement_initialized_at ?: now()])->saveQuietly();
            $campaign->engagement_post_id = $post->id;
            $campaign->setRelation('engagementPost', $post);
            return $post;
        }, 3);
    }
}
