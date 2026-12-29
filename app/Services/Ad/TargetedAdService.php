<?php

namespace App\Services\Ad;

use App\Models\Ad;
use App\Models\Product;
use App\Models\AdDelivery;
use App\Models\AdEvent;
use App\Models\AdImpression;
use App\Models\Block;
use App\Models\User;
use App\Models\Wallet;
use App\Enums\Ad\AdEventType;
use App\Enums\Ad\AdApproval;
use App\Enums\Ad\CampaignStatus;
use App\Services\Timeline\TopicExtractionService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TargetedAdService
{
    // Keep each database round trip small enough that a slow campaign lookup
    // cannot hold an organic feed request on a large OFFSET scan.
    private const CANDIDATE_SCAN_BATCH_SIZE = 100;
    private const CANDIDATE_SCAN_LIMIT = 2000;
    private const ELIGIBLE_CANDIDATE_LIMIT = 200;

    public function __construct(
        private TopicExtractionService $topicExtractionService,
        private UserAdInterestService $interests,
        private AdTopicPolicy $topicPolicy,
        private BangladeshAdBudget $bangladesh,
    ) {}

    public function selectForRequest(Request $request, array $excludedAdIds = [], bool $contextOnly = false): ?Ad
    {
        $viewer = $request->user() ?: auth()->user();
        $placement = $this->placement($request);
        $mode = CampaignRelevanceRanker::mode($viewer, $placement);
        $request->attributes->set('ad_relevance_arm', $mode);
        $request->attributes->set('campaign_slot_id',(string) \Illuminate\Support\Str::uuid());
        AdDeliveryDiagnostics::record($request, $placement, 'slot_requested');
        $started = hrtime(true);
        $winner = $this->selectCandidate($request, $mode === 'pilot', $excludedAdIds, $contextOnly);
        $selectionMs = (hrtime(true) - $started) / 1e6;
        $policyEnabled = config('campaign_delivery.enabled') || app(\App\Services\Timeline\FeedPolicy::class)->enabled($viewer);
        if (($mode === 'pilot' || app(\App\Services\Timeline\FeedPolicy::class)->enabled($viewer)) && $selectionMs >= config('feed.ad_selection_budget_ms', 100)) {
            AdDeliveryDiagnostics::record($request, $placement, 'deadline', null, ['selection_ms' => round($selectionMs, 2)]);
            return null;
        }
        AdDeliveryDiagnostics::record($request, $placement, $winner ? 'selected' : 'empty',
            $winner?->id, ['selection_ms' => round($selectionMs, 2)]);
        if ($mode === 'shadow' && (!$policyEnabled || config('campaign_delivery.enabled'))) {
            $started = hrtime(true);
            try {
                $request->attributes->set('campaign_shadow_comparison',true);
                $challenger = $this->selectCandidate($request, true, $excludedAdIds, $contextOnly);
                AdDeliveryDiagnostics::record($request, $placement, 'shadow', $challenger?->id, [
                    'winner_changed' => $winner?->id !== $challenger?->id,
                    'selection_ms' => round((hrtime(true) - $started) / 1e6, 2),
                ]);
            } catch (\Throwable $error) {
                report($error);
            } finally { $request->attributes->remove('campaign_shadow_comparison'); }
        }

        return $winner;
    }

    private function selectCandidate(Request $request, bool $relevance, array $excludedAdIds = [], bool $contextOnly = false): ?Ad
    {
        $started = hrtime(true);
        $user = $request->user() ?: auth()->user();
        $viewerKey = $this->fingerprint($request, $user);
        $placement = $this->placement($request);
        $policyEnabled = config('campaign_delivery.enabled') || app(\App\Services\Timeline\FeedPolicy::class)->enabled($user);
        $sponsoredAdId = $request->integer('sponsored_ad_id');
        $prevAdId = $request->integer('prev_ad_id');
        $inBangladesh = config('ads.bangladesh.delivery_enabled') && $this->bangladesh->isBangladesh($request);
        $ranker = app(CampaignRelevanceRanker::class);
        $profile = $relevance ? app(AdRelevanceSignals::class)->profile($user) : ['search' => [], 'interest' => []];
        $context = collect((array) ($relevance ? $request->attributes->get('ad_context_topics', []) : $request->input('context_topics', [])))
            ->filter(fn ($topic) => is_string($topic))->take(12)
            ->flatMap(function (string $topic) use ($relevance) {
                if ($relevance) return AdRelevanceSignals::topics(mb_substr($topic, 0, 160));
                if (! config('ads.campaign_topic_matching')) return [$this->topicPolicy->normalizeAllowed($topic)];
                return AdInterestCatalog::matchText(mb_substr($topic, 0, 160));
            })->filter()->unique()->values()->all();

        $candidateQuery = Ad::query()->where('campaign_status', CampaignStatus::ACTIVE)
            ->when($placement === 'marketplace_detail', fn ($query) => $query
                ->where('status', \App\Enums\Ad\AdStatus::PUBLISHED)
                ->where('approval', AdApproval::APPROVED))
            ->when($excludedAdIds !== [], fn ($query) => $query->whereNotIn('ads.id', $excludedAdIds))
            ->when(! $relevance, fn ($query) => $query->withCount([
                'events as completed_views' => fn ($query) => $query->where('event_type', AdEventType::COMPLETED_VIEW->value),
                'events as negative_feedback' => fn ($query) => $query->whereIn('event_type', [AdEventType::HIDE->value, AdEventType::REPORT->value]),
            ]))
            ->when($sponsoredAdId > 0, fn($q) => $q->whereKey($sponsoredAdId))
            ->when($prevAdId > 0, fn($q) => $q->whereKeyNot($prevAdId))
            ->when(! config('ads.campaign_fixed_view_enabled'), fn ($q) => $q->where(fn ($policy) => $policy
                ->whereNull('billing_policy_version')->orWhereNotIn('billing_policy_version', FixedViewCampaignBudget::VERSIONS)))
            ->when(! $inBangladesh, fn ($q) => $q->where(fn ($policy) => $policy->whereNull('billing_policy_version')
                ->orWhere('billing_policy_version', '!=', BangladeshAdBudget::VERSION)))
            ->whereColumn('spent_budget', '<', 'total_budget')
            ->where(fn ($query) => $query->whereNull('start_at')->orWhere('start_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('end_at')->orWhere('end_at', '>', now()))
            ->where(fn ($query) => $query->whereJsonContains('placement_flags', $placement)
                ->when($placement === 'sidebar', fn ($default) => $default->orWhereNull('placement_flags')
                    ->orWhereJsonLength('placement_flags', 0)))
            ->orderBy('last_show_at')->orderBy('id');
        if (($relevance || config('campaign_delivery.enabled')) && $user) {
            $candidateQuery->where('user_id', '!=', $user->id)->where('approval', AdApproval::APPROVED)
                ->whereNotIn('user_id', Block::query()->select('blocked_id')->where('blocker_id', $user->id))
                ->whereNotIn('user_id', Block::query()->select('blocker_id')->where('blocked_id', $user->id))
                ->whereNotIn('ads.id', DB::table('ad_viewer_suppressions')->select('ad_id')->where('user_id', $user->id));
        }
        $rollout = hexdec(substr(hash('sha256', $viewerKey.'|campaign-ranking-rollout'), 0, 7)) % 100;
        $pilot = $user && app()->environment('staging', 'testing')
            && in_array((string) $user->id, array_map('strval', config('ads.campaign_ranking_pilot_users', [])), true);
        $rankV2 = $pilot && config('ads.campaign_ranking_v2') && $rollout < min(10, max(0, config('ads.campaign_ranking_v2_percent')));
        $shadow = $pilot && config('ads.campaign_ranking_shadow');
        $budgetTime = now();
        $fixedView = app(FixedViewCampaignBudget::class);
        $personalized = $placement !== 'jobs' && $this->interests->isEnabled($user);
        $audience = app(CampaignAudience::class);
        $ads = collect();
        $dailySpend = [];
        $fixedSpend = [];
        $budgetBlocked = $frequencyBlocked = $scheduleBlocked = $creativeBlocked = $audienceBlocked = 0;

        $pools = [[$candidateQuery, self::ELIGIBLE_CANDIDATE_LIMIT]];
        if ($relevance && ! $sponsoredAdId) {
            $topics = array_keys(array_filter($profile['search'], fn ($score) => $score > 0)
                + array_filter($profile['interest'], fn ($score) => $score > 0));
            $pools = [];
            foreach ([[$topics, 90], [$context, 60]] as [$wanted, $limit]) {
                if (! $wanted) continue;
                $pools[] = [(clone $candidateQuery)->whereIn('ads.id', DB::table('ad_relevance_topics')
                    ->select('ad_id')->whereIn('topic', $wanted)), $limit];
            }
            $pools[] = [$candidateQuery, self::ELIGIBLE_CANDIDATE_LIMIT];
        }
        foreach ($pools as [$pool, $limit]) {
            $scanned = 0;
            $lastShowAt = null;
            $lastAdId = 0;
            $eligibleLimit = min(self::ELIGIBLE_CANDIDATE_LIMIT, $ads->count() + $limit);
            // Continue within each pool so an ineligible early page cannot hide
            // later campaigns. Keyset pagination avoids a growing SQL OFFSET.
            while ($scanned < self::CANDIDATE_SCAN_LIMIT && $ads->count() < $eligibleLimit) {
                if ((CampaignRelevanceRanker::mode($user,$placement) === 'pilot' || app(\App\Services\Timeline\FeedPolicy::class)->enabled($user)) && (hrtime(true) - $started) / 1e6 >= config('feed.ad_selection_budget_ms', 100)) {
                    AdDeliveryDiagnostics::record($request, $placement, 'deadline');
                    return null;
                }
                $pageSize = min(self::CANDIDATE_SCAN_BATCH_SIZE, self::CANDIDATE_SCAN_LIMIT - $scanned);
                $pageQuery = clone $pool;
                if($lastAdId > 0) {
                    $pageQuery->where(function (Builder $after) use ($lastShowAt, $lastAdId) {
                        if($lastShowAt === null) {
                            $after->where(function (Builder $nulls) use ($lastAdId) {
                                $nulls->whereNull('last_show_at')->where('id', '>', $lastAdId);
                            })->orWhereNotNull('last_show_at');
                            return;
                        }
                        $after->where('last_show_at', '>', $lastShowAt)
                            ->orWhere(fn (Builder $sameTime) => $sameTime
                                ->where('last_show_at', '=', $lastShowAt)->where('id', '>', $lastAdId));
                    });
                }
                $page = $pageQuery->limit($pageSize)->get();
                if ($page->isEmpty()) break;
                $candidateCount = $page->count();
                $scanned += $candidateCount;
                $lastAd = $page->last();
                $lastShowAt = $lastAd?->last_show_at;
                $lastAdId = (int) ($lastAd?->id ?? 0);

                $fixedIds = $page->where('billing_policy_version', BangladeshAdBudget::VERSION)->modelKeys();
                $pageDailySpend = $fixedIds && $inBangladesh ? DB::table('ad_daily_spend')
                    ->where('day', $this->bangladesh->today($budgetTime))->whereIn('ad_id', $fixedIds)
                    ->pluck('spent_cents', 'ad_id')->all() : [];
                $dailySpend += $pageDailySpend;
                $beforeBudget = $page->count();
                $page = $page->filter(fn (Ad $ad) => $ad->billing_policy_version !== BangladeshAdBudget::VERSION
                    || $this->bangladesh->canCharge($ad, (int) ($pageDailySpend[$ad->id] ?? 0), $budgetTime));

                $pageFixedSpend = $fixedView->dailySpend($page->filter(FixedViewCampaignBudget::applies(...)), $budgetTime);
                $fixedSpend += $pageFixedSpend;
                $underReview = Wallet::query()->whereIn('user_id', $page->pluck('user_id')->unique())
                    ->where(fn ($query) => $query->where('payment_review_required', true)->orWhere('payment_hold_cents', '>', 0))
                    ->pluck('user_id')->flip();
                $page = $page->filter(fn (Ad $ad) => ! FixedViewCampaignBudget::applies($ad)
                    || $fixedView->blockReason($ad, (int) ($pageFixedSpend[$ad->id] ?? 0), $budgetTime,
                        walletUnderReview: $underReview->has($ad->user_id)) === null);
                $budgetBlocked += $beforeBudget - $page->count();

                $fixedFrequency = $this->filterFrequency($page->filter(FixedViewCampaignBudget::applies(...)), $viewerKey);
                $legacyAds = $page->reject(FixedViewCampaignBudget::applies(...));
                $legacyFrequency = $this->filterFrequency($legacyAds, $viewerKey, $personalized);
                $eligibleIds = $fixedFrequency->merge($legacyFrequency)->modelKeys();
                $beforeFrequency = $page->count();
                $page = $page->whereIn('id', $eligibleIds);
                if ($relevance || $policyEnabled) {
                    $cooling = AdDelivery::query()->whereIn('ad_id', $eligibleIds)->where('viewer_key', $viewerKey)
                        ->where('served_at', '>', now()->subMinutes((int) config('feed.ad_served_cooldown_minutes', 30)))->distinct()->pluck('ad_id');
                    $page = $page->whereNotIn('id', $cooling);
                }
                $frequencyBlocked += $beforeFrequency - $page->count();
                $page->load([
                    'media:id,mediaable_type,mediaable_id,type,status,metadata',
                    'reelsMedia:id,type,status',
                    'sourcePost:id,type,status',
                    'sourcePost.media:id,mediaable_type,mediaable_id,type,status,order',
                    'promotedProduct:id,user_id,status,approval,stock_quantity,title,description,address,country_code,city,division_code,district_code,upazila_code,area,area_normalized,postal_code,category_id',
                    'promotedProduct.category:id,localization',
                    'promotedProduct.media:id,mediaable_type,mediaable_id,status',
                ]);
                $beforeSchedule = $page->count();
                $page = $page->filter(fn (Ad $ad) => $this->eligibleSlot($ad, $placement));
                $scheduleBlocked += $beforeSchedule - $page->count();
                $beforeCreative = $page->count();
                $page = $page->filter(fn (Ad $ad) => $ad->isSourceAvailableForPlacement($placement));
                if ($placement === 'marketplace' && $this->hasMarketplaceProductFilter($request)) {
                    $beforeLocation = $page->count();
                    $page = $page->filter(fn (Ad $ad) => $this->marketplaceProductMatches($ad, $request));
                    $audienceBlocked += $beforeLocation - $page->count();
                }
                if ($contextOnly && $placement === 'marketplace_detail') {
                    $page = $page->filter(fn (Ad $ad) => $this->matchesCampaignContext($ad, $context));
                }
                $creativeBlocked += $beforeCreative - $page->count();
                if ($relevance) {
                    $beforeBudget = $page->count();
                    $page = $page->reject(fn (Ad $ad) => data_get($ad->funding_metadata, 'settled_at'));
                    $budgetBlocked += $beforeBudget - $page->count();
                }
                $beforeAudience = $page->count();
                $page = $page->filter(fn (Ad $ad) => $audience->matches($ad, $user, $placement, $request, $relevance));
                $audienceBlocked += $beforeAudience - $page->count();
                $ads = $ads->merge($page)->unique('id')->take($eligibleLimit);

                if ($candidateCount < $pageSize) break;
            }
        }

        AdDeliveryDiagnostics::record($request, $placement, 'candidates', data: [
            'goals' => $ads->pluck('objective')->unique()->values()->all(), 'eligible' => $ads->count(), 'budget_blocked' => $budgetBlocked, 'frequency_blocked' => $frequencyBlocked,
            'schedule_blocked' => $scheduleBlocked, 'creative_unavailable' => $creativeBlocked,
            'audience_blocked' => $audienceBlocked,
            'challenger' => $relevance,
        ]);
        if($ads->isEmpty()) return null;
        if ((CampaignRelevanceRanker::mode($user,$placement) === 'pilot' || app(\App\Services\Timeline\FeedPolicy::class)->enabled($user)) && (hrtime(true) - $started) / 1e6 >= config('feed.ad_selection_budget_ms', 100)) return null;

        $spend = $fixedSpend + $dailySpend;
        if ($relevance) {
            $winner = $ranker->rank($ads, $profile, $context, $this->recentResults($ads->pluck('id')->all(), $placement, true),
                $spend, $viewerKey, $placement, $sponsoredAdId > 0);
            $winner->setAttribute('selection_model_version', CampaignRelevanceRanker::version());
            return $this->loadWinner($winner);
        }
        $bucket = $rankV2 ? 'campaign-ranking-v2' : now()->format('Y-m-d-H');
        $hash = hexdec(substr(hash('sha256', $viewerKey . '|' . $bucket), 0, 7)) % 100;
        $rankingEnabled = (bool) config('ads.personalization.ranking_enabled', false);
        $holdout = ! $rankingEnabled || $hash < (int) config('ads.personalization.holdout_percent', 10);
        $laneHash = hexdec(substr(hash('sha256', $viewerKey . '|' . now()->format('Y-m-d-H-i')), 0, 7)) % 100;
        $lane = $holdout ? 'control' : ($laneHash < 80 ? 'relevance' : ($laneHash < 95 ? 'contextual' : 'exploration'));
        if (! $personalized) $lane = 'contextual';
        $userScores = $user && ! $holdout && $lane === 'relevance' ? $this->interests->scores($user) : [];

        $ranked = $ads->map(function(Ad $ad) use ($userScores, $context, $lane, $holdout, $spend) {
            $score = $this->scoreAd($ad, $userScores, $context, $holdout, (int) ($spend[$ad->id] ?? 0));
            $ad->setAttribute('selection_lane', $lane);
            $ad->setAttribute('selection_reasons', $this->reasonCodes($ad, $userScores, $context));
            return [$ad, $score];
        });

        if($lane === 'contextual' && $context) {
            $contextual = $ranked->filter(fn($row) => count(array_intersect($context, $this->targetTopics($row[0]))) > 0);
            if($contextual->isNotEmpty()) $ranked = $contextual;
        }

        $base = $ranked->sortByDesc(fn ($row) => $row[1])->values();
        $winner = $lane === 'exploration' ? $ranked->values()->random()[0] : $base->first()[0];
        $model = $holdout ? 'control-v1' : 'rules-v1';
        if (($shadow || $rankV2) && $lane !== 'exploration') {
            $shortlist = $base->take(50);
            $recent = $this->recentResults($shortlist->map(fn ($row) => $row[0]->id)->all(), $placement);
            $challenger = $shortlist->sortByDesc(fn ($row) => $row[1] + $this->resultScore($row[0], $recent[$row[0]->id] ?? []))->first()[0];
            if ($rankV2) {
                $winner = $challenger;
                $model = 'rules-v2';
            }
            logger()->info('Campaign ranking pilot', [
                'placement' => $placement, 'eligible' => $ranked->count(), 'shortlist' => $shortlist->count(),
                'winner_changed' => $base->first()[0]->id !== $challenger->id, 'model' => $model,
                'selection_ms' => round((hrtime(true) - $started) / 1e6, 2),
            ]);
        }
        $winner->setAttribute('selection_model_version', $model);

        return $this->loadWinner($winner);
    }

    private function loadWinner(Ad $winner): Ad
    {
        return $winner->load([
            'user', 'media', 'reelsMedia', 'sourcePost' => fn ($query) => $query->timelineFormatPosts(), 'promotedProduct.media',
        ]);
    }

    private function recentResults(array $ids, string $placement, bool $qualifiedOnly = false): array
    {
        $counts = AdEvent::query()->whereIntegerInRaw('ad_id', $ids)->when(!config('campaign_delivery.enabled'), fn($q)=>$q->where('placement', $placement))
            ->when(config('campaign_delivery.enabled'), fn($q)=>$q->whereIn('delivery_id', AdDelivery::where('traffic_class','real')->whereNotNull('viewable_at')->select('delivery_id')))
            ->where('created_at', '>=', now()->subDays(14))
            ->when($qualifiedOnly, fn ($query) => $query->whereIn('delivery_id', AdDelivery::query()
                ->select('delivery_id')->whereNotNull('viewable_at')->whereIn('ad_id', $ids))
                ->where(fn ($event) => $event->where('event_type', '!=', AdEventType::CTA_CLICK->value)
                    ->orWhere('verified_cta', true)))
            ->whereIn('event_type', AdEventType::values(
                AdEventType::IMPRESSION, AdEventType::CTA_CLICK, AdEventType::COMPLETED_VIEW,
                AdEventType::LANDING_VISIT, AdEventType::HIDE, AdEventType::REPORT, AdEventType::LEAD,
            ))
            ->selectRaw('ad_id, event_type, COUNT(DISTINCT delivery_id) as total')
            ->groupBy('ad_id', 'event_type')->get()->groupBy('ad_id')
            ->map(fn ($events) => $events->pluck('total', 'event_type')->all())->all();
        $messages = DB::table('ad_messenger_attributions')->whereIntegerInRaw('ad_messenger_attributions.ad_id', $ids)
            ->join('messages', 'messages.id', '=', 'ad_messenger_attributions.first_message_id')
            ->join('ad_deliveries', 'ad_deliveries.delivery_id', '=', 'ad_messenger_attributions.delivery_id')
            ->when(!config('campaign_delivery.enabled'),fn($q)=>$q->where('ad_deliveries.placement',$placement))->when(config('campaign_delivery.enabled'),fn($q)=>$q->where('ad_deliveries.traffic_class','real'))
            ->when($qualifiedOnly, fn ($query) => $query->whereNotNull('ad_deliveries.viewable_at'))
            ->where('messages.created_at', '>=', now()->subDays(14))
            ->selectRaw('ad_messenger_attributions.ad_id, COUNT(*) as total')
            ->groupBy('ad_messenger_attributions.ad_id')->pluck('total', 'ad_id');
        foreach ($messages as $id => $total) $counts[$id]['first_message'] = (int) $total;
        $reach = AdDelivery::query()->whereIntegerInRaw('ad_id', $ids)->when(!config('campaign_delivery.enabled'),fn($q)=>$q->where('placement',$placement))->when(config('campaign_delivery.enabled'),fn($q)=>$q->where('traffic_class','real'))
            ->where('viewable_at', '>=', now()->subDays(14))
            ->selectRaw('ad_id, COUNT(DISTINCT viewer_key) as reach')->groupBy('ad_id')->pluck('reach', 'ad_id');
        foreach ($reach as $id => $total) $counts[$id]['reach'] = (int) $total;

        if (config('campaign_delivery.enabled')) {
            $engaged = app(CampaignGoalMetrics::class)->engaged($ids, now()->subDays(14));
            foreach ($engaged as $id => $count) $counts[$id]['engaged_viewers'] = $count;
        }
        return $counts;
    }

    private function resultScore(Ad $ad, array $counts): float
    {
        $views = (int) ($counts[AdEventType::IMPRESSION->value] ?? 0);
        $results = CampaignOutcome::count($ad, [
            'reach' => $counts['reach'] ?? 0,
            'clicks' => $counts[AdEventType::CTA_CLICK->value] ?? 0,
            'landing_visits' => $counts[AdEventType::LANDING_VISIT->value] ?? 0,
            'first_messages' => $counts['first_message'] ?? 0,
        ]) ?? 0;

        $negative = (int) ($counts[AdEventType::HIDE->value] ?? 0) + (int) ($counts[AdEventType::REPORT->value] ?? 0);

        return min(120, 400 * min($results, $views) / ($views + 30)) - min(80, 400 * $negative / ($views + 30));
    }

    private function filterFrequency(\Illuminate\Database\Eloquent\Collection $ads, string $viewerKey, bool $personalized = true): \Illuminate\Database\Eloquent\Collection
    {
        if ($ads->isEmpty()) return $ads;
        $base = AdDelivery::query()->whereIntegerInRaw('ad_id', $ads->modelKeys())->where('viewer_key', $viewerKey);
        $blocked = (clone $base)->where(fn ($query) => $query->whereNotNull('negative_feedback_at')
            ->orWhereNotNull('converted_at'))->distinct()->pluck('ad_id')->flip();
        $views = (clone $base)->whereNotNull('viewable_at')->where('viewable_at', '>=', now()->subDays(7))
            ->latest('viewable_at')->get()->groupBy('ad_id');
        $today = now()->subDay();
        $eligible = $ads->filter(function (Ad $ad) use ($blocked, $views, $today) {
            if ($blocked->has($ad->id)) return false;
            $recent = $views->get($ad->id, collect());
            $cap = $ad->frequency_cap ?: PHP_INT_MAX;

            return $recent->where('viewable_at', '>=', $today)->count() < min($cap, (int) config('ads.personalization.daily_viewable_cap', 2))
                && $recent->count() < min($cap, (int) config('ads.personalization.weekly_viewable_cap', 4));
        });
        if (! $personalized || $eligible->isEmpty()) return $eligible;

        $eligibleIds = $eligible->modelKeys();
        $base = AdDelivery::query()->whereIntegerInRaw('ad_id', $eligibleIds)->where('viewer_key', $viewerKey);
        $clicks = (clone $base)->whereNotNull('viewable_at')->whereNotNull('cta_clicked_at')
            ->selectRaw('ad_id, MAX(cta_clicked_at) as latest_click')->groupBy('ad_id')->pluck('latest_click', 'ad_id');
        $recentDeliveryIds = $views->filter(fn ($deliveries, $adId) => in_array((int) $adId, $eligibleIds, true))
            ->flatten()->pluck('delivery_id');
        $engagedDeliveries = AdEvent::query()->whereIn('delivery_id', $recentDeliveryIds)
            ->whereIn('event_type', AdEventType::values(
                AdEventType::LIKE, AdEventType::COMMENT, AdEventType::SHARE, AdEventType::SAVE, AdEventType::CONVERSION,
            ))->distinct()->pluck('delivery_id')->flip();
        $cooldown = now()->subHours((int) config('ads.personalization.post_click_cooldown_hours', 24));

        return $eligible->filter(function (Ad $ad) use ($views, $clicks, $engagedDeliveries, $today, $cooldown) {
            $recent = $views->get($ad->id, collect());
            $lastClick = $clicks->get($ad->id);
            if ($lastClick) {
                $clickedAt = \Illuminate\Support\Carbon::parse($lastClick);
                return $clickedAt->lte($cooldown)
                    && $recent->where('viewable_at', '>', $clickedAt)->count() < (int) config('ads.personalization.post_click_reminder_cap', 2);
            }

            return $recent->count() < 3 || $recent->take(3)->contains(fn ($delivery) => $engagedDeliveries->has($delivery->delivery_id));
        });
    }

    public function recordImpression(Ad $ad, Request $request): AdImpression
    {
        $user = $request->user() ?: auth()->user();
        $impression = AdImpression::query()->firstOrCreate([
            'ad_id' => $ad->id,
            'fingerprint' => $this->fingerprint($request, $user),
            'placement' => $this->placement($request),
        ], ['user_id' => $user?->id, 'impressions_count' => 0, 'device' => $this->device($request)]);
        $impression->user_id = $user?->id;
        $impression->device = $this->device($request);
        $impression->impressions_count++;
        $impression->last_seen_at = now();
        $impression->save();
        return $impression;
    }

    public function recordClick(Ad $ad, Request $request): AdImpression
    {
        $user = $request->user() ?: auth()->user();
        $impression = AdImpression::query()->firstOrCreate([
            'ad_id' => $ad->id,
            'fingerprint' => $this->fingerprint($request, $user),
            'placement' => $this->placement($request),
        ], ['user_id' => $user?->id, 'impressions_count' => 0, 'clicks_count' => 0]);
        $impression->user_id = $user?->id;
        $impression->clicks_count++;
        $impression->last_clicked_at = now();
        $impression->save();
        $ad->increment('clicks_count');
        return $impression;
    }

    public function recordCtaClick(Ad $ad, Request $request): AdEvent
    {
        return $this->recordEvent($ad, $request->merge(['event_type' => AdEventType::CTA_CLICK->value]), verifiedCta: true);
    }

    public function recordEvent(Ad $ad, Request $request, bool $verifiedCta = false): AdEvent
    {
        $eventType = $request->string('event_type')->toString();
        abort_unless(in_array($eventType, AdEventType::clientTrackableValues(), true), 422);
        $user = $request->user() ?: auth()->user();
        $eventId = $request->validate(['event_id' => ['nullable', 'uuid']])['event_id'] ?? null;
        return DB::transaction(function () use ($ad, $request, $eventType, $eventId, $user, $verifiedCta) {
            $service = app(AdDeliveryService::class);
            $delivery = $service->eventDelivery($ad, $request, lock: true);
            $isCta = $eventType === AdEventType::CTA_CLICK->value;
            $fixed = FixedViewCampaignBudget::applies($ad);
            abort_if($isCta && $fixed && ! $verifiedCta, 422);
            if ($delivery && $isCta) {
                abort_unless($delivery->placement === $this->placement($request), 404);
            }
            if ($eventId !== null) {
                abort_unless($delivery, 422);
                $receipt = AdEvent::query()->where('delivery_id', $delivery->delivery_id)->where('event_id', $eventId)->first();
                if ($receipt) {
                    abort_unless($receipt->event_type === $eventType, 409);
                    return $receipt;
                }
            }
            if ($delivery && $isCta && ($fixed || $ad->objective === 'lead')) {
                $previous = AdEvent::query()->where('delivery_id', $delivery->delivery_id)->where('event_type', $eventType)->first();
                if ($previous) return $previous;
            }
            $chargedCents = 0;
            $allocation = null;
            if ($isCta && $verifiedCta && FixedViewCampaignBudget::billsClicks($ad)) {
                $current = Ad::query()->lockForUpdate()->findOrFail($ad->id);
                if (hash_equals($current->approvedCreativeVersion(), $ad->approvedCreativeVersion())) {
                    $allocation = data_get($current->funding_metadata, 'allocation_id');
                    $chargedCents = $service->chargeCta($current, $delivery, $request);
                }
            }
            if ($delivery) {
                $service->applyEvent($delivery, $request, $eventType);
                if ($user && in_array($eventType, [AdEventType::HIDE->value, AdEventType::REPORT->value], true)) {
                    DB::table('ad_viewer_suppressions')->insertOrIgnore(['ad_id' => $ad->id, 'user_id' => $user->id]);
                }
            }
            $event = AdEvent::query()->create([
                'ad_id' => $ad->id, 'campaign_id' => $ad->id, 'user_id' => $user?->id,
                'event_id' => $eventId,
                'delivery_id' => $delivery?->delivery_id, 'event_type' => $eventType,
                'placement' => $delivery?->placement ?: $this->placement($request), 'device' => $this->device($request),
                'selection_lane' => $delivery?->selection_lane,
                'model_version' => $delivery?->model_version,
                'charged_cents' => $chargedCents,
                'billing_allocation_id' => $chargedCents > 0 ? $allocation : null,
                'watch_time_seconds' => $request->input('watch_time_seconds'),
                'completion_rate' => $request->input('completion_rate'),
                'session_id' => $request->string('session_id')->limit(120)->value() ?: null,
                'verified_cta' => $isCta && $verifiedCta,
            ]);
            if ($chargedCents > 0 && $delivery && $fixed) {
                app(AdChargeReceiptService::class)->record(
                    $current,
                    $delivery->delivery_id,
                    AdEventType::CTA_CLICK->value,
                    $chargedCents,
                    $allocation,
                    $event->id,
                    $delivery->approved_creative_version,
                    $delivery,
                );
                DB::afterCommit(fn () => AdDeliveryDiagnostics::record($request, $delivery->placement, 'charged', $ad->id, [
                    'cents' => $chargedCents, 'event' => 'click', 'model' => $delivery->model_version,
                    'relevance_arm' => $delivery->relevance_arm ?? 'off',
                    'delivery_client' => $delivery->delivery_client, 'account_cohort' => $delivery->account_cohort,
                ]));
            }
            if ($verifiedCta && $isCta) $this->recordClick($ad, $request);

            return $event;
        }, 3);
    }

    public function fingerprint(Request $request, ?User $user): string
    {
        if($user) return 'user:' . $user->id;
        $device = trim((string) $request->cookie('device_id'));
        $session = $request->hasSession() ? (string) $request->session()->getId() : '';
        $fallback = hash('sha256', (string) $request->ip() . '|' . substr((string) $request->userAgent(), 0, 160));
        $stable = $device !== '' ? $device : ($session !== '' ? $session : ((string) $request->header('X-Client-Session') ?: $fallback));
        // ad_deliveries.viewer_key is VARCHAR(64), so keep guest fingerprints
        // to a bare SHA-256 digest (the "guest:" prefix made them 70 chars).
        return hash('sha256', 'guest|' . substr($stable, 0, 200));
    }

    private function hasMarketplaceProductFilter(Request $request): bool
    {
        return $request->filled('query') || $request->filled('country_code') || $request->filled('city')
            || $request->filled('division_code') || $request->filled('district_code')
            || $request->filled('upazila_code') || $request->filled('area');
    }

    private function marketplaceProductMatches(Ad $ad, Request $request): bool
    {
        $product = $ad->promotedProduct ?: app(CampaignListingDestination::class)
            ->find('marketplace', $ad->target_url, (int) $ad->user_id);

        if (! $product instanceof Product) {
            return false;
        }

        $search = $request->filled('query')
            ? app(\App\Services\Marketplace\MarketplaceLocationService::class)->parseProductQuery($request->string('query')->toString())
            : ['query' => '', 'location' => [], 'country_code' => null];
        if (($search['location_conflict'] ?? false)
            || ($search['country_code'] && $request->filled('country_code') && $search['country_code'] !== $request->input('country_code'))) {
            return false;
        }
        $countryCode = $request->input('country_code') ?: $search['country_code'];

        foreach ([
            'country_code' => $countryCode,
            'city' => $request->input('city'),
            'division_code' => $request->input('division_code') ?: ($search['location']['division'] ?? null),
            'district_code' => $request->input('district_code') ?: ($search['location']['district'] ?? null),
            'upazila_code' => $request->input('upazila_code') ?: ($search['location']['upazila'] ?? null),
        ] as $field => $expected) {
            if ($expected && ($field === 'city'
                ? mb_strtolower(trim((string) $product->{$field})) !== mb_strtolower(trim((string) $expected))
                : (string) $product->{$field} !== (string) $expected)) {
                return false;
            }
        }

        if ($request->filled('area')
            && \App\Services\Marketplace\MarketplaceLocationService::normalize($product->area) !==
                \App\Services\Marketplace\MarketplaceLocationService::normalize($request->string('area')->toString())) {
            return false;
        }

        foreach (preg_split('/\s+/u', trim($search['query'])) ?: [] as $word) {
            $fields = [$product->title, $product->description, $product->address, $product->city, $product->area, $product->postal_code];
            if ($product->category) {
                $fields = [...$fields, ...array_values($product->category->localization ?? [])];
            }
            if (! collect($fields)->filter()->contains(fn ($field) => str_contains(mb_strtolower((string) $field), mb_strtolower($word)))) {
                return false;
            }
        }

        return true;
    }

    private function eligibleSlot(Ad $ad, string $placement): bool
    {
        return in_array($placement, AdDeliveryService::placements(), true)
            && (empty($ad->placement_flags) ? $placement === 'sidebar' : in_array($placement, $ad->placement_flags, true))
            && (! $ad->start_at || ! $ad->start_at->isFuture())
            && (! $ad->end_at || ! $ad->end_at->isPast())
            && CampaignDeliverySchedule::allows($ad);
    }

    public function withinViewCaps(Ad $ad, string $viewerKey): bool
    {
        $views = $this->viewerViews($ad, $viewerKey);
        $campaignCap = (int) $ad->frequency_cap > 0 ? (int) $ad->frequency_cap : PHP_INT_MAX;
        $dailyCap = min($campaignCap, (int) config('ads.personalization.daily_viewable_cap', 2));
        $weeklyCap = min($campaignCap, (int) config('ads.personalization.weekly_viewable_cap', 4));

        return (clone $views)->where('viewable_at', '>=', now()->subDay())->count() < $dailyCap
            && $views->where('viewable_at', '>=', now()->subDays(7))->count() < $weeklyCap;
    }

    private function viewerViews(Ad $ad, string $viewerKey): Builder
    {
        return AdDelivery::query()->where('ad_id', $ad->id)->where('viewer_key', $viewerKey)->whereNotNull('viewable_at');
    }

    private function userTopics(?User $user): array
    {
        if(! $user || ! $this->interests->isEnabled($user)) return [];
        return $this->interests->scores($user);
    }

    private function targetTopics(Ad $ad): array
    {
        $topics = collect($ad->target_topics ?: [])->map(fn ($topic) => $this->topicPolicy->normalizeAllowed($topic))->filter();
        if (config('ads.campaign_topic_matching')) {
            $topics = $topics->map(AdInterestCatalog::canonical(...))->merge(
                AdInterestCatalog::matchText($ad->target_category.' '.$ad->title.' '.mb_substr((string) $ad->content, 0, 400)),
            )->unique()->take(AdInterestCatalog::MAX_SELECTED);
        }

        return $topics->values()->all();
    }

    private function matchesCampaignContext(Ad $ad, array $context): bool
    {
        if ($context === []) return false;

        $targetCategory = config('ads.campaign_topic_matching')
            ? AdInterestCatalog::matchText((string) $ad->target_category)
            : array_filter([$this->topicPolicy->normalizeAllowed((string) $ad->target_category)]);

        return array_intersect($context, [...$this->targetTopics($ad), ...$targetCategory]) !== [];
    }

    private function scoreAd(Ad $ad, array $userScores, array $context, bool $control, int $dailySpent): float
    {
        if ($ad->billing_policy_version === BangladeshAdBudget::VERSION || config('ads.campaign_topic_matching')) {
            $context = array_unique(array_map(AdInterestCatalog::canonical(...), $context));
            $canonicalScores = [];
            foreach ($userScores as $topic => $score) {
                $key = AdInterestCatalog::canonical($topic);
                $canonicalScores[$key] = ($canonicalScores[$key] ?? 0) + $score;
            }
            $userScores = $canonicalScores;
        }

        $topics = $this->targetTopics($ad);
        $interest = 0.0;
        foreach($topics as $topic) $interest += max(-100, min(1000, (float) ($userScores[$topic] ?? 0)));
        $contextMatch = count(array_intersect($topics, $context));
        $ctr = (int) $ad->views_count > 0 ? (int) $ad->clicks_count / max(1, (int) $ad->views_count) : 0;
        $quality = min(250, $ctr * 1000 + log((int) $ad->clicks_count + 1) * 12);
        $completedViews = (int) $ad->completed_views;
        $negativeFeedback = (int) $ad->negative_feedback;
        $quality += min(60, $completedViews * 2) - min(100, $negativeFeedback * 20);
        if ($ad->billing_policy_version === BangladeshAdBudget::VERSION) {
            $pacing = $this->bangladesh->pacingScore($ad, $dailySpent);
            $category = $this->topicPolicy->normalizeAllowed($ad->target_category);
            $categoryMatch = $category && (in_array($category, $context, true) || ($userScores[$category] ?? 0) > 0);
            return min(80, $quality) + $pacing + min(150, max(0, $interest)) + min(180, $contextMatch * 90)
                + ($categoryMatch ? 40 : 0);
        }
        $pacing = FixedViewCampaignBudget::applies($ad)
            ? app(FixedViewCampaignBudget::class)->pacingScore($ad, $dailySpent, now())
            : min(120, max(0, (float) $ad->total_budget - (float) $ad->spent_budget));
        // Fixed rates meter different events and are not comparable auction bids.
        $bid = FixedViewCampaignBudget::applies($ad) ? 0 : (float) $ad->price_per_view * 1000;
        return $control ? $quality + $pacing + $bid : $interest * 2.2 + $contextMatch * 400 + $quality + $pacing + $bid;
    }

    private function reasonCodes(Ad $ad, array $scores, array $context): array
    {
        $topics = $this->targetTopics($ad);
        $matches = array_values(array_intersect($topics, array_keys($scores)));
        if($matches) return ['interest_match'];
        if(array_intersect($topics, $context)) return ['context_match'];
        return ['broad_reach'];
    }

    private function placement(Request $request): string
    {
        return in_array($request->query('placement'), AdDeliveryService::placements(), true) ? $request->query('placement') : 'sidebar';
    }

    private function device(Request $request): string
    {
        return $request->userAgent() && preg_match('/mobile|android|iphone|ipad/i', $request->userAgent()) ? 'mobile' : 'desktop';
    }
}
