<?php

namespace App\Models;

use App\Support\Num;
use App\Enums\Ad\AdStatus;
use App\Enums\Ad\AdApproval;
use App\Enums\Ad\CampaignStatus;
use App\Enums\Post\PostStatus;
use App\Services\Ad\CampaignCreativeList;
use Illuminate\Database\Eloquent\Model;
use App\Support\Casts\ModelTimestampCast;
use Illuminate\Support\Collection;

class Ad extends Model
{
    protected $guarded = [];

    protected $casts = [
        'status' => AdStatus::class,
        'campaign_status' => CampaignStatus::class,
        'campaign_audience' => 'array',
        'approved_at' => 'datetime',
        'builder_payload' => 'array',
        'reviewed_post_snapshot' => 'boolean',
        'last_edited_at' => 'datetime',
        'approval' => AdApproval::class,
        'target_topics' => 'array',
        'placement_flags' => 'array',
        'creative_upload_ids' => 'array',
        'creative_manifest' => 'array',
        'delivery_schedule' => 'array',
        'utm_parameters' => 'array',
        'media_presentation' => 'array',
        'funding_metadata' => 'array',
        'renew_once' => 'boolean',
        'renewal_at' => 'datetime',
        'renewal_warned_at' => 'datetime',
        'start_at' => 'datetime',
        'end_at' => 'datetime',
        'creative_submitted_at' => 'datetime',
        'draft_deleted_at' => 'datetime',
        'archived_at' => 'datetime',
        'frequency_cap' => 'integer',
        'created_at' => ModelTimestampCast::class,
        'last_show_at' => ModelTimestampCast::class,
        'last_charge_at' => ModelTimestampCast::class
    ];

    protected static function booted(): void
    {
        static::saving(function (Ad $ad) {
            $ad->campaign_status = CampaignStatus::fromCampaign($ad);
            if ($ad->exists && $ad->isDirty(['status', 'archived_at'])
                && $ad->getOriginal('campaign_status') === CampaignStatus::ACTIVE) {
                $ad->delivery_generation = (int) $ad->delivery_generation + 1;
            }
        });
        static::updating(function (Ad $ad) {
            if ($ad->isDirty('campaign_status') && $ad->campaign_status === CampaignStatus::IN_REVIEW) {
                $ad->recordCampaignActivity('submitted');
            }
        });
        static::updated(function (Ad $ad) {
            if ($ad->wasChanged('campaign_status')) {
                \App\Events\Business\CampaignStatusChanged::afterCommit(
                    $ad->user_id,
                    in_array(CampaignStatus::IN_REVIEW, [$ad->campaign_status, $ad->getOriginal('campaign_status')], true)
                );
            }
        });
        static::saved(function (Ad $ad) {
            if ($ad->approval === AdApproval::APPROVED && $ad->status !== AdStatus::DRAFT
                && ! $ad->source_post_id && (! $ad->engagement_post_id || $ad->wasChanged('approved_at'))) {
                app(\App\Services\Ad\CampaignPost::class)->ensure($ad, sync: $ad->wasChanged('approved_at'));
            }
            if (\App\Services\Ad\CampaignRelevanceRanker::enabled()
                && ($ad->wasRecentlyCreated || $ad->wasChanged(['title', 'content', 'target_topics', 'target_category', 'approval']))) {
                app(\App\Services\Ad\CampaignRelevanceRanker::class)->index($ad);
            }
        });
    }

    public function getCampaignLabelAttribute(): string
    {
        if (filled($this->campaign_name)) {
            return $this->campaign_name;
        }

        if ($this->status !== AdStatus::DRAFT && filled($this->title)) {
            return html_entity_decode($this->title, ENT_QUOTES, 'UTF-8');
        }

        return $this->generatedCampaignName(data_get($this->builder_payload, 'form.objective') ?: ($this->objective ?: 'traffic'));
    }

    public function generatedCampaignName(string $objective): string
    {
        return __('business/ads.form.objectives.'.$objective).' '.__('Campaign').' — '
            .\Illuminate\Support\Carbon::parse($this->getRawOriginal('created_at'))->setTimezone(config('app.timezone', 'UTC'))->format('d M Y');
    }

    public function creativePublication()
    {
        return $this->belongsTo(MediaPublication::class, 'creative_upload_id');
    }

    public function scopeSavedDrafts($query)
    {
        return $query->whereNull('draft_deleted_at')->where('status', AdStatus::DRAFT)->where(fn ($drafts) => $drafts
            ->whereNull('creative_submitted_at')
            ->orWhereDoesntHave('creativePublication', fn ($uploads) => $uploads->whereIn('status', ['uploading', 'processing', 'ready'])));
    }

    public function campaignRevision()
    {
        return $this->hasOne(AdRevision::class, 'draft_ad_id');
    }

    public function revisions()
    {
        return $this->hasMany(AdRevision::class);
    }

    public function adSets()
    {
        return $this->hasMany(CampaignAdSet::class);
    }

    public function creativeVariants()
    {
        return $this->hasManyThrough(CampaignCreativeVariant::class, CampaignAdSet::class);
    }

    public function scopeCampaigns($query)
    {
        return $query->whereDoesntHave('campaignRevision');
    }

    public function scopeApproved($query)
    {
        return $query->where('approval', AdApproval::APPROVED);
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

    public function sourcePost()
    {
        return $this->belongsTo(Post::class, 'source_post_id', 'id');
    }

    public function engagementPost()
    {
        return $this->belongsTo(Post::class, 'engagement_post_id');
    }

    public function reelsMedia()
    {
        return $this->belongsTo(Media::class, 'reels_media_id', 'id');
    }

    public function scopeExcludeDraft($query)
    {
        return $query->where('status', '!=', AdStatus::DRAFT);
    }

    public function scopePublished($query)
    {
        return $query->where('status', AdStatus::PUBLISHED)->whereNull('archived_at');
    }

    public function media()
    {
        return $this->morphMany(Media::class, 'mediaable', 'mediaable_type', 'mediaable_id', 'id', 'id');
    }

    public function impressions()
    {
        return $this->hasMany(AdImpression::class, 'ad_id', 'id');
    }

    public function events()
    {
        return $this->hasMany(AdEvent::class, 'ad_id');
    }

    public function leads()
    {
        return $this->hasMany(AdLead::class, 'ad_id');
    }

    public function engagements()
    {
        return $this->hasMany(AdEngagement::class, 'ad_id');
    }

    public function recordCampaignActivity(string $action, ?string $reason = null): void
    {
        \Illuminate\Support\Facades\DB::table('ad_campaign_activity')->insert([
            'ad_id' => $this->id, 'actor_id' => auth()->id(), 'action' => $action,
            'reason' => $reason, 'created_at' => now(),
        ]);
    }

    public function reviewSubmissionVersion(): string
    {
        $submission = \Illuminate\Support\Facades\DB::table('ad_campaign_activity')
            ->where('ad_id', $this->id)->where('action', 'submitted')->max('id');

        return hash('sha256', $submission.':'.$this->approvedCreativeVersion());
    }

    public function getPreviewImageUrlAttribute()
	{
		$media = $this->displayMedia();

		if(empty($media)) {
			return asset(config('ads.ad.default_preview'));
		}

        if($media->type->isVideo()) {
            return $media->thumbnail_url ?: asset(config('ads.ad.default_preview'));
        }

		return $media->source_url ?: asset(config('ads.ad.default_preview'));
	}

    public function getCampaignThumbnailUrlAttribute(): ?string
    {
        $media = $this->displayMedia();
        if (! $media) return null;
        if ($media->thumbnail_url) return $media->thumbnail_url;
        if ($media->type->isVideo()) return null;

        $variant = collect(data_get($media->metadata, 'responsive_images', []))
            ->filter(fn ($item) => ! empty($item['disk']) && ! empty($item['path']) && ! empty($item['width']))
            ->sortBy('width')->first();
        if ($variant) return \Illuminate\Support\Facades\Storage::disk($variant['disk'])->url($variant['path']);

        return data_get($media->metadata, 'dimensions.width', PHP_INT_MAX) <= 480 ? $media->source_url : null;
    }

    public function getDisplayTitleAttribute(): ?string
    {
        return $this->reviewed_post_snapshot ? $this->title : ($this->title ?: $this->sourcePost?->title);
    }

    public function getDisplayContentAttribute(): ?string
    {
        return $this->reviewed_post_snapshot ? $this->content : ($this->content ?: $this->sourcePost?->content);
    }

    public function getDisplayMediaTypeAttribute(): ?string
    {
        return $this->displayMedia()?->type->value ?: $this->type;
    }

    public function getDisplayMediaUrlAttribute(): ?string
    {
        return $this->displayMedia()?->source_url;
    }

    public function getDisplayThumbnailUrlAttribute(): ?string
    {
        return $this->displayMedia()?->thumbnail_url ?: $this->preview_image_url;
    }

    public function isPostSourced(): bool
    {
        return $this->source_type === 'post';
    }

    public function promotedProduct()
    {
        return $this->belongsTo(Product::class, 'promoted_product_id');
    }

    public function isSourceAvailable(): bool
    {
        if (config('post_engagement.lifecycle') && $this->engagement_initialized_at && ! $this->engagement_post_id) return false;
        if ($this->engagement_post_id && ! $this->source_post_id
            && ! \Illuminate\Support\Facades\DB::table('posts')->where('id', $this->engagement_post_id)
                ->where('status', PostStatus::ACTIVE->value)->exists()) return false;

        if ($this->promoted_product_id) {
            return config('ads.campaign_product_ads')
                && $this->promotedProduct?->user_id === $this->user_id
                && $this->promotedProduct->status === \App\Enums\Product\ProductStatus::ACTIVE
                && $this->promotedProduct->approval === \App\Enums\Product\ProductApproval::APPROVED
                && $this->promotedProduct->stock_quantity > 0
                && $this->displayMedia()?->status->isProcessed();
        }

        if(! $this->isPostSourced()) {
            return true;
        }

        $post = $this->sourcePost;

        if(empty($post) || $post->status !== PostStatus::ACTIVE) {
            return false;
        }

        if($this->reviewed_post_snapshot ? $this->type === 'text' : $post->type->isTextified()) {
            return true;
        }

        return ($this->reviewed_post_snapshot ? $this->campaignMedia()->filter(CampaignCreativeList::supportsMedia(...))
            : CampaignCreativeList::postMedia($post))->isNotEmpty();
    }

    public function isSourceAvailableForPlacement(string $placement): bool
    {
        if(! $this->isSourceAvailable()) {
            return false;
        }
        if ($this->approved_at && $this->source_type === 'creative' && ! $this->promoted_product_id
            && ! $this->displayMedia()?->status->isProcessed()) return false;

        if ($this->promoted_product_id) return $placement === 'feed';
        if (in_array($placement, \App\Services\Ad\CampaignListingDestination::PLACEMENTS, true)) {
            return $this->cta_type !== 'NO_BUTTON' && $this->displayMedia()?->status->isProcessed()
                && app(\App\Services\Ad\CampaignListingDestination::class)->find($placement, $this->target_url, $this->user_id);
        }
        if ($placement === 'marketplace_detail') {
            return $this->displayMedia()?->status->isProcessed()
                && CampaignCreativeList::supportsMedia($this->displayMedia());
        }
        if ($this->rotatesPlacementCreative($placement)) return $this->placementMedia($placement)->isNotEmpty();

        if ($placement === 'stories') {
            return config('ads.campaign_story_ads') && ! $this->isPostSourced()
                && self::supportsStoryMedia($this->displayMedia());
        }

        return $placement !== 'reels' || $this->mediaForPlacement('reels')->isNotEmpty();
    }

    public function mediaForPlacement(string $placement): Collection
    {
        if ($this->rotatesPlacementCreative($placement)) return $this->placementMedia($placement);

        if (! in_array($placement, ['feed', 'reels', 'sidebar'], true) || $this->promoted_product_id) {
            return collect([$this->displayMedia()])->filter();
        }

        $items = $this->isPostSourced() && ! $this->reviewed_post_snapshot
            ? CampaignCreativeList::postMedia($this->sourcePost)
            : $this->campaignMedia()->filter(CampaignCreativeList::supportsMedia(...))->values();

        if ($placement === 'reels' && $this->reelsMedia && ! $items->contains('id', $this->reels_media_id)) {
            // Older campaigns can have a separate, explicitly reviewed Reels asset.
            if (CampaignCreativeList::supportsMedia($this->reelsMedia)) {
                return collect([$this->reelsMedia]);
            }
        }

        return $items;
    }

    public function rotatesPlacementCreative(string $placement): bool
    {
        return config('ads.campaign_creative_delivery') && ($this->creative_manifest['placement_rotation'] ?? false)
            && in_array($placement, ['feed', 'sidebar', 'reels'], true);
    }

    public function placementMedia(string $placement): Collection
    {
        $media = $this->media->keyBy('id');
        $manifest = $this->creative_manifest;

        return collect($manifest['items'] ?? [])->map(function ($entry) use ($media, $placement, $manifest) {
            $asset = $media->get($entry['media_id'] ?? null);

            return $asset?->status->isProcessed()
                && CampaignCreativeList::assignedTo($entry, $asset, $placement, $manifest['reels_id']) ? $asset : null;
        })->filter()->take(CampaignCreativeList::MAX_PLACEMENT_ASSETS)->values();
    }

    public function approvedCreativeVersion(): string
    {
        $version = [$this->id, $this->creative_manifest, $this->reels_media_id,
            $this->media_presentation, $this->title, $this->content, $this->target_url, $this->cta_type];
        if ($this->delivery_generation) $version[] = $this->delivery_generation;

        return hash('sha256', json_encode($version));
    }

    public static function supportsStoryMedia(?Media $media): bool
    {
        if (! $media || ! $media->status->isProcessed() || ! ($media->type->isVideo() || $media->type->isImage())) return false;
        $size = data_get($media->metadata, 'display_dimensions') ?: data_get($media->metadata, 'dimensions', []);
        $width = (int) ($size['width'] ?? 0);
        $height = (int) ($size['height'] ?? 0);

        return $height > 0 && abs($width / $height - 9 / 16) < 0.035;
    }

    public function displayMedia(): ?Media
    {
        if ($this->promoted_product_id) {
            return $this->promotedProduct?->media->firstWhere('id', $this->promoted_media_id);
        }

        if($this->isPostSourced() && ! $this->reviewed_post_snapshot) {
            return $this->sourcePost?->media?->first();
        }

        return $this->campaignMedia()->first();
    }

    public function campaignMedia(): \Illuminate\Database\Eloquent\Collection
    {
        if ($this->creative_manifest === null) {
            return $this->media->reject(fn (Media $media) => (int) $media->id === (int) $this->reels_media_id)->values();
        }
        $media = $this->media->keyBy('id');
        $ordered = collect($this->creative_manifest['items'])->reject(fn ($entry) => $entry['reels_only'])
            ->map(fn ($entry) => $media->get($entry['media_id'] ?? null))->filter()->values();

        return new \Illuminate\Database\Eloquent\Collection($ordered->all());
    }

    public function getFormattedIdAttribute(): string
    {
        return Num::leadingZero($this->id);
    }

    public function getFormattedSpentBudgetAttribute(): string
    {
        return Num::currency($this->spent_budget);
    }

    public function getFormattedTotalBudgetAttribute(): string
    {
        return Num::currency($this->total_budget);
    }

    public function getFormattedViewsCountAttribute(): string
    {
        return Num::abbreviate($this->views_count);
    }

    public function getFormattedClicksCountAttribute(): string
    {
        return Num::abbreviate($this->clicks_count);
    }

    public function getRemainingBudgetAttribute(): float
    {
        return max(0, round(((float) $this->total_budget - (float) $this->spent_budget), 2));
    }

    public function getFormattedRemainingBudgetAttribute(): string
    {
        return Num::currency($this->remaining_budget);
    }

    public function getTargetTopicsTextAttribute(): string
    {
        return collect($this->target_topics ?: [])->join(', ');
    }

    public function getFormattedPricePerViewAttribute(): string
    {
        return Num::currency($this->price_per_view);
    }
}
