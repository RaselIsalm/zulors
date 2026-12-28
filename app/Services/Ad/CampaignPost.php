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
        if ($campaign->source_post_id) return $campaign->sourcePost;

        return DB::transaction(function () use ($campaign, $sync) {
            $ad = Ad::query()->lockForUpdate()->findOrFail($campaign->id);
            if ($ad->source_post_id) return $ad->sourcePost;
            if ($ad->engagement_post_id && ! $sync) return $ad->engagementPost;
            $existing = $ad->engagementPost;
            if ($existing && $existing->status !== PostStatus::ACTIVE) return $existing;

            $media = $ad->mediaForPlacement('feed');
            if ($media->isEmpty() && $ad->displayMedia()) $media = collect([$ad->displayMedia()]);
            $post = $existing ?? new Post();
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
            $ad->forceFill(['engagement_post_id' => $post->id])->saveQuietly();
            $campaign->engagement_post_id = $post->id;
            $campaign->setRelation('engagementPost', $post);
            return $post;
        }, 3);
    }
}
