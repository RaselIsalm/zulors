<?php

namespace App\Http\Resources\Ad;

use App\Enums\Ad\AdEventType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use App\Http\Resources\User\User\UserPreviewResource;
use App\Http\Resources\User\Timeline\TimelineResource;
use App\Services\Ad\AdDestinationResolver;
use App\Services\Ad\AdMessenger;
use App\Services\Relations\FollowService;

class AdResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $sourceType = $this->reviewed_post_snapshot ? 'creative' : ($this->source_type ?: 'creative');
        $destination = app(AdDestinationResolver::class)->resolve($this->resource);
        $legacyCtaType = blank($this->cta_type) && filled($this->target_url) && filled($this->cta_text)
            ? 'VISIT_WEBSITE'
            : ($this->cta_type ?: 'NO_BUTTON');
        $placement = in_array($request->query('placement'), \App\Services\Ad\AdDeliveryService::placements(), true)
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
        $ctaIcon = AdDestinationResolver::icon($this->destination_type);
        $useReelsAsset = $placement === 'reels' && $this->reels_media_id && $this->reelsMedia;
        $rotation = $this->resource->rotatesPlacementCreative($placement) && $this->resource->relationLoaded('deliveryAsset');
        $placementMedia = $rotation ? $this->resource->getRelation('deliveryAsset') : ($useReelsAsset ? $this->reelsMedia : $this->displayMedia());
        $presentation = $rotation && $placement === 'reels' && (int) $placementMedia?->id !== (int) $this->reels_media_id
            ? null : $this->media_presentation;
        $creative = ($this->creative_manifest !== null || $this->reviewed_post_snapshot) && ! $this->promoted_product_id
            ? $this->campaignMedia() : collect();
        if ($rotation) $creative = collect([$placementMedia])->filter();
        $compact = $creative->first(fn ($item) => $item->type->isImage()) ?? $this->displayMedia();
        $placementSourceType = $useReelsAsset ? 'asset' : ($sourceType === 'post' ? 'post' : 'asset');
        $variant = $this->resource->relationLoaded('deliveryVariant') ? $this->resource->getRelation('deliveryVariant') : null;
        $headline = $variant && ! $variant->creative_asset_id ? $variant->headline : $this->display_title;
        $caption = $variant && ! $variant->creative_asset_id ? $variant->caption : $this->display_content;

        return [
            'id' => $this->id,
            'campaign_id' => $this->id,
            'creative_id' => $this->id,
            'creative_asset_id' => $placementMedia?->id,
            'creative_variant_id' => $variant?->id,
            'title' => $headline,
            'headline' => $headline,
            'primary_text' => $caption,
            'content' => $caption,
            'share_url' => $this->isPostSourced() && $this->sourcePost ? $this->sourcePost->url : url("/ads/{$this->id}/details"),
            // Deliberately never expose the advertiser's destination URL to clients.
            'target_url' => null,
            'click_url' => $ctaEnabled ? url("{$clickPath}?placement={$placement}" . ($this->delivery_id ? '&delivery_id=' . urlencode($this->delivery_id) : '')) : null,
            'delivery_id' => $this->delivery_id,
            'qualified_view_billing' => $this->billing_policy_version === \App\Services\Ad\BangladeshAdBudget::VERSION
                || \App\Services\Ad\FixedViewCampaignBudget::applies($this->resource),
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
                'metadata' => $placementMedia?->metadata ?? [],
                'media_type' => $placementMedia?->type->value ?: $this->type,
                'media_url' => $placementMedia?->source_url,
                'video_url' => $placementMedia?->type->isVideo() ? $placementMedia->source_url : null,
                'thumbnail_url' => $placementMedia?->thumbnail_url ?: $this->preview_image_url,
            ],
            'advertiser' => new UserPreviewResource($advertiser, ['meta' => ['relationship' => ['follow' => $follow]]]),
            'objective' => $this->objective,
            'product' => $this->promoted_product_id ? [
                'id' => $this->promotedProduct?->hash_id,
                'price' => $this->promotedProduct?->formatted_sale_price,
                'in_stock' => $this->promotedProduct?->stock_quantity > 0,
            ] : null,
            'placement_flags' => $this->placement_flags ?: ['sidebar'],
            'placement' => $placement,
            'media_presentation' => $presentation,
            'cta_type' => $legacyCtaType,
            'destination_type' => $this->destination_type ?: 'external_url',
            'media_srcset' => \App\Services\Ad\AdImageVariants::srcset(($rotation ? $placementMedia : $this->displayMedia())?->metadata ?? [], $rotation ? $placementMedia?->source_url : $this->display_media_url),
            'media_metadata' => ($rotation ? $placementMedia : $this->displayMedia())?->metadata ?? [],
            'media_type' => $rotation ? $placementMedia?->type->value : $this->display_media_type,
            'media_items' => $placement === 'feed' ? $creative->filter(fn ($item) => $item->type->isImage())
                ->values()->map(\App\Services\Ad\CampaignCreativeList::presentation(...))->all() : [],
            'creative_items' => $placement === 'feed' ? $creative->map(\App\Services\Ad\CampaignCreativeList::presentation(...))->all() : [],
            'compact_media_url' => $creative->isEmpty() ? null : ($compact?->type->isVideo()
                ? ($compact->thumbnail_url ?: $this->preview_image_url)
                : ($compact?->source_url ?: $this->preview_image_url)),
            'media_url' => $rotation ? $placementMedia?->source_url : $this->display_media_url,
            'video_url' => $rotation ? ($placementMedia?->type->isVideo() ? $placementMedia->source_url : null)
                : ($this->display_media_type === 'video' ? $this->display_media_url : null),
            'thumbnail_url' => $rotation ? $placementMedia?->thumbnail_url : $this->display_thumbnail_url,
            'preview_image_url' => $this->preview_image_url,
            'engagement_counts' => [
                'likes' => $this->engagements()->where('type', 'like')->count(),
                'comments' => $this->engagements()->where('type', 'comment')->count(),
                'shares' => $this->events()->where('event_type', AdEventType::SHARE->value)->count(),
                'saves' => $this->engagements()->where('type', 'save')->count(),
            ],
            'viewer_engagement' => [
                'liked' => $viewer ? $this->engagements()->where(['user_id' => $viewer->id, 'type' => 'like'])->exists() : false,
                'saved' => $viewer ? $this->engagements()->where(['user_id' => $viewer->id, 'type' => 'save'])->exists() : false,
            ]
        ];
    }
}
