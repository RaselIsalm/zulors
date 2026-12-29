<?php

namespace App\Services\Ad;

use App\Actions\Ad\AdShowAction;
use App\Enums\Ad\AdEventType;
use App\Enums\Ad\CampaignStatus;
use App\Models\Ad;
use App\Models\AdDelivery;
use App\Models\AdEvent;
use App\Models\CampaignCreativeVariant;
use App\Models\Block;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AdDeliveryService
{
    public const VIEWABLE_RATIO = 0.5;
    public const IMAGE_VIEWABLE_SECONDS = 1;
    public const VIDEO_VIEWABLE_SECONDS = 2;

    public static function placements(): array
    {
        return ['feed', 'reels', 'sidebar',
            ...(config('ads.campaign_story_ads') ? ['stories'] : []),
            ...(config('ads.campaign_marketplace_placement') ? ['marketplace'] : []),
            ...(config('ads.campaign_marketplace_detail_placement') ? ['marketplace_detail'] : []),
            ...(config('ads.campaign_jobs_placement') ? ['jobs'] : []),
        ];
    }

    public function __construct(private TargetedAdService $targetedAds, private BangladeshAdBudget $bangladesh)
    {
    }

    public function create(Ad $ad, Request $request, string $lane = 'relevance', array $reasons = []): AdDelivery
    {
        $viewerKey = $this->targetedAds->fingerprint($request, $request->user());
        $placement = $this->placement($request);
        $assignment = app(CampaignExperiments::class)->assignment($ad, $placement, $viewerKey, $request);
        $variant = isset($assignment['campaign_variant_id']) ? CampaignCreativeVariant::find($assignment['campaign_variant_id']) : null;
        $asset = $this->selectAsset($ad, $placement, $viewerKey, $variant, $assignment['experiment_arm'] ?? null);
        $ad->setRelation('deliveryAsset', $asset);
        $ad->setRelation('deliveryVariant', ($assignment['experiment_arm'] ?? null) === 'B' ? $variant : null);

        return AdDelivery::query()->create([
            'delivery_id' => (string) Str::uuid(),
            'ad_id' => $ad->id,
            'user_id' => $request->user()?->id,
            'viewer_key' => $viewerKey,
            'placement' => $placement,
            'selection_lane' => $lane,
            'model_version' => (string) ($ad->selection_model_version ?: 'rules-v1'),
            'reason_codes' => $reasons,
            'served_at' => now(),
            'creative_asset_id' => $asset?->id,
            'approved_creative_version' => $ad->approvedCreativeVersion(),
            ...(AdDeliveryDiagnostics::enabled() ? AdDeliveryDiagnostics::dimensions($request) : []),
            ...$assignment,
            ...(config('campaign_delivery.enabled') ? ['selection_request_id'=>$request->attributes->get('campaign_slot_id'),'traffic_class' => !$request->user() ? 'unknown' : ($request->user()->is_feed_test_account ? 'qa' : ((int)$ad->user_id === (int)$request->user()->id ? 'advertiser_preview' : 'real'))] : []),
        ]);
    }

    private function selectAsset(Ad $ad, string $placement, string $viewerKey, ?CampaignCreativeVariant $variant, ?string $arm): ?\App\Models\Media
    {
        if (! $ad->rotatesPlacementCreative($placement)) {
            return $ad->mediaForPlacement($placement)->first();
        }

        $candidates = $ad->placementMedia($placement);
        if ($candidates->isEmpty()) return null;
        if ($variant?->creative_asset_id && $candidates->contains('id', $variant->creative_asset_id)) {
            return $arm === 'B' ? $candidates->firstWhere('id', $variant->creative_asset_id) : $candidates->first();
        }
        $seed = hash('sha256', implode('|', [$viewerKey, $ad->id, $placement, now()->format('Y-m-d-H')]));

        return $candidates[hexdec(substr($seed, 0, 7)) % $candidates->count()];
    }

    public function markViewable(AdDelivery $delivery, Request $request): AdDelivery
    {
        $ratio = (float) $request->input('visible_ratio', 0);
        $seconds = (float) $request->input('visible_seconds', 0);

        return DB::transaction(function() use ($delivery, $request, $ratio, $seconds) {
            $delivery = AdDelivery::query()->whereKey($delivery->id)->lockForUpdate()->firstOrFail();
            $viewerKey = $this->targetedAds->fingerprint($request, $request->user());
            abort_unless(hash_equals($delivery->viewer_key, $viewerKey), 404);
            abort_unless($delivery->user_id === $request->user()?->id, 404);
            $request->query->set('placement', $delivery->placement);

            if (config('campaign_delivery.enabled') && $delivery->traffic_class !== 'real') return $delivery;
            if($delivery->viewable_at) {
                return $delivery;
            }

            $ad = Ad::query()->whereKey($delivery->ad_id)->lockForUpdate()->with([
                'media', 'reelsMedia', 'sourcePost.media', 'user',
            ])->firstOrFail();

            abort_unless($this->isEligibleNow($ad, $delivery->placement), 404);
            abort_unless($this->viewerEligible($ad, $request, $delivery->placement, $this->usesRelevance($delivery)), 404);
            abort_if($delivery->approved_creative_version && $delivery->approved_creative_version !== $ad->approvedCreativeVersion(), 409,
                'A newer creative has been approved.');
            $bangladesh = $ad->billing_policy_version === BangladeshAdBudget::VERSION;
            $fixedView = FixedViewCampaignBudget::applies($ad);
            $fixed = $bangladesh || $fixedView;
            $rotation = $ad->rotatesPlacementCreative($delivery->placement);
            $items = $ad->mediaForPlacement($delivery->placement);
            $media = $items->firstWhere('id', $delivery->creative_asset_id);
            $activeAssetId = $request->input('visible_creative_asset_id');
            if ($activeAssetId !== null) {
                abort_unless(filter_var($activeAssetId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
                    && (! $rotation || (int) $activeAssetId === (int) $delivery->creative_asset_id), 422);
                $media = $items->firstWhere('id', (int) $activeAssetId);
                abort_unless($media, 422, 'This creative is unavailable for the delivery.');
            }
            $isVideo = $activeAssetId !== null || $rotation || $fixed
                ? ($media ? $media->type->isVideo() : $ad->type === 'video')
                : $request->boolean('is_video');
            if ($rotation && $delivery->placement === 'sidebar' && $activeAssetId === null) $isVideo = false;
            $isVideo = $isVideo && ! in_array($delivery->placement, CampaignListingDestination::PLACEMENTS, true);
            $threshold = $isVideo ? self::VIDEO_VIEWABLE_SECONDS : self::IMAGE_VIEWABLE_SECONDS;
            $eligibleView = $ratio >= self::VIEWABLE_RATIO && $ratio <= 1 && $seconds >= $threshold;
            if ($bangladesh) {
                abort_unless($this->bangladesh->isBangladesh($request), 404);
            }
            if ($fixed) {
                $elapsed = $delivery->served_at->diffInMilliseconds(now(), false);
                $eligibleView = $eligibleView && $elapsed >= $threshold * 1000
                    && $elapsed <= 30 * 60 * 1000 && $seconds * 1000 <= $elapsed + 250;
            }
            abort_unless($eligibleView, 422, 'The ad has not met the viewability threshold.');
            abort_unless($this->targetedAds->withinViewCaps($ad, $viewerKey), 409, 'The viewer frequency cap was reached.');
            $beforeCharge = BangladeshAdBudget::cents($ad->spent_budget);
            $allocation = data_get($ad->funding_metadata, 'allocation_id');
            if ($bangladesh) abort_unless($this->bangladesh->charge($ad), 409);
            if ($fixedView) {
                $budget = app(FixedViewCampaignBudget::class);
                if (! FixedViewCampaignBudget::billsViews($ad)) {
                    $at = now();
                    $daily = (int) ($budget->dailySpend([$ad], $at)[$ad->id] ?? 0);
                    abort_if($budget->blockReason($ad, $daily, $at, 'click') !== null, 409);
                } else {
                    abort_unless($budget->charge($ad, 'view') > 0, 409);
                }
                $ad->update(['views_count' => $ad->views_count + 1, 'last_show_at' => now()]);
            }
            $delivery->viewable_at = now();
            $delivery->save();

            $this->targetedAds->recordImpression($ad, $request);
            $charged = $fixed || (new AdShowAction($ad))->execute();
            if ($charged) {
                $delivery->update(['charged_cents' => max(0, BangladeshAdBudget::cents($ad->spent_budget) - $beforeCharge)]);
            }
            AdEvent::query()->firstOrCreate([
                'delivery_id' => $delivery->delivery_id,
                'event_type' => AdEventType::IMPRESSION->value,
            ], [
                'ad_id' => $ad->id,
                'campaign_id' => $ad->id,
                'user_id' => $request->user()?->id,
                'placement' => $delivery->placement,
                'device' => $request->userAgent() && preg_match('/mobile|android|iphone|ipad/i', $request->userAgent()) ? 'mobile' : 'desktop',
                'selection_lane' => $delivery->selection_lane,
                'model_version' => $delivery->model_version,
            ]);
            if ($delivery->charged_cents > 0) {
                $billableEvent = AdEvent::query()->create([
                    'ad_id' => $ad->id,
                    'campaign_id' => $ad->id,
                    'user_id' => $request->user()?->id,
                    'delivery_id' => $delivery->delivery_id,
                    'event_type' => AdEventType::BILLABLE_IMPRESSION->value,
                    ...($fixedView ? [
                        'charged_cents' => $delivery->charged_cents,
                        'billing_allocation_id' => $allocation,
                    ] : []),
                    'placement' => $delivery->placement,
                    'device' => $request->userAgent() && preg_match('/mobile|android|iphone|ipad/i', $request->userAgent()) ? 'mobile' : 'desktop',
                    'selection_lane' => $delivery->selection_lane,
                    'model_version' => $delivery->model_version,
                ]);
                if ($fixedView) {
                    app(AdChargeReceiptService::class)->record(
                        $ad,
                        $delivery->delivery_id,
                        AdEventType::BILLABLE_IMPRESSION->value,
                        (int) $delivery->charged_cents,
                        $allocation,
                        $billableEvent->id,
                        $delivery->approved_creative_version,
                        $delivery,
                    );
                }
            }

            $chargedCents = (int) $delivery->charged_cents;
            DB::afterCommit(function () use ($request, $delivery, $ad, $chargedCents) {
                $metrics = ['model' => $delivery->model_version,
                    'relevance_arm' => $delivery->relevance_arm ?? 'off',
                    'delivery_client' => $delivery->delivery_client,
                    'account_cohort' => $delivery->account_cohort];
                AdDeliveryDiagnostics::record($request, $delivery->placement, 'qualified', $ad->id, $metrics);
                if ($chargedCents > 0) {
                    AdDeliveryDiagnostics::record($request, $delivery->placement, 'charged', $ad->id, $metrics + ['cents' => $chargedCents, 'event' => 'view']);
                }
            });

            return $delivery->refresh();
        }, 3);
    }

    public function attach(Ad $ad, Request $request): ?AdDelivery
    {
        $fixed = FixedViewCampaignBudget::applies($ad);
        $relevance = in_array($ad->selection_model_version,[CampaignRelevanceRanker::VERSION,'goal-relevance-v4'],true);
        $policyEnabled = app(\App\Services\Timeline\FeedPolicy::class)->enabled($request->user());
        if (! $fixed && ! $relevance && !$policyEnabled) return $this->attachEligible($ad, $request);

        return DB::transaction(function () use ($ad, $request, $fixed, $relevance, $policyEnabled) {
            $current = Ad::query()->lockForUpdate()->find($ad->id);
            $placement = $this->placement($request);
            if (! $current || ! $this->isEligibleNow($current, $placement)
                || $current->approvedCreativeVersion() !== $ad->approvedCreativeVersion()
                || ! $this->viewerEligible($current, $request, $placement, $relevance)) {
                AdDeliveryDiagnostics::record($request, $placement, 'attach_rejected', $ad->id, ['reason' => 'eligibility_changed']);
                return null;
            }
            $viewerKey = $this->targetedAds->fingerprint($request, $request->user());
            if (($relevance || $policyEnabled) && AdDelivery::query()->where('ad_id', $current->id)->where('viewer_key', $viewerKey)
                ->where('served_at', '>', now()->subMinutes(30))->exists()) {
                AdDeliveryDiagnostics::record($request, $placement, 'attach_rejected', $ad->id, ['reason' => 'cooldown']);
                return null;
            }
            $budget = app(FixedViewCampaignBudget::class);
            $now = now();
            $spend = $fixed ? $budget->dailySpend([$current], $now) : [];
            $reason = $fixed ? $budget->blockReason($current, (int) ($spend[$ad->id] ?? 0), $now) : null;
            if ($relevance && $current->billing_policy_version === BangladeshAdBudget::VERSION
                && (! $this->bangladesh->isBangladesh($request)
                    || ! $this->bangladesh->canCharge($current, $this->bangladesh->spentToday($current), $now))) {
                $reason = 'budget_or_country';
            }
            if ($reason || ! $this->targetedAds->withinViewCaps($current, $viewerKey)) {
                AdDeliveryDiagnostics::record($request, $placement, 'attach_rejected', $ad->id, ['reason' => $reason ?? 'frequency_cap']);
                return null;
            }

            return $this->attachEligible($ad, $request);
        }, 3);
    }

    private function attachEligible(Ad $ad, Request $request): AdDelivery
    {
        $delivery = $this->create(
            $ad,
            $request,
            (string) ($ad->selection_lane ?: 'relevance'),
            (array) ($ad->selection_reasons ?: []),
        );
        $ad->setAttribute('delivery_id', $delivery->delivery_id);
        DB::afterCommit(fn () => AdDeliveryDiagnostics::record($request, $delivery->placement, 'served', $ad->id));
        return $delivery;
    }

    public function chargeCta(Ad $ad, ?AdDelivery $delivery, Request $request): int
    {
        if (config('campaign_delivery.enabled') && $delivery?->traffic_class !== 'real') return 0;
        if (! $delivery?->viewable_at || $delivery->served_at->lt(now()->subMinutes(30))
            || (int) $ad->user_id === (int) $request->user()?->id
            || ! hash_equals($ad->approvedCreativeVersion(), (string) $delivery->approved_creative_version)
            || ! $this->isEligibleNow($ad, $delivery->placement)
            || ! $this->viewerEligible($ad, $request, $delivery->placement, $this->usesRelevance($delivery))) {
            return 0;
        }

        return app(FixedViewCampaignBudget::class)->charge($ad, 'click');
    }

    private function usesRelevance(AdDelivery $delivery): bool
    {
        return in_array($delivery->model_version,[CampaignRelevanceRanker::VERSION,'goal-relevance-v4'],true);
    }

    private function viewerEligible(Ad $ad, Request $request, string $placement, bool $relevance): bool
    {
        $user = $request->user();
        if (! app(CampaignAudience::class)->matches($ad, $user, $placement, $request, $relevance)) return false;
        if ((! $relevance && !config('campaign_delivery.enabled')) || ! $user) return true;
        if ((int) $ad->user_id === (int) $user->id || DB::table('ad_viewer_suppressions')
            ->where('ad_id', $ad->id)->where('user_id', $user->id)->exists()) return false;

        return ! Block::query()->where(fn ($query) => $query->where('blocker_id', $user->id)->where('blocked_id', $ad->user_id))
            ->orWhere(fn ($query) => $query->where('blocker_id', $ad->user_id)->where('blocked_id', $user->id))->exists();
    }

    public function eventDelivery(Ad $ad, Request $request, bool $lock = false): ?AdDelivery
    {
        $deliveryId = $request->string('delivery_id')->toString();

        if($deliveryId === '') {
            return null;
        }

        $delivery = AdDelivery::query()->where('delivery_id', $deliveryId)->where('ad_id', $ad->id)
            ->when($lock, fn ($query) => $query->lockForUpdate())->firstOrFail();
        abort_unless($delivery->viewer_key === $this->targetedAds->fingerprint($request, $request->user()), 404);

        return $delivery;
    }

    public function applyEvent(AdDelivery $delivery, Request $request, string $eventType): void
    {
        $now = now();
        if($eventType === AdEventType::CTA_CLICK->value && ! $delivery->cta_clicked_at) {
            $delivery->cta_clicked_at = $now;
        } elseif(in_array($eventType, [AdEventType::HIDE->value, AdEventType::REPORT->value], true) && ! $delivery->negative_feedback_at) {
            $delivery->negative_feedback_at = $now;
        } elseif($eventType === AdEventType::CONVERSION->value && ! $delivery->converted_at) {
            $delivery->converted_at = $now;
        } elseif($eventType === AdEventType::VIDEO_WATCH->value) {
            $delivery->watch_time_seconds = (float) $delivery->watch_time_seconds + max(0, min(60, (float) $request->input('watch_time_seconds', 0)));
            $delivery->completion_rate = max((float) $delivery->completion_rate, min(1, max(0, (float) $request->input('completion_rate', 0))));
        }

        $delivery->save();
    }

    public function isEligibleNow(Ad $ad, string $placement): bool
    {
        if ($ad->campaign_status !== CampaignStatus::ACTIVE
            || data_get($ad->funding_metadata, 'settled_at')) {
            return false;
        }
        if($ad->start_at?->isFuture() || $ad->end_at?->lte(now())) {
            return false;
        }
        if (! CampaignDeliverySchedule::allows($ad)) return false;
        if((float) $ad->spent_budget >= (float) $ad->total_budget) {
            return false;
        }
        if ($placement === 'marketplace_detail'
            && ($ad->status !== \App\Enums\Ad\AdStatus::PUBLISHED
                || $ad->approval !== \App\Enums\Ad\AdApproval::APPROVED)) {
            return false;
        }
        return in_array($placement, self::placements(), true)
            && (empty($ad->placement_flags) ? $placement === 'sidebar' : in_array($placement, $ad->placement_flags, true))
            && $ad->isSourceAvailableForPlacement($placement);
    }

    private function placement(Request $request): string
    {
        return in_array($request->query('placement'), self::placements(), true)
            ? $request->query('placement')
            : 'sidebar';
    }
}
