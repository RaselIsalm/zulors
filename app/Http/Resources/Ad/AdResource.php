<?php

namespace App\Http\Resources\Ad;

use App\Enums\Ad\AdEventType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use App\Http\Resources\User\User\UserPreviewResource;
use App\Http\Resources\User\Timeline\TimelineResource;
use App\Services\Ad\AdDestinationResolver;
use App\Services\Ad\AdMessenger;
use App\Services\Ad\CampaignCreativeList;
use App\Services\Relations\FollowService;

class AdResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $sourceType = $this->reviewed_post_snapshot ? 'creative' : ($this->source_type ?: 'creative');
        $engagementPost = $this->isPostSourced() && $this->sourcePost?->status === \App\Enums\Post\PostStatus::ACTIVE
            ? TimelineResource::make($this->sourcePost)->resolve($request)
            : null;
        $destination = app(AdDestinationResolver::class)->resolve($this->resource);
        $legacyCtaType = blank($this->cta_type) && filled($this->target_url) && filled($this->cta_text)
            ? 'VISIT_WEBSITE'
            : ($this->cta_type ?: 'NO_BUTTON');
        $placement = in_array($request->query('placement'), \App\Services\Ad\AdDeliveryService::placements(), true)
            ? $request->query('placement')
            : 'sidebar';
        $nativeMessage = $this->destination_type === AdMessenger::DESTINATION;
        $ctaEnabled = $legacyCtaType !== 'NO_BUTTON' && ($nativeMessage ? AdMessenger::enabled() : filled($destination));
        $clickThroughEnabled = $placement === 'marketplace_detail'
            ? ($nativeMessage ? AdMessenger::enabled() : filled($destination))
            : $ctaEnabled;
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
        $rotation = $this->resource->rotatesPlacementCreative($placement) && $this->resource->relationLoaded('deliveryAsset');
        $items = $rotation ? collect([$this->resource->getRelation('deliveryAsset')])->filter()
            : $this->resource->mediaForPlacement($placement);
        $placementMedia = $items->first();
        $presentation = $rotation && $placement === 'reels' && (int) $placementMedia?->id !== (int) $this->reels_media_id ? null : $this->media_presentation;
        $creative = ! $this->promoted_product_id && in_array($placement, ['feed', 'reels', 'sidebar', 'marketplace_detail'], true) ? $items : collect();
        $compact = $creative->first(fn ($item) => $item->type->isImage() || $item->type->isGif()) ?? $placementMedia;
        $separateReel = $placement === 'reels' && $placementMedia && (int) $placementMedia->id === (int) $this->reels_media_id;
        $placementSourceType = $sourceType === 'post' && ! $separateReel ? 'post' : 'asset';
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
            'click_url' => $clickThroughEnabled ? url("{$clickPath}?placement={$placement}" . ($this->delivery_id ? '&delivery_id=' . urlencode($this->delivery_id) : '')) : null,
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
            'engagement_post' => $engagementPost,
            'source_post' => $sourceType === 'post' ? $engagementPost : null,
            'placement_creative' => [
                'kind' => $placementSourceType,
                'source_post' => $placementSourceType === 'post' ? $engagementPost : null,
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
            'media_srcset' => \App\Services\Ad\AdImageVariants::srcset($placementMedia?->metadata ?? [], $placementMedia?->source_url),
            'media_metadata' => $placementMedia?->metadata ?? [],
            'media_type' => $placementMedia?->type->value ?? $this->type,
            'media_items' => $placement === 'feed' ? $creative->filter(fn ($item) => $item->type->isImage() || $item->type->isGif())
                ->values()->map(CampaignCreativeList::presentation(...))->all() : [],
            'creative_items' => $creative->map(CampaignCreativeList::presentation(...))->values()->all(),
            'compact_media_url' => $creative->isEmpty() ? null : ($compact?->type->isVideo()
                ? ($compact->thumbnail_url ?: $this->preview_image_url)
                : ($compact?->source_url ?: $this->preview_image_url)),
            'media_url' => $placementMedia?->source_url,
            'video_url' => $placementMedia?->type->isVideo() ? $placementMedia->source_url : null,
            'thumbnail_url' => $placementMedia?->thumbnail_url ?: $this->preview_image_url,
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
