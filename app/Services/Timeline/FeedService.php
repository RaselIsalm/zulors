<?php

namespace App\Services\Timeline;

use App\Database\Configs\Table;
use App\Enums\Post\PostStatus;
use App\Enums\User\FollowStatus;
use App\Models\Post;
use App\Models\User;
use App\Services\Timeline\DTO\FeedResult;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class FeedService
{
    public const TYPE_FOR_YOU = 'for_you';
    public const TYPE_FOLLOWING = 'following';
    public const TYPE_LATEST = 'latest';
    public const TYPE_REELS = 'reels';
    public const REELS_CONTINUATION_CURSOR = 'reels-continuation';
    public const REELS_COMPACT_CURSOR = 'reels-compact-v1';
    private const FAST_START_PUBLIC_IDS_TTL_SECONDS = 30;
    private const FAST_START_PUBLIC_IDS_MULTIPLIER = 2;

    public function __construct(
        private CandidateGenerationService $candidateGenerationService,
        private FeedRankingService $feedRankingService,
        private FeedSessionSnapshotService $feedSessionSnapshotService
    ) {
    }

    public function getFeed(User $user, array $filter = []): FeedResult
    {
        $page = data_get_integer($filter, 'page', 1);
        $type = $this->normalizeType(data_get($filter, 'type'));
        $perPage = (int) config('post.paginate_per');
        $sessionId = $this->sessionId($filter);
        if($type === self::TYPE_REELS && ($sessionId || ($filter['reels_continuation'] ?? false) === true)) {
            abort_unless($sessionId, 422, 'Reels continuation requires a session.');
            return $this->getContinuousReels($user, $filter, $sessionId, max(1, $page), max(1, min($perPage, 30)));
        }

        $fastStartSessionKey = $type === self::TYPE_FOR_YOU && $sessionId
            ? $this->fastStartSessionKey($user, $sessionId)
            : null;
        $isFastStartSession = $fastStartSessionKey && Cache::has($fastStartSessionKey);

        if($type === self::TYPE_LATEST || $isFastStartSession || $this->shouldUseFastStartLatestFeed($user, $type, $filter, $page)) {
            $useStableSession = $type === self::TYPE_FOR_YOU && $sessionId && empty(data_get($filter, 'onset'));
            $fastStartRankingKey = $useStableSession ? $this->fastStartRankingKey($user, $sessionId) : null;
            $cachedFastStartRanking = $fastStartRankingKey ? Cache::get($fastStartRankingKey) : null;
            abort_if($page > 1 && ! empty(data_get($filter, 'cursor')) && $useStableSession && ! is_array($cachedFastStartRanking),
                409, 'Feed session expired.');

            // Older releases cached an empty first page for the full session TTL.
            // Rebuild that snapshot once so the new refill policy can recover it.
            if($useStableSession && $page === 1 && $cachedFastStartRanking === []) {
                Cache::forget($fastStartRankingKey);
                Cache::forget($fastStartSessionKey);
                $cachedFastStartRanking = null;
            }

            $nextCursor = null;
            $snapshotId = null;
            if($useStableSession) {
                // Keep the ordered session IDs cheap to revalidate and load the full
                // post relations only for the page being returned.
                if(is_array($cachedFastStartRanking)) {
                    $ids = array_map('intval', array_keys($cachedFastStartRanking));
                    $needed = ($page * $perPage) + 1;
                    if(count($ids) < $needed) {
                        $additional = $this->latestFastStartIds($user, array_merge($filter, [
                            'resume_post_ids' => array_values(array_unique(array_merge(
                                (array) ($filter['resume_post_ids'] ?? []), $ids
                            ))),
                        ]), $needed - count($ids));
                        $ids = [...$ids, ...$additional];
                        $cachedFastStartRanking = array_fill_keys($ids, [
                            'score' => 0.0, 'signals' => [], 'candidate_source' => 'latest',
                        ]);
                        Cache::put($fastStartRankingKey, $cachedFastStartRanking, now()->addMinutes(30));
                    }
                    $pageIds = array_slice($ids, ($page - 1) * $perPage, $perPage);
                    $timelinePosts = $this->postsFromCachedRanking($user, $type,
                        array_intersect_key($cachedFastStartRanking, array_flip($pageIds)));
                }
                else {
                    $ids = $this->latestFastStartIds($user, $filter,
                        max(CandidateGenerationService::DEFAULT_CANDIDATE_LIMIT, ($page * $perPage) + 1));
                    Cache::put($fastStartRankingKey, array_fill_keys($ids, ['score' => 0.0, 'signals' => [], 'candidate_source' => 'latest']), now()->addMinutes(30));
                    Cache::put($fastStartSessionKey, true, now()->addMinutes(30));
                    $pageIds = array_slice($ids, ($page - 1) * $perPage, $perPage);
                    $timelinePosts = $this->postsFromFastStartIds($user, $pageIds);
                    $timelinePosts->each(fn(Post $post) => $post->setAttribute('candidate_source', 'latest'));
                }

                $nextCursor = $page * $perPage < count($ids)
                    ? app(FeedCursor::class)->encode($user->id, $type, $sessionId, $page + 1)
                    : null;
                $snapshotId = sha1(implode('|', [$user->id, $type, $sessionId, implode(',', $ids)]));
            }
            else {
                $timelinePosts = $this->latestFeedPosts($user, $type, $filter, $perPage, $page);
            }

            if($type === self::TYPE_FOR_YOU && $timelinePosts->isNotEmpty()) {
                // Keep startup hydration bounded to the requested page. Ranking
                // and relationship mixing still run for that page, while the
                // cached candidate window remains a cheap list of IDs.
                $timelinePosts = $this->feedRankingService->rank($user, $timelinePosts, $type, $filter);
            }

            $posts = $this->withProcessingPosts($user, $page, $timelinePosts, $type);

            return new FeedResult($posts, $this->meta($type, [
                'strategy' => $type === self::TYPE_LATEST ? 'chronological' : 'home_recency_bands_v1',
                'candidate_count' => $timelinePosts->count(),
                'candidate_limit' => null,
                'candidate_sources' => ['latest'],
                'rank_version' => $type === self::TYPE_FOR_YOU ? 'home_recency_bands_v1' : 'chronological_v1',
                'feed_family' => $this->feedRankingService->feedFamily($type),
                're_rank_allowed' => false,
                'session_window_size' => $useStableSession ? count($ids) : 0,
                'session_snapshot_size' => $useStableSession ? count($ids) : 0,
                'scored' => $type === self::TYPE_FOR_YOU,
                'page' => $page,
                'per_page' => $perPage,
                'session_id' => $sessionId,
                'snapshot_id' => $snapshotId,
                'next_cursor' => $nextCursor,
            ]));
        }

        $candidateLimit = $this->candidateGenerationService->candidateLimit(
            data_get_integer($filter, 'candidate_limit', CandidateGenerationService::DEFAULT_CANDIDATE_LIMIT)
        );
        $seedHashId = $this->seedHashId($filter);
        $cacheKey = ($sessionId && empty(data_get($filter, 'onset')))
            ? $this->sessionCacheKey($user, $type, $sessionId, $candidateLimit, $seedHashId)
            : null;

        $cachedRanking = $cacheKey ? Cache::get($cacheKey) : null;

        abort_if($page > 1 && ! empty(data_get($filter, 'cursor')) && $cacheKey && ! is_array($cachedRanking),
            409, 'Feed session expired.');

        if(is_array($cachedRanking)) {
            $candidateCount = count($cachedRanking);
            $pageIds = array_slice(array_keys($cachedRanking), ($page - 1) * $perPage, $perPage);
            $pageRanking = array_intersect_key($cachedRanking, array_flip($pageIds));
            $rankedPosts = $this->postsFromCachedRanking($user, $type, $pageRanking);
        }
        else {
            $candidates = $this->timed('feed-candidates', fn () => $this->candidateGenerationService->getCandidates($user, $type, $filter));
            $rankedPosts = $this->timed('feed-ranking', fn () => $this->feedRankingService->rank($user, $candidates, $type, $filter));
            $candidateCount = $candidates->count();

            if($type === self::TYPE_REELS) {
                $rankedPosts = $this->prependSeedReel($user, $rankedPosts, $seedHashId);

                if($page === 1 && data_get($filter, 'refresh_reason') === 'manual') {
                    $rankedPosts = $this->prioritizeManualRefreshReels(
                        $rankedPosts,
                        data_get_integer($filter, 'refresh_current_id', 0),
                        data_get($filter, 'refresh_seen_ids', [])
                    );
                }
            }

            if (!empty($filter['resume_post_ids'])) {
                $excluded = array_flip($filter['resume_post_ids']);
                $rankedPosts = $rankedPosts->reject(fn (Post $p) => isset($excluded[$p->id]))->values();
                if($rankedPosts->isEmpty()) {
                    $rankedPosts = $this->candidateGenerationService->latestQuery($user, array_merge($filter, ['type' => $type]))->limit($perPage)->get();
                }
            }
            if($cacheKey) {
                Cache::put($cacheKey, $this->cacheableRanking($rankedPosts), now()->addMinutes(30));
            }
        }

        // A new account can have weak or misleading personalization signals
        // (for example, events produced during onboarding). Never leave the
        // first For You page empty while eligible public posts are available.
        $usedLatestFallback = false;

        if($type === self::TYPE_FOR_YOU && $page === 1 && !is_array($cachedRanking) && $rankedPosts->isEmpty()) {
            $fallbackPosts = $this->latestFeedPosts($user, self::TYPE_FOR_YOU, [
                'fast_start' => true,
                'refresh_reason' => 'open',
                'resume_post_ids' => $filter['resume_post_ids'] ?? [],
            ], $perPage, 1);

            if($fallbackPosts->isNotEmpty()) {
                $fallbackPosts->each(fn(Post $post) => $post->setAttribute('candidate_source', 'latest'));
                $rankedPosts = $fallbackPosts;
                $candidateCount = $fallbackPosts->count();
                $usedLatestFallback = true;
            }
        }

        if($type === self::TYPE_FOR_YOU && $page === 1 && !is_array($cachedRanking)
            && $rankedPosts->count() < $perPage) {
            $excluded = array_values(array_unique(array_merge(
                (array) ($filter['resume_post_ids'] ?? []),
                $rankedPosts->pluck('id')->map(fn ($id) => (int) $id)->all()
            )));
            $fillIds = $this->latestFastStartIds($user, [
                'type' => self::TYPE_FOR_YOU,
                'resume_post_ids' => $excluded,
            ], $perPage - $rankedPosts->count(), false);
            if($fillIds) {
                $fillPosts = $this->postsFromFastStartIds($user, $fillIds);
                $fillPosts->each(fn (Post $post) => $post->setAttribute('candidate_source', 'latest_refill'));
                $rankedPosts = $rankedPosts->concat($fillPosts)->unique('id')->values();
                $candidateCount = max($candidateCount, $rankedPosts->count());
            }
        }

        $orderedRanking = is_array($cachedRanking) ? $cachedRanking : $this->cacheableRanking($rankedPosts);
        $policyHome = $sessionId && empty(data_get($filter, 'onset')) && (
            $type === self::TYPE_FOR_YOU
            || (app(FeedPolicy::class)->enabled($user) && $type === self::TYPE_FOLLOWING)
        );
        if ($policyHome) {
            $orderedRanking = $this->extendHomeWindow($user, $type, $orderedRanking, $filter, $page * $perPage + 1);
            if ($cacheKey) Cache::put($cacheKey, $orderedRanking, now()->addMinutes(30));
            $pagePosts = $this->postsFromCachedRanking($user, $type, array_slice($orderedRanking, ($page - 1) * $perPage, $perPage, true));
        } else {
            $pagePosts = is_array($cachedRanking) ? $rankedPosts : $rankedPosts->slice(($page - 1) * $perPage, $perPage)->values();
        }
        if (app(FeedPolicy::class)->enabled($user) && !is_array($cachedRanking) && !$policyHome) {
            $pagePosts = $this->postsFromCachedRanking($user, $type, $this->cacheableRanking($pagePosts));
        }
        $posts = $this->withProcessingPosts($user, $page, $pagePosts, $type);
        $sessionWindowSize = $usedLatestFallback ? 0 : $this->feedRankingService->sessionWindowSize($type);
        $snapshot = is_array($cachedRanking)
            ? $this->feedSessionSnapshotService->get($user, $type, $sessionId)
            : $this->feedSessionSnapshotService->remember($user, $type, $sessionId, $rankedPosts, $sessionWindowSize);
        $mixStats = $usedLatestFallback ? [] : $this->mixStats($rankedPosts);
        $snapshotId = $sessionId ? sha1(implode('|', [
            $user->id,
            $type,
            $sessionId,
            implode(',', array_keys($orderedRanking)),
        ])) : null;
        $nextCursor = $sessionId && $page * $perPage < count($orderedRanking)
            ? app(FeedCursor::class)->encode($user->id, $type, $sessionId, $page + 1)
            : null;
        $this->logFeedServed($user, $type, $filter, $page, $perPage, $candidateCount, $rankedPosts, $pagePosts, $mixStats, $snapshot);

        return new FeedResult($posts, $this->meta($type, [
            'strategy' => $usedLatestFallback
                ? 'empty_ranked_feed_latest_fallback'
                : ($type === self::TYPE_FOLLOWING ? ($policyHome ? 'following_newest' : 'relationship_freshness_ranking') : $this->feedRankingService->rankVersion($type)),
            'candidate_count' => $candidateCount,
            'candidate_limit' => $usedLatestFallback ? null : $candidateLimit,
            'candidate_sources' => $usedLatestFallback ? ['latest'] : $rankedPosts->pluck('candidate_source')->filter()->unique()->values()->all(),
            'rank_version' => $usedLatestFallback ? 'chronological_v1' : $this->feedRankingService->rankVersion($type),
            'feed_family' => $this->feedRankingService->feedFamily($type),
            're_rank_allowed' => ! $usedLatestFallback && $this->feedRankingService->reRankAllowed($type) && $page === 1,
            'session_window_size' => $sessionWindowSize,
            'session_snapshot_size' => count(data_get($snapshot, 'post_ids', [])),
            'mix' => $mixStats,
            'scored' => ! $usedLatestFallback,
            'page' => $page,
            'per_page' => $perPage,
            'session_id' => $sessionId,
            'snapshot_id' => $snapshotId,
            'next_cursor' => $nextCursor,
            'has_more' => $nextCursor !== null,
            'expires_at' => now()->addMinutes(30)->toIso8601String(),
            'contract_version' => 2,
            'policy_version' => app(FeedPolicy::class)->cacheVersion($user),
        ]));
    }

    private function extendHomeWindow(User $user, string $type, array $ranking, array $filter, int $needed): array
    {
        if (count($ranking) >= $needed) return $ranking;
        $excluded = array_values(array_unique([...array_keys($ranking), ...($filter['resume_post_ids'] ?? [])]));
        $query = $this->candidateGenerationService->latestQuery($user, ['type' => $type, 'resume_post_ids' => $excluded]);
        $missing = $needed - count($ranking);
        $ids = (clone $query)
            ->select('id')->limit($missing)->toBase()->pluck('id')->all();
        foreach ($ids as $id) $ranking[(int) $id] = ['score' => 0.0, 'signals' => [], 'candidate_source' => 'continuation'];

        $missing = $needed - count($ranking);
        if($type === self::TYPE_FOR_YOU && $missing > 0) {
            $refill = $this->candidateGenerationService->latestQuery($user, [
                'type' => $type,
                'allow_seen_fallback' => true,
                'resume_post_ids' => array_values(array_unique([...$excluded, ...array_keys($ranking)])),
            ]);
            foreach ((clone $refill)->select('id')->limit($missing)->toBase()->pluck('id') as $id) {
                $ranking[(int) $id] = ['score' => 0.0, 'signals' => [], 'candidate_source' => 'seen_refill'];
            }
        }

        return $ranking;
    }

    private function getContinuousReels(User $user, array $filter, string $sessionId, int $page, int $perPage): FeedResult
    {
        $type = self::TYPE_REELS;
        $compact = ($filter['reels_compact'] ?? false) === true;
        $startedAt = hrtime(true);
        $continuous = ($filter['reels_continuation'] ?? false) === true;
        $version = $compact ? 'compact.v1' : ($continuous ? 'continuation.v1' : 'legacy.v1');
        $cursorType = $compact ? self::REELS_COMPACT_CURSOR : ($continuous ? self::REELS_CONTINUATION_CURSOR : self::TYPE_REELS);
        $key = 'timeline.reels.'.app(FeedPolicy::class)->cacheVersion($user).'.'.$version.'.'.sha1($user->id.'|'.$sessionId);
        $start = data_get_integer($filter, 'reels_offset', ($page - 1) * $perPage);
        if($compact) $perPage = $page === 1 ? 6 : 12;
        $end = $start + $perPage;
        $seed = $this->seedHashId($filter);
        $rerank = filter_var(data_get($filter, 'reels_rerank', false), FILTER_VALIDATE_BOOLEAN);
        $fastStart = $compact || filter_var(data_get($filter, 'reels_fast_start', false), FILTER_VALIDATE_BOOLEAN);
        $seedFirst = filter_var(data_get($filter, 'reels_seed_first', false), FILTER_VALIDATE_BOOLEAN);

        $cache = Cache::store(config('post.reels_session_cache_store') ?: config('cache.default'));
        $read = static fn() => $cache->get($key);
        $needsBatch = static fn($snapshot) => !is_array($snapshot)
            || (!($page === 1 && ($snapshot['initial_batch_pending'] ?? false))
                && ((!$snapshot['exhausted'] && count($snapshot['ranking']) <= $end)
                    || min($end, count($snapshot['ranking'])) > ($snapshot['delivered_until'] ?? 0)));

        $snapshot = $read();
        if($needsBatch($snapshot)) {
            try {
                $snapshot = $cache->lock($key.':build', 30)->block($compact ? 1 : 5, function() use ($cache, $read, $needsBatch, $key, $user, $type, $filter, $seed, $page, $start, $end, $fastStart, $continuous, $startedAt, $rerank, $seedFirst) {
                    $snapshot = $read();
                    abort_if($page > 1 && !is_array($snapshot), 409, 'Reels session expired.');
                    if(!$needsBatch($snapshot)) return $snapshot;

                    $fresh = !is_array($snapshot);
                    $snapshot ??= [
                        'ranking' => [],
                        'exhausted' => false,
                        'seed' => $seed,
                        'before_id' => null,
                        'resume_ids' => array_values(array_unique(array_filter(array_merge(
                            $this->reelsResumeIds($filter),
                            ($filter['refresh_reason'] ?? null) === 'manual'
                                ? [(int) data_get($filter, 'refresh_current_id', 0), ...($continuous ? (array) data_get($filter, 'refresh_seen_ids', []) : [])]
                                : [],
                            $this->candidateGenerationService->recentlySeenReelIds($user),
                        )))),
                    ];
                    abort_if($snapshot['seed'] !== $seed || $start > count($snapshot['ranking']), 409, 'Reels session changed.');
                    $excluded = array_merge(array_keys($snapshot['ranking']), $snapshot['resume_ids']);
                    // A direct link already identifies the first Reel. Return
                    // that authorized post before building recommendations;
                    // the signed continuation cursor fills the next window.
                    $entry = $fresh && $seedFirst && $seed !== ''
                        ? $this->prependSeedReel($user, collect(), $seed)
                        : collect();
                    if($entry->isNotEmpty()) {
                        $snapshot['ranking'] = $this->cacheableRanking($entry);
                        $snapshot['initial_batch_pending'] = true;
                        $snapshot['entry_page_size'] = 1;
                    }
                    elseif($fresh || ($snapshot['initial_batch_pending'] ?? false)) {
                        $candidates = $fastStart
                            ? $this->candidateGenerationService->compactReelCandidates($user, $excluded)
                            : $this->candidateGenerationService->getCandidates($user, $type, $filter, $excluded);
                        $ranked = $fastStart
                            ? $this->rankCompactStart($user, $candidates, $filter, $startedAt)
                            : $this->feedRankingService->rank($user, $candidates, $type, $filter);
                        if($fresh && $seed !== '') $ranked = $this->prependSeedReel($user, $ranked, $seed);
                        if(($filter['refresh_reason'] ?? null) === 'manual') {
                            $ranked = $this->prioritizeManualRefreshReels($ranked, (int) data_get($filter, 'refresh_current_id', 0), data_get($filter, 'refresh_seen_ids', []));
                        }
                        $snapshot['ranking'] += $this->cacheableRanking($ranked);
                        $snapshot['initial_batch_pending'] = false;
                    }

                    // Candidate quotas only rank a batch. Exhaustion is determined
                    // by the indexed scan of all remaining eligible Reels.
                    while(!($snapshot['initial_batch_pending'] ?? false) && !$snapshot['exhausted'] && count($snapshot['ranking']) <= $end) {
                        $candidates = $this->candidateGenerationService->compactReelContinuation(
                            $user, array_merge(array_keys($snapshot['ranking']), $snapshot['resume_ids']), $snapshot['before_id'] ?? null);
                        $snapshot['ranking'] += $this->cacheableRanking($this->rankCompactStart($user, $candidates, $filter, $startedAt));
                        $snapshot['before_id'] = $candidates->min('id') ?? $snapshot['before_id'];
                        $snapshot['exhausted'] = $candidates->count() < 36;
                    }

                    $delivered = $snapshot['delivered_until'] ?? 0;
                    if ($rerank && $start > 0 && $start >= $delivered) {
                        $tail = array_slice($snapshot['ranking'], $start, 36, true);
                        $candidates = $this->postsFromCachedRanking($user, $type, $tail);
                        $ranked = $this->cacheableRanking($this->rankCompactStart($user, $candidates, $filter, $startedAt));
                        $snapshot['ranking'] = array_slice($snapshot['ranking'], 0, $start, true)
                            + $ranked + $tail + array_slice($snapshot['ranking'], $start + count($tail), null, true);
                    }
                    $snapshot['delivered_until'] = max($delivered, min($end, count($snapshot['ranking'])));
                    $cache->put($key, $snapshot, now()->addHours(24));
                    return $snapshot;
                });
            } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
                abort(503, 'Reels are preparing. Retry shortly.');
            }
        }

        abort_if($snapshot['seed'] !== $seed || $start > count($snapshot['ranking']), 409, 'Reels session changed.');
        if($page === 1 && ($snapshot['entry_page_size'] ?? null) === 1) {
            $perPage = 1;
            $end = $start + $perPage;
        }
        $ranking = $snapshot['ranking'];
        $nextOffset = min($end, count($ranking));
        $hasMore = $nextOffset > $start
            && ($end < count($ranking) || !$snapshot['exhausted']);
        $posts = $this->postsFromCachedRanking($user, $type, array_slice($ranking, $start, $perPage, true));
        // Keep the consumed offset stable across cursor retries. Invisible IDs
        // may shorten a page, but the following cursor still advances past them.

        return new FeedResult($posts, $this->meta($type, [
            'feed_family' => $this->feedRankingService->feedFamily($type),
            'rank_version' => $this->feedRankingService->rankVersion($type),
            're_rank_allowed' => !$continuous && $page === 1 && $this->feedRankingService->reRankAllowed($type),
            ...($continuous ? ['reels_continuation' => true] : []),
            ...($compact ? ['reels_compact' => true] : []),
            'scored' => true,
            'candidate_count' => count($ranking),
            'candidate_sources' => $posts->pluck('candidate_source')->filter()->unique()->values()->all(),
            'reels_stable_session' => true,
            'session_id' => $sessionId,
            'page' => $page,
            'per_page' => $perPage,
            'has_more' => $hasMore,
            'next_cursor' => $hasMore
                ? app(FeedCursor::class)->encode($user->id, $cursorType, $sessionId, $page + 1, $compact ? $nextOffset : null)
                : null,
        ]));
    }

    private function rankCompactStart(User $user, Collection $candidates, array $filter, int $startedAt): Collection
    {
        // Candidate retrieval already performed the viewer's eligibility checks.
        // Skip optional ranking when retrieval consumed the first-page budget.
        if(hrtime(true) - $startedAt < 250_000_000) {
            try {
                return $this->feedRankingService->rank($user, $candidates, self::TYPE_REELS, $filter);
            } catch (\RuntimeException $exception) {
                report($exception);
            }
        }

        return $candidates;
    }

    private function reelsResumeIds(array $filter): array
    {
        $raw = data_get($filter, 'reels_resume_ids');
        if(is_string($raw) && strlen($raw) <= 4096) $raw = explode(',', $raw);
        if(!is_array($raw) || count($raw) > 10000) return [];

        return array_values(array_unique(array_filter(array_map(
            static fn($value) => filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]),
            $raw,
        ))));
    }

    public function normalizeType(?string $type): string
    {
        $type = strtolower((string) $type);

        if(in_array($type, [self::TYPE_FOR_YOU, self::TYPE_FOLLOWING, self::TYPE_LATEST, self::TYPE_REELS], true)) {
            return $type;
        }

        return self::TYPE_FOR_YOU;
    }

    private function withProcessingPosts(User $user, int $page, Collection $posts, string $type): Collection
    {
        if($page > 1 || $type === self::TYPE_REELS) {
            return $posts;
        }

        return $this->processingPosts($user)->merge($posts);
    }

    private function processingPosts(User $user)
    {
        return $user->posts()->where('status', PostStatus::PROCESSING_VIDEO)->get();
    }

    private function prioritizeManualRefreshReels(Collection $posts, int $currentId, mixed $seenIds): Collection
    {
        $seenIds = collect(is_array($seenIds) ? $seenIds : [])
            ->map(fn($id) => filter_var($id, FILTER_VALIDATE_INT))
            ->filter(fn($id) => $id !== false && $id > 0)
            ->unique()
            ->take(-20)
            ->all();

        $eligiblePosts = $posts
            ->reject(fn(Post $post) => $currentId > 0 && (int) $post->id === $currentId)
            ->values();

        if(empty($seenIds) || $eligiblePosts->isEmpty()) {
            return $eligiblePosts;
        }

        $seenLookup = array_fill_keys($seenIds, true);
        [$freshPosts, $recentPosts] = $eligiblePosts->partition(
            fn(Post $post) => ! isset($seenLookup[(int) $post->id])
        );

        return $freshPosts->concat($recentPosts)->values();
    }

    private function meta(string $type, array $meta): array
    {
        return [
            'feed' => array_merge([
                'type' => $type,
            ], $meta),
        ];
    }

    private function shouldUseFastStartLatestFeed(User $user, string $type, array $filter, int $page): bool
    {
        if($type !== self::TYPE_FOR_YOU || $page !== 1 || data_get_integer($filter, 'onset', 0) > 0) {
            return false;
        }

        $refreshReason = strtolower(substr(trim((string) data_get($filter, 'refresh_reason', '')), 0, 32));

        if(! in_array($refreshReason, ['initial', 'open', 'warm', 'resume', 'return', 'home_tap', 'pull'], true)) {
            return false;
        }

        if($this->wantsFastStart($filter)) {
            return true;
        }

        return ! $this->hasPersonalizationSignals($user);
    }

    private function wantsFastStart(array $filter): bool
    {
        return filter_var(data_get($filter, 'fast_start', false), FILTER_VALIDATE_BOOLEAN);
    }

    private function hasPersonalizationSignals(User $user): bool
    {
        if(DB::table(Table::FOLLOWS)
            ->where('follower_id', $user->id)
            ->where('status', FollowStatus::FOLLOWING->value)
            ->exists()) {
            return true;
        }

        if($user->interestScores()->where('score', '>', 0)->exists()) {
            return true;
        }

        return DB::table(Table::FEED_EVENTS)
            ->where('user_id', $user->id)
            ->exists();
    }

    private function latestFeedPosts(User $user, string $type, array $filter, int $perPage, int $page): Collection
    {
        if($type === self::TYPE_FOR_YOU && $page === 1 && data_get_integer($filter, 'onset', 0) === 0) {
            $ids = $this->latestFastStartIds($user, $filter, CandidateGenerationService::DEFAULT_CANDIDATE_LIMIT);

            return $this->postsFromFastStartIds($user, array_slice($ids, 0, $perPage));
        }

        return collect($this->candidateGenerationService
            ->latestQuery($user, $filter)
            ->simplePaginateManual($perPage, $page)
            ->items());
    }

    private function latestFastStartIds(User $user, array $filter, int $limit, bool $allowSeenFallback = true): array
    {
        $limit = max(1, $limit);
        $ids = [];

        if($this->canUsePublicFastStartIds(self::TYPE_FOR_YOU, $filter, 1)) {
            $publicIds = $this->publicFastStartPostIds($limit);
            $visibleIds = $this->candidateGenerationService->visibleHomePostIds($user, $publicIds);
            $visibleLookup = array_fill_keys(array_map('intval', $visibleIds), true);
            foreach(array_unique(array_map('intval', $publicIds)) as $id) {
                if(isset($visibleLookup[$id])) $ids[] = $id;
            }
        }

        $query = $this->candidateGenerationService->latestQuery($user, $filter);
        $missing = max(0, $limit - count($ids));
        // Keep the recent-seen cycle intact while any unseen item remains.
        // Refill from older exposures only after the unseen query is exhausted.
        if($missing > 0) {
            $freshQuery = clone $query;
            if(!empty($ids)) $freshQuery->whereNotIn('id', $ids);
            $ids = [...$ids, ...(clone $freshQuery)
                ->select('id')->limit($missing)->toBase()->pluck('id')->map(fn($id) => (int) $id)->all()];
        }

        $missing = max(0, $limit - count($ids));
        // Fill a short page immediately from the least-recently-seen inventory,
        // even when a few unseen posts remain. Otherwise a feed with (say) two
        // unseen items and a page size of twenty would permanently return two.
        if($allowSeenFallback && $missing > 0) {
            $excluded = array_values(array_unique(array_merge(
                (array) ($filter['resume_post_ids'] ?? []), $ids
            )));
            $refill = $this->candidateGenerationService->latestQuery($user, array_merge($filter, [
                'type' => self::TYPE_FOR_YOU,
                'allow_seen_fallback' => true,
                'resume_post_ids' => $excluded,
            ]));
            $ids = [...$ids, ...(clone $refill)->select('id')->limit($missing)->toBase()
                ->pluck('id')->map(fn($id) => (int) $id)->all()];
        }

        return array_slice(array_values(array_unique(array_map('intval', $ids))), 0, $limit);
    }

    private function canUsePublicFastStartIds(string $type, array $filter, int $page): bool
    {
        return $type === self::TYPE_FOR_YOU
            && $page === 1
            && data_get_integer($filter, 'onset', 0) === 0
            && empty($filter['resume_post_ids'])
            && $this->wantsFastStart($filter);
    }

    private function publicFastStartPostIds(int $perPage): array
    {
        $limit = max($perPage, $perPage * self::FAST_START_PUBLIC_IDS_MULTIPLIER);

        return Cache::remember(
            "timeline.feed.fast_start.public_post_ids.v1.{$limit}",
            now()->addSeconds(self::FAST_START_PUBLIC_IDS_TTL_SECONDS),
            function() use ($limit) {
                return Post::query()
                    ->active()
                    ->whereHas('user', function($query) {
                        $query->active();
                    })
                    ->orderBy('created_at', 'desc')
                    ->orderBy('id', 'desc')
                    ->limit($limit)
                    ->toBase()
                    ->pluck('id')
                    ->map(fn($postId) => (int) $postId)
                    ->all();
            }
        );
    }

    private function postsFromFastStartIds(User $user, array $postIds): Collection
    {
        $postIdOrder = array_flip($postIds);

        return $this->candidateGenerationService
            ->latestQuery($user, ['allow_seen_fallback' => true])
            ->whereIn('id', $postIds)
            ->get()
            ->sortBy(fn(Post $post) => $postIdOrder[$post->id] ?? PHP_INT_MAX)
            ->values();
    }

    private function sessionId(array $filter): ?string
    {
        $sessionId = trim((string) data_get($filter, 'session_id', ''));

        if($sessionId === '') {
            return null;
        }

        return substr($sessionId, 0, 80);
    }

    private function sessionCacheKey(User $user, string $type, string $sessionId, int $candidateLimit, string $seedHashId = ''): string
    {
        return 'timeline.feed.session.'.app(FeedPolicy::class)->cacheVersion($user).'.'.sha1(implode('|', [
            $user->id,
            $type,
            $sessionId,
            $candidateLimit,
            $seedHashId,
        ]));
    }

    private function fastStartSessionKey(User $user, string $sessionId): string
    {
        return 'timeline.feed.fast_start.session.'.app(FeedPolicy::class)->cacheVersion($user).'.'.sha1($user->id . '|' . $sessionId);
    }

    private function fastStartRankingKey(User $user, string $sessionId): string
    {
        return 'timeline.feed.fast_start.ranking.'.app(FeedPolicy::class)->cacheVersion($user).'.'.sha1($user->id . '|' . $sessionId);
    }

    private function seedHashId(array $filter): string
    {
        return substr(trim((string) data_get($filter, 'seed_hash_id', '')), 0, 80);
    }

    private function prependSeedReel(User $user, Collection $rankedPosts, string $seedHashId): Collection
    {
        if($seedHashId === '') {
            return $rankedPosts;
        }

        $seedPost = $this->candidateGenerationService->seedReelPost($user, $seedHashId);

        if(empty($seedPost)) {
            return $rankedPosts;
        }

        $existing = $rankedPosts->firstWhere('id', $seedPost->id);

        if($existing) {
            $seedPost = $existing;
        }
        else {
            $seedPost->setAttribute('ranking_score', 9999.0);
            $seedPost->setAttribute('ranking_signals', [
                'seed_reel' => 1.0,
            ]);
        }

        return collect([$seedPost])
            ->merge($rankedPosts->reject(fn(Post $post) => (int) $post->id === (int) $seedPost->id))
            ->values();
    }

    private function cacheableRanking(Collection $posts): array
    {
        return $posts->mapWithKeys(function(Post $post) {
            return [
                $post->id => [
                    'score' => (float) $post->ranking_score,
                    'signals' => $post->ranking_signals ?: [],
                    'candidate_source' => $post->candidate_source ?? null,
                    'feed_mix_bucket' => $post->feed_mix_bucket ?? null,
                    'feed_mix_slot' => $post->feed_mix_slot ?? null,
                    'ranking_reasons' => $post->ranking_reasons ?? [],
                    'ranking_version' => $post->ranking_version ?? null,
                ],
            ];
        })->all();
    }

    private function postsFromCachedRanking(User $user, string $type, array $ranking): Collection
    {
        $ids = array_map('intval', array_keys($ranking));

        if(empty($ids)) {
            return collect();
        }

        // A cached ranking is an immutable session snapshot. Keep its IDs valid
        // after exposure telemetry marks an already-delivered post as seen.
        $posts = $this->timed('feed-hydration', fn () => $this->candidateGenerationService->visibleRankedPosts($user, $type, $ids, false))
            ->keyBy('id');

        return collect($ids)->map(function(int $postId) use ($posts, $ranking) {
            $post = $posts->get($postId);

            if(empty($post)) {
                return null;
            }

            $post->setAttribute('ranking_score', (float) data_get($ranking, "{$postId}.score", 0));
            $post->setAttribute('ranking_signals', data_get($ranking, "{$postId}.signals", []));
            $post->setAttribute('candidate_source', data_get($ranking, "{$postId}.candidate_source"));
            $post->setAttribute('feed_mix_bucket', data_get($ranking, "{$postId}.feed_mix_bucket"));
            $post->setAttribute('feed_mix_slot', data_get($ranking, "{$postId}.feed_mix_slot"));
            $post->setAttribute('ranking_reasons', data_get($ranking, "{$postId}.ranking_reasons", []));
            $post->setAttribute('ranking_version', data_get($ranking, "{$postId}.ranking_version"));

            return $post;
        })->filter()->values();
    }

    private function timed(string $stage, callable $work): mixed
    {
        $started = hrtime(true);
        try {
            return $work();
        } finally {
            $spans = request()->attributes->get('feed_timing', []);
            $spans[$stage] = ($spans[$stage] ?? 0) + (hrtime(true) - $started) / 1e6;
            request()->attributes->set('feed_timing', $spans);
        }
    }

    private function mixStats(Collection $posts): array
    {
        return [
            'buckets' => $posts
                ->groupBy(fn(Post $post) => (string) ($post->feed_mix_bucket ?? 'unknown'))
                ->map(fn(Collection $items) => $items->count())
                ->all(),
            'sources' => $posts
                ->groupBy(fn(Post $post) => (string) ($post->candidate_source ?? 'unknown'))
                ->map(fn(Collection $items) => $items->count())
                ->all(),
        ];
    }

    private function logFeedServed(User $user, string $type, array $filter, int $page, int $perPage, int $candidateCount, Collection $rankedPosts, Collection $pagePosts, array $mixStats, array $snapshot): void
    {
        Log::channel('timeline')->info('feed.served', [
            'user_id' => $user->id,
            'type' => $type,
            'page' => $page,
            'per_page' => $perPage,
            'session_id' => $this->sessionId($filter),
            'refresh_reason' => data_get($filter, 'refresh_reason'),
            'candidate_count' => $candidateCount,
            'ranked_count' => $rankedPosts->count(),
            'page_post_ids' => $pagePosts->pluck('id')->map(fn($postId) => (int) $postId)->values()->all(),
            'page_sources' => $pagePosts->pluck('candidate_source')->filter()->values()->all(),
            'page_mix_buckets' => $pagePosts->pluck('feed_mix_bucket')->filter()->values()->all(),
            'mix' => $mixStats,
            'session_snapshot_size' => count(data_get($snapshot, 'post_ids', [])),
            'ranking_version' => $this->feedRankingService->rankVersion($type),
            'feed_family' => $this->feedRankingService->feedFamily($type),
        ]);
    }
}
