<?php

namespace App\Http\Resources\Ad;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use App\Http\Resources\User\User\UserPreviewResource;
use App\Http\Resources\User\Timeline\TimelineResource;
use App\Services\Ad\AdDestinationResolver;
use App\Services\Ad\AdMessenger;
use App\Services\Ad\BangladeshAdBudget;
use App\Services\Relations\FollowService;

class AdResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $sourceType = $this->source_type ?: 'creative';
        $destination = app(AdDestinationResolver::class)->resolve($this->resource);
        $legacyCtaType = blank($this->cta_type) && filled($this->target_url) && filled($this->cta_text)
            ? 'VISIT_WEBSITE'
            : ($this->cta_type ?: 'NO_BUTTON');
        $placement = in_array($request->query('placement'), ['feed', 'reels', 'sidebar'], true)
            ? $request->query('placement')
            : 'sidebar';
        $nativeMessage = $this->destination_type === AdMessenger::DESTINATION;
        $ctaEnabled = $legacyCtaType !== 'NO_BUTTON' && ($nativeMessage ? AdMessenger::enabled() : filled($destination));
        $clickPath = $nativeMessage ? "/ads/{$this->id}/message" : "/api/ads/click/{$this->id}";
        $viewer = $request->user();
        $advertiser = $this->user;
        $follow = ['following' => false, 'requested' => false, 'can_follow' => false];
        if ($viewer && $advertiser && $viewer->id !== $advertiser->id) {
            $followService = new FollowService($viewer, $advertiser);
            $follow = [
                'following' => $followService->isFollowing(),
                'requested' => $followService->followRequested(),
                'can_follow' => $followService->canFollow(),
            ];
        }
        $ctaIcon = match ($this->destination_type) {
            'whatsapp' => 'whatsapp',
            'phone' => 'phone',
            'message', AdMessenger::DESTINATION => 'message-circle-02',
            'profile', 'internal_post' => 'arrow-up-right',
            default => 'arrow-up-right',
        };
        $useReelsAsset = $placement === 'reels' && $this->reels_media_id && $this->reelsMedia;
        $placementMedia = $useReelsAsset ? $this->reelsMedia : $this->displayMedia();
        $placementSourceType = $useReelsAsset ? 'asset' : ($sourceType === 'post' ? 'post' : 'asset');

        return [
            'id' => $this->id,
            'campaign_id' => $this->id,
            'creative_id' => $this->id,
            'title' => $this->display_title,
            'headline' => $this->headline ?: $this->display_title,
            'primary_text' => $this->primary_text ?: $this->display_content,
            'content' => $this->primary_text ?: $this->display_content,
            // Deliberately never expose the advertiser's destination URL to clients.
            'target_url' => null,
            'click_url' => $ctaEnabled ? url("{$clickPath}?placement={$placement}" . ($this->delivery_id ? '&delivery_id=' . urlencode($this->delivery_id) : '')) : null,
            'delivery_id' => $this->delivery_id,
            'qualified_view_billing' => $this->billing_policy_version === BangladeshAdBudget::VERSION,
            'selection_lane' => $this->selection_lane,
            'model_version' => $this->selection_model_version,
            'why_this_ad' => $this->selection_reasons ?: ['broad_reach'],
            'cta_enabled' => $ctaEnabled,
            'cta_icon' => $ctaEnabled ? $ctaIcon : null,
            'cta_text' => $ctaEnabled ? $this->cta_text : null,
            'target_topics' => $this->target_topics ?: [],
            'source_type' => $sourceType,
            'source_post_id' => $this->source_post_id,
            'source_post' => $sourceType === 'post' && $this->sourcePost
                ? TimelineResource::make($this->sourcePost)
                : null,
            'placement_creative' => [
                'kind' => $placementSourceType,
                'source_post' => $placementSourceType === 'post' && $this->sourcePost
                    ? TimelineResource::make($this->sourcePost)
                    : null,
                'metadata' => \Illuminate\Support\Arr::only($placementMedia?->metadata ?? [], ['dimensions', 'display_dimensions', 'aspect_ratio', 'duration_seconds', 'is_portrait']),
                'media_type' => $placementMedia?->type->value ?: $this->type,
                'media_url' => $placementMedia?->source_url,
                'video_url' => $placementMedia?->type->isVideo() ? $placementMedia->source_url : null,
                'thumbnail_url' => $placementMedia?->thumbnail_url ?: $this->preview_image_url,
            ],
            'advertiser' => new UserPreviewResource($advertiser, ['meta' => ['relationship' => ['follow' => $follow]]]),
            'objective' => $this->objective,
            'placement_flags' => $this->placement_flags ?: ['sidebar'],
            'placement' => $placement,
            'media_presentation' => $this->media_presentation,
            'cta_type' => $legacyCtaType,
            'destination_type' => $this->destination_type ?: 'external_url',
            'media_images' => $sourceType === 'creative' && $this->display_media_type === 'image'
                ? $this->media->filter(fn ($media) => $media->type->value === 'image' && $media->status->isProcessed())
                    ->sortBy('id')->map(fn ($media) => ['id' => $media->id, 'source_url' => $media->source_url, 'lqip_base64' => $media->lqip_base64])
                    ->values()->all()
                : [],
            'media_srcset' => \App\Services\Ad\AdImageVariants::srcset($this->displayMedia()?->metadata ?? [], $this->display_media_url),
            'media_metadata' => \Illuminate\Support\Arr::only($this->displayMedia()?->metadata ?? [], ['dimensions', 'display_dimensions', 'aspect_ratio', 'duration_seconds', 'is_portrait']),
            'media_type' => $this->display_media_type,
            'media_url' => $this->display_media_url,
            'video_url' => $this->display_media_type === 'video' ? $this->display_media_url : null,
            'thumbnail_url' => $this->display_thumbnail_url,
            'preview_image_url' => $this->preview_image_url,
            'engagement_counts' => [
                'likes' => $this->engagements()->where('type', 'like')->count(),
                'comments' => $this->engagements()->where('type', 'comment')->count(),
                'shares' => $this->events()->where('event_type', 'share')->count(),
                'saves' => $this->engagements()->where('type', 'save')->count(),
            ],
            'viewer_engagement' => [
                'liked' => $viewer ? $this->engagements()->where(['user_id' => $viewer->id, 'type' => 'like'])->exists() : false,
                'saved' => $viewer ? $this->engagements()->where(['user_id' => $viewer->id, 'type' => 'save'])->exists() : false,
            ]
        ];
    }
}
