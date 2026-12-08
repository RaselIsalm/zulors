<?php

namespace App\Services\Ad;

use App\Models\Ad;
use App\Models\AdDelivery;
use App\Models\AdEvent;
use App\Models\AdImpression;
use App\Models\User;
use App\Enums\Ad\CampaignStatus;
use App\Services\Timeline\TopicExtractionService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TargetedAdService
{
    public function __construct(
        private TopicExtractionService $topicExtractionService,
        private UserAdInterestService $interests,
        private AdTopicPolicy $topicPolicy,
        private BangladeshAdBudget $bangladesh,
    ) {}

    public function selectForRequest(Request $request): ?Ad
    {
        $started = hrtime(true);
        $user = $request->user() ?: auth()->user();
        $viewerKey = $this->fingerprint($request, $user);
        $placement = $this->placement($request);
        $sponsoredAdId = $request->integer('sponsored_ad_id');
        $prevAdId = $request->integer('prev_ad_id');
        $inBangladesh = config('ads.bangladesh.delivery_enabled') && $this->bangladesh->isBangladesh($request);

        $ads = Ad::query()->where('campaign_status', CampaignStatus::ACTIVE)
            ->withCount([
                'events as completed_views' => fn ($query) => $query->where('event_type', 'completed_view'),
                'events as negative_feedback' => fn ($query) => $query->whereIn('event_type', ['hide', 'report']),
            ])
            ->when($sponsoredAdId > 0, fn($q) => $q->whereKey($sponsoredAdId))
            ->when($prevAdId > 0, fn($q) => $q->whereKeyNot($prevAdId))
            ->when(! config('ads.campaign_fixed_view_enabled'), fn ($q) => $q->where(fn ($policy) => $policy
                ->whereNull('billing_policy_version')->orWhere('billing_policy_version', '!=', FixedViewCampaignBudget::VERSION)))
            ->when(! $inBangladesh, fn ($q) => $q->where(fn ($policy) => $policy->whereNull('billing_policy_version')
                ->orWhere('billing_policy_version', '!=', BangladeshAdBudget::VERSION)))
            ->whereColumn('spent_budget', '<', 'total_budget')
            ->where(fn ($query) => $query->whereNull('start_at')->orWhere('start_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('end_at')->orWhere('end_at', '>', now()))
            ->where(fn ($query) => $query->whereJsonContains('placement_flags', $placement)
                ->when($placement === 'sidebar', fn ($default) => $default->orWhereNull('placement_flags')
                    ->orWhereJsonLength('placement_flags', 0)))
            ->orderBy('last_show_at')->orderBy('id')->limit(200)
            ->get();
        $rollout = hexdec(substr(hash('sha256', $viewerKey.'|campaign-ranking-rollout'), 0, 7)) % 100;
        $pilot = $user && app()->environment('staging', 'testing')
            && in_array((string) $user->id, array_map('strval', config('ads.campaign_ranking_pilot_users', [])), true);
        $rankV2 = $pilot && config('ads.campaign_ranking_v2') && $rollout < min(10, max(0, config('ads.campaign_ranking_v2_percent')));
        $shadow = $pilot && config('ads.campaign_ranking_shadow');
        $budgetTime = now();
        $fixedIds = $ads->where('billing_policy_version', BangladeshAdBudget::VERSION)->modelKeys();
        $dailySpend = $fixedIds && $inBangladesh ? DB::table('ad_daily_spend')
            ->where('day', $this->bangladesh->today($budgetTime))->whereIn('ad_id', $fixedIds)
            ->pluck('spent_cents', 'ad_id') : [];
        $ads = $ads->filter(fn (Ad $ad) => $ad->billing_policy_version !== BangladeshAdBudget::VERSION
            || $this->bangladesh->canCharge($ad, (int) ($dailySpend[$ad->id] ?? 0), $budgetTime));
        $fixedView = app(FixedViewCampaignBudget::class);
        $fixedSpend = $fixedView->dailySpend($ads->filter(FixedViewCampaignBudget::applies(...)), $budgetTime);
        $ads = $ads->filter(fn (Ad $ad) => ! FixedViewCampaignBudget::applies($ad)
            || $fixedView->blockReason($ad, (int) ($fixedSpend[$ad->id] ?? 0), $budgetTime) === null);
        $personalized = $placement !== 'jobs' && $this->interests->isEnabled($user);
        $fixedFrequency = $this->filterFrequency($ads->filter(FixedViewCampaignBudget::applies(...)), $viewerKey);
        $legacyAds = $ads->reject(FixedViewCampaignBudget::applies(...));
        $legacyFrequency = $rankV2 && $personalized ? $this->filterFrequency($legacyAds, $viewerKey)
            : $legacyAds->filter(fn (Ad $ad) => $this->underFrequencyCap($ad, $viewerKey, $personalized));
        $eligibleIds = $fixedFrequency->merge($legacyFrequency)->modelKeys();
        $ads = $ads->whereIn('id', $eligibleIds);
        $ads->load([
            'media:id,mediaable_type,mediaable_id,type,status,metadata',
            'reelsMedia:id,type,status',
            'sourcePost:id,type,status',
            'sourcePost.media:id,mediaable_type,mediaable_id,type,status',
            'promotedProduct:id,user_id,status,approval,stock_quantity',
            'promotedProduct.media:id,mediaable_type,mediaable_id,status',
        ]);
        $audience = app(CampaignAudience::class);
        $ads = $ads->filter(fn (Ad $ad) => $this->eligible($ad, $placement) && $audience->matches($ad, $user, $placement));

        if($ads->isEmpty()) return null;

        $context = collect((array) $request->input('context_topics', []))
            ->filter(fn ($topic) => is_string($topic))->take(12)
            ->flatMap(function (string $topic) {
                if (! config('ads.campaign_topic_matching')) return [$this->topicPolicy->normalizeAllowed($topic)];
                return AdInterestCatalog::matchText(mb_substr($topic, 0, 160));
            })->filter()->unique()->values()->all();
        $bucket = $rankV2 ? 'campaign-ranking-v2' : now()->format('Y-m-d-H');
        $hash = hexdec(substr(hash('sha256', $viewerKey . '|' . $bucket), 0, 7)) % 100;
        $rankingEnabled = (bool) config('ads.personalization.ranking_enabled', false);
        $holdout = ! $rankingEnabled || $hash < (int) config('ads.personalization.holdout_percent', 10);
        $laneHash = hexdec(substr(hash('sha256', $viewerKey . '|' . now()->format('Y-m-d-H-i')), 0, 7)) % 100;
        $lane = $holdout ? 'control' : ($laneHash < 80 ? 'relevance' : ($laneHash < 95 ? 'contextual' : 'exploration'));
        if (! $personalized) $lane = 'contextual';
        $userScores = $user && ! $holdout && $lane === 'relevance' ? $this->interests->scores($user) : [];

        $spend = $fixedSpend + (is_array($dailySpend) ? $dailySpend : $dailySpend->all());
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

        return $winner->load([
            'user', 'media', 'reelsMedia', 'sourcePost' => fn ($query) => $query->timelineFormatPosts(), 'promotedProduct.media',
        ]);
    }

    private function recentResults(array $ids, string $placement): array
    {
        $counts = AdEvent::query()->whereIntegerInRaw('ad_id', $ids)->where('placement', $placement)
            ->where('created_at', '>=', now()->subDays(14))
            ->whereIn('event_type', ['impression', 'cta_click', 'completed_view', 'landing_visit', 'hide', 'report'])
            ->selectRaw('ad_id, event_type, COUNT(DISTINCT delivery_id) as total')
            ->groupBy('ad_id', 'event_type')->get()->groupBy('ad_id')
            ->map(fn ($events) => $events->pluck('total', 'event_type')->all())->all();
        $messages = DB::table('ad_messenger_attributions')->whereIntegerInRaw('ad_messenger_attributions.ad_id', $ids)
            ->join('messages', 'messages.id', '=', 'ad_messenger_attributions.first_message_id')
            ->join('ad_deliveries', 'ad_deliveries.delivery_id', '=', 'ad_messenger_attributions.delivery_id')
            ->where('ad_deliveries.placement', $placement)
            ->where('messages.created_at', '>=', now()->subDays(14))
            ->selectRaw('ad_messenger_attributions.ad_id, COUNT(*) as total')
            ->groupBy('ad_messenger_attributions.ad_id')->pluck('total', 'ad_id');
        foreach ($messages as $id => $total) $counts[$id]['first_message'] = (int) $total;
        $reach = AdDelivery::query()->whereIntegerInRaw('ad_id', $ids)->where('placement', $placement)
            ->where('viewable_at', '>=', now()->subDays(14))
            ->selectRaw('ad_id, COUNT(DISTINCT viewer_key) as reach')->groupBy('ad_id')->pluck('reach', 'ad_id');
        foreach ($reach as $id => $total) $counts[$id]['reach'] = (int) $total;

        return $counts;
    }

    private function resultScore(Ad $ad, array $counts): float
    {
        $views = (int) ($counts['impression'] ?? 0);
        $results = CampaignOutcome::count($ad, [
            'reach' => $counts['reach'] ?? 0,
            'clicks' => $counts['cta_click'] ?? 0,
            'landing_visits' => $counts['landing_visit'] ?? 0,
            'first_messages' => $counts['first_message'] ?? 0,
        ]) ?? 0;

        $negative = (int) ($counts['hide'] ?? 0) + (int) ($counts['report'] ?? 0);

        return min(120, 400 * min($results, $views) / ($views + 30)) - min(80, 400 * $negative / ($views + 30));
    }

    private function filterFrequency(\Illuminate\Database\Eloquent\Collection $ads, string $viewerKey): \Illuminate\Database\Eloquent\Collection
    {
        if ($ads->isEmpty()) return $ads;
        $base = AdDelivery::query()->whereIntegerInRaw('ad_id', $ads->modelKeys())->where('viewer_key', $viewerKey);
        $blocked = (clone $base)->where(fn ($query) => $query->whereNotNull('negative_feedback_at')
            ->orWhereNotNull('converted_at'))->distinct()->pluck('ad_id')->flip();
        $views = (clone $base)->whereNotNull('viewable_at')->where('viewable_at', '>=', now()->subDays(7))
            ->latest('viewable_at')->get()->groupBy('ad_id');
        $clicks = (clone $base)->whereNotNull('viewable_at')->whereNotNull('cta_clicked_at')
            ->selectRaw('ad_id, MAX(cta_clicked_at) as latest_click')->groupBy('ad_id')->pluck('latest_click', 'ad_id');
        $engagedDeliveries = AdEvent::query()->whereIn('delivery_id', $views->flatten()->pluck('delivery_id'))
            ->whereIn('event_type', ['like', 'comment', 'share', 'save', 'conversion'])->distinct()->pluck('delivery_id')->flip();
        $today = now()->subDay();
        $cooldown = now()->subHours((int) config('ads.personalization.post_click_cooldown_hours', 24));

        return $ads->filter(function (Ad $ad) use ($blocked, $views, $clicks, $engagedDeliveries, $today, $cooldown) {
            if ($blocked->has($ad->id)) return false;
            $recent = $views->get($ad->id, collect());
            $cap = $ad->frequency_cap ?: PHP_INT_MAX;
            if ($recent->where('viewable_at', '>=', $today)->count() >= min($cap, (int) config('ads.personalization.daily_viewable_cap', 2))
                || $recent->count() >= min($cap, (int) config('ads.personalization.weekly_viewable_cap', 4))) return false;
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

    public function recordEvent(Ad $ad, Request $request): AdEvent
    {
        $eventType = $request->string('event_type')->toString();
        abort_unless(in_array($eventType, ['impression','unique_impression','click','cta_click','reel_open','like','comment','share','share_sheet_opened','link_copy','save','hide','report','video_start','three_second_view','six_second_view','video_watch','completed_view','landing_visit','lead','conversion'], true), 422);
        $user = $request->user() ?: auth()->user();
        $eventId = $request->validate(['event_id' => ['nullable', 'uuid']])['event_id'] ?? null;
        return DB::transaction(function () use ($ad, $request, $eventType, $eventId, $user) {
            $service = app(AdDeliveryService::class);
            $delivery = $service->eventDelivery($ad, $request, lock: true);
            if ($eventId !== null) {
                abort_unless($delivery, 422);
                $receipt = AdEvent::query()->where('delivery_id', $delivery->delivery_id)->where('event_id', $eventId)->first();
                if ($receipt) {
                    abort_unless($receipt->event_type === $eventType, 409);
                    return $receipt;
                }
            }
            if ($delivery && $eventType === 'cta_click' && FixedViewCampaignBudget::applies($ad)) {
                $previous = AdEvent::query()->where('delivery_id', $delivery->delivery_id)->where('event_type', $eventType)->first();
                if ($previous) return $previous;
            }
            if ($delivery) $service->applyEvent($delivery, $request, $eventType);
            return AdEvent::query()->create([
                'ad_id' => $ad->id, 'campaign_id' => $ad->id, 'user_id' => $user?->id,
                'event_id' => $eventId,
                'delivery_id' => $delivery?->delivery_id, 'event_type' => $eventType,
                'placement' => $delivery?->placement ?: $this->placement($request), 'device' => $this->device($request),
                'selection_lane' => $delivery?->selection_lane,
                'model_version' => $delivery?->model_version,
                'watch_time_seconds' => $request->input('watch_time_seconds'),
                'completion_rate' => $request->input('completion_rate'),
                'session_id' => $request->string('session_id')->limit(120)->value() ?: null,
            ]);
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

    private function eligible(Ad $ad, string $placement): bool
    {
        return in_array($placement, AdDeliveryService::placements(), true)
            && (empty($ad->placement_flags) ? $placement === 'sidebar' : in_array($placement, $ad->placement_flags, true))
            && (! $ad->start_at || ! $ad->start_at->isFuture())
            && (! $ad->end_at || ! $ad->end_at->isPast())
            && CampaignDeliverySchedule::allows($ad)
            && $ad->isSourceAvailableForPlacement($placement);
    }

    private function underFrequencyCap(Ad $ad, string $viewerKey, bool $personalized): bool
    {
        if (! $this->withinViewCaps($ad, $viewerKey)) return false;
        $deliveries = AdDelivery::query()->where('ad_id', $ad->id)->where('viewer_key', $viewerKey);
        if ((clone $deliveries)->whereNotNull('negative_feedback_at')->exists()) return false;
        if (! $personalized) return true;

        $base = $this->viewerViews($ad, $viewerKey);

        $lastClick = (clone $base)->whereNotNull('cta_clicked_at')->orderByDesc('cta_clicked_at')->first();
        if($lastClick) {
            if($lastClick->cta_clicked_at->gt(now()->subHours((int) config('ads.personalization.post_click_cooldown_hours', 24)))) return false;
            $reminders = (clone $base)->where('viewable_at', '>', $lastClick->cta_clicked_at)->count();
            if($reminders >= (int) config('ads.personalization.post_click_reminder_cap', 2)) return false;
        } else {
            $recent = (clone $base)->where('viewable_at', '>=', now()->subDays(7))->orderByDesc('viewable_at')->limit(3)->get();
            if($recent->count() >= 3) {
                $lastPositive = AdDelivery::query()->where('ad_id', $ad->id)->where('viewer_key', $viewerKey)
                    ->whereNotNull('cta_clicked_at')->max('cta_clicked_at');
                $deliveryIds = $recent->pluck('delivery_id');
                $engaged = AdEvent::query()->whereIn('delivery_id', $deliveryIds)
                    ->whereIn('event_type', ['like', 'comment', 'share', 'save', 'conversion'])->exists();
                if(! $lastPositive && ! $engaged) return false;
            }
        }

        return ! $deliveries->whereNotNull('converted_at')->exists();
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
        $bid = (float) $ad->price_per_view * 1000;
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
