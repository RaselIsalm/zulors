<?php

namespace App\Services\Timeline;

use App\Database\Configs\Table;
use App\Enums\Media\MediaStatus;
use App\Enums\Media\MediaType;
use App\Enums\Post\PostType;
use App\Enums\User\FollowStatus;
use App\Models\Post;
use App\Models\PostVideoMetric;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use App\Services\Features\FeatureRolloutService;

class CandidateGenerationService
{
    public const DEFAULT_CANDIDATE_LIMIT = 150;
    public const MIN_CANDIDATE_LIMIT = 100;
    public const MAX_CANDIDATE_LIMIT = 150;

    public function __construct(
        private UserInterestService $userInterestService,
        private ?FeatureRolloutService $featureRollouts = null
    ) {
    }

    private bool $retrievingCandidates = false;

    public function getCandidates(User $user, string $type, array $filter = [], array $sessionReelIds = []): Collection
    {
        $this->retrievingCandidates = app(FeedPolicy::class)->enabled($user);
        try {
            return $this->generateCandidates($user, $type, $filter, $sessionReelIds);
        } finally {
            $this->retrievingCandidates = false;
        }
    }

    private function generateCandidates(User $user, string $type, array $filter = [], array $sessionReelIds = []): Collection
    {
        $limit = $this->candidateLimit(data_get_integer($filter, 'candidate_limit', self::DEFAULT_CANDIDATE_LIMIT));
        $onset = data_get_integer($filter, 'onset', 0);

        if($type === FeedService::TYPE_FOLLOWING) {
            $query = $this->baseTimelineQuery($user, $onset, $type);
            $this->applyFeedType($query, $user, $type);

            return $this->tagCandidateSource(
                $this->orderByRecencyAndEngagement($query, $type)
                ->limit($limit)
                ->get(),
                'followed'
            );
        }

        return $this->forYouCandidates($user, $onset, $limit, $type, $sessionReelIds);
    }

    public function latestQuery(User $user, array $filter = []): Builder
    {
        $type = data_get($filter, 'type', FeedService::TYPE_FOR_YOU);
        $allowSeenFallback = filter_var(data_get($filter, 'allow_seen_fallback', false), FILTER_VALIDATE_BOOLEAN);
        $query = $this->baseTimelineQuery(
            $user,
            data_get_integer($filter, 'onset', 0),
            $type,
            true,
            !($type === FeedService::TYPE_FOR_YOU && $allowSeenFallback)
        );
        $this->applyFeedType($query, $user, $type);

        $query->when(!empty($filter['resume_post_ids']), fn ($q) => $q->whereNotIn('id', $filter['resume_post_ids']));

        if($type === FeedService::TYPE_FOR_YOU) {
            $seenRow = fn (string $column) => DB::table('feed_seen_summaries as feed_seen_rank')
                ->select($column)
                ->whereColumn('feed_seen_rank.post_id', Table::POSTS.'.id')
                ->where('feed_seen_rank.user_id', $user->id)
                ->limit(1);

            // During legacy event backfill, use the event timestamp when a
            // summary row has not been projected yet. Otherwise every legacy
            // exposure has a NULL timestamp and newest content would be served
            // before older, less recently viewed inventory.
            if($allowSeenFallback && !config('feed.seen_once_backfill_complete')) {
                $summarySeenAt = $seenRow('last_seen_at');
                $legacySeenAt = DB::table(Table::FEED_EVENTS.' as feed_seen_legacy')
                    ->selectRaw('MAX(feed_seen_legacy.created_at)')
                    ->whereColumn('feed_seen_legacy.post_id', Table::POSTS.'.id')
                    ->where('feed_seen_legacy.user_id', $user->id)
                    ->whereIn('feed_seen_legacy.event_type', FeedTelemetryService::SEEN_EVENT_TYPES);
                $query->orderByRaw(
                    'COALESCE(('.$summarySeenAt->toSql().'), ('.$legacySeenAt->toSql().')) ASC',
                    [...$summarySeenAt->getBindings(), ...$legacySeenAt->getBindings()]
                );
            }
            else {
                $query->orderBy($seenRow('last_seen_at'));
            }

            $query->orderBy($seenRow('exposures_count'))
                ->orderByDesc('created_at')
                ->orderByDesc('comments_count')
                ->orderByDesc('bookmarks_count')
                ->orderByDesc('shares_count')
                ->orderByDesc('views_count')
                ->orderByDesc('id');

            return $query;
        }

        return $query->orderBy('created_at', 'desc')->orderBy('id', 'desc');
    }

    public function visibleRankedPosts(User $user, string $type, array $ids, bool $excludeRecentlySeen = true): Collection
    {
        $query = $this->baseTimelineQuery($user, 0, $type, false, $excludeRecentlySeen);
        $this->applyFeedType($query, $user, $type);

        return $query
            ->when($type === FeedService::TYPE_REELS, fn($query) => $this->excludeSelected($query, $this->feedbackSuppressedReelIds($user)))
            ->whereIn('id', $ids)
            ->get();
    }

    public function visibleHomePostIds(User $user, array $ids): array
    {
        return $this->visiblePostIds($user, FeedService::TYPE_FOR_YOU, $ids);
    }

    public function visiblePostIds(User $user, string $type, array $ids): array
    {
        $query = $this->baseTimelineQuery($user, 0, $type, false);
        $this->applyFeedType($query, $user, $type);
        if($type === FeedService::TYPE_REELS) $this->excludeSelected($query, $this->feedbackSuppressedReelIds($user));
        return $query
            ->whereIn('id', $ids)
            ->select('id')
            ->toBase()
            ->pluck('id')
            ->map(fn($id) => (int) $id)
            ->all();
    }

    public function compactReelCandidates(User $user, array $excluded): Collection
    {
        $type = FeedService::TYPE_REELS;
        $excluded = $this->mergeExcludedIds($excluded, $this->feedbackSuppressedReelIds($user));
        $seen = $this->mergeExcludedIds($excluded, $this->recentlySeenReelIds($user));
        $selected = collect();

        $this->appendCandidates($selected, $this->followedCandidates(
            $user, 0, $this->followedAuthorIds($user), $seen, 8, $type
        ));
        $this->appendCandidates($selected, $this->interestCandidates(
            $user, 0, $this->positiveUserTopics($user), $this->mergeExcludedIds($seen, $this->selectedIds($selected)), 8, $type
        ));

        $country = (string) $user->country;
        $language = (string) $user->language;
        $discoveryExcluded = $this->mergeExcludedIds($seen, $this->selectedIds($selected));
        $global = array_slice(array_diff($this->reelDiscoveryPool('', ''), $discoveryExcluded), 0, 20);
        $regional = $country !== '' || $language !== ''
            ? array_slice(array_diff($this->reelDiscoveryPool($country, $language), $discoveryExcluded), 0, 20)
            : [];
        $ids = $this->interleaveDiscoveryIds($regional, $global);
        $visible = $this->visibleRankedPosts($user, $type, $ids)->keyBy('id');
        $discovery = collect($ids)->map(fn ($id) => $visible->get($id))->filter()->values();
        $this->appendCandidates($selected, $this->tagCandidateSource(
            $discovery,
            'cached_discovery'
        ));

        if($selected->count() < 8) {
            $this->appendCandidates($selected, $this->recentCandidates(
                $user, 0, $this->mergeExcludedIds($seen, $this->selectedIds($selected)), 12, $type, 'fresh_exploration'
            ));
        }

        return $selected->unique('id')->take(36)->values();
    }

    public function compactReelContinuation(User $user, array $excluded, ?int $beforeId): Collection
    {
        $query = $this->baseTimelineQuery($user, 0, FeedService::TYPE_REELS);
        $this->excludeSelected($query, $this->mergeExcludedIds($excluded, $this->feedbackSuppressedReelIds($user)));

        return $this->tagCandidateSource($query
            ->when($beforeId !== null, fn (Builder $posts) => $posts->where('id', '<', $beforeId))
            ->orderByDesc('id')->limit(36)->get(), 'recent_continuation');
    }

    /** Shared discovery pools contain only IDs. Viewer filters are applied on every read. */
    public function reelDiscoveryPool(string $country, string $language): array
    {
        $key = 'timeline.reels.discovery.v1.'.sha1($country.'|'.$language);

        return Cache::flexible($key, [120, 600], function () use ($country, $language) {
            $query = Post::active()->whereHas('user', fn (Builder $user) => $user
                ->active()
                ->when($country !== '', fn (Builder $authors) => $authors->where('country', $country)));
            $query->when($language !== '', fn (Builder $posts) => $posts
                ->where(fn (Builder $localized) => $localized->where('text_language', $language)
                    ->orWhereHas('user', fn (Builder $authors) => $authors->where('language', $language))));
            $this->applyReelsFilter($query);

            $recent = (clone $query)->latest('id')->limit(60)->pluck('id')->all();
            $popular = $query->where('created_at', '>=', now()->subDays(14))
                ->orderByDesc('views_count')->orderByDesc('id')->limit(60)->pluck('id')->all();

            return $this->interleaveDiscoveryIds($recent, $popular);
        });
    }

    private function interleaveDiscoveryIds(array $first, array $second): array
    {
        return array_values(array_unique(array_filter(array_merge(...array_map(
            static fn ($left, $right) => [$left, $right], $first, $second
        )))));
    }

    public function candidateLimit(int $limit): int
    {
        return max(self::MIN_CANDIDATE_LIMIT, min(self::MAX_CANDIDATE_LIMIT, $limit));
    }

    public function seedReelPost(User $user, string $hashId): ?Post
    {
        $hashId = trim($hashId);

        if($hashId === '') {
            return null;
        }

        return $this->baseTimelineQuery($user, 0, FeedService::TYPE_REELS, false)
            ->whereHashId($hashId)
            ->first();
    }

    private function baseTimelineQuery(
        User $user,
        int $onset,
        string $type = '',
        bool $shortReelsOnly = true,
        bool $excludeRecentlySeen = true
    ): Builder
    {
        $query = Post::timelineFormatPosts(false, $type !== FeedService::TYPE_REELS)
            ->with('topics')
            ->with('videoMetric')
            ->with('user.safetyScore')
            ->withCount('reports')
            ->when($onset, function($query) use ($onset) {
                $query->where('id', '>', $onset);
            })
            ->when((! $user->isRoot()), function($query) use ($user) {
                $query->where(function($query) use ($user) {
                    $query->where('user_id', $user->id)->orWhereHas('user', function($u) {
                        $u->active();
                    });
                });
            })
            ->whereNotIn('user_id', function($query) use ($user) {
                $query->select('blocked_id')->from(Table::BLOCKS)->where('blocker_id', $user->id);
            })
            ->whereNotIn('user_id', function($query) use ($user) {
                $query->select('blocker_id')->from(Table::BLOCKS)->where('blocked_id', $user->id);
            })
            ->whereNotIn('user_id', function($query) use ($user) {
                $query->select('muted_id')->from(Table::MUTES)->where('muter_id', $user->id);
            });

        if($type === FeedService::TYPE_REELS) {
            $this->applyReelsFilter($query, $shortReelsOnly);
        }
        elseif($type === FeedService::TYPE_FOR_YOU && $excludeRecentlySeen) {
            app(FeedSeenService::class)->excludeHomeSeen($query, $user->id);
        }

        if ($this->retrievingCandidates) {
            $query->setEagerLoads([])->with([
                'topics', 'videoMetric', 'user.safetyScore',
                'reactions:id,reactable_type,reactable_id,reactions_count,users',
                'media:id,mediaable_type,mediaable_id,type,metadata',
            ]);
        }
        return app(FeedPolicy::class)->apply($query, $user);
    }

    private function applyFeedType(Builder $query, User $user, string $type): void
    {
        if($type === FeedService::TYPE_FOLLOWING) {
            $query->whereIn('user_id', function($query) use ($user) {
                $query->select('following_id')
                    ->from(Table::FOLLOWS)
                    ->where('follower_id', $user->id)
                    ->where('status', FollowStatus::FOLLOWING->value);
            });
        }
    }

    private function forYouCandidates(User $user, int $onset, int $limit, string $type = FeedService::TYPE_FOR_YOU, array $sessionReelIds = []): Collection
    {
        if($type === FeedService::TYPE_REELS && $this->isReelsRankingV2Enabled()) {
            return $this->reelsV2Candidates($user, $onset, $limit, $sessionReelIds);
        }

        if($type === FeedService::TYPE_FOR_YOU && ($this->isHomeRankingV2Enabled() || app(FeedPolicy::class)->enabled($user))) {
            return $this->homeV2Candidates($user, $onset, $limit);
        }

        $selected = collect();
        $followedAuthorIds = $this->followedAuthorIds($user);
        $userTopics = $this->positiveUserTopics($user);
        $mix = $this->candidateMixForType($type);
        $seenExcludeIds = match($type) {
            FeedService::TYPE_REELS => $this->recentlySeenReelIds($user),
            default => [],
        };
        $feedbackExcludeIds = $type === FeedService::TYPE_REELS
            ? $this->mergeExcludedIds($this->feedbackSuppressedReelIds($user), $sessionReelIds)
            : [];
        $baselineExcludeIds = $this->mergeExcludedIds($seenExcludeIds, $feedbackExcludeIds);

        $this->appendCandidates($selected, $this->followedCandidates(
            $user,
            $onset,
            $followedAuthorIds,
            $this->mergeExcludedIds([], $baselineExcludeIds),
            (int) ceil($limit * $mix['followed']),
            $type,
            'followed'
        ));
        $this->appendCandidates($selected, $this->interestCandidates(
            $user,
            $onset,
            $userTopics,
            $this->mergeExcludedIds($this->selectedIds($selected), $baselineExcludeIds),
            (int) ceil($limit * $mix['interest']),
            $type,
            'interest'
        ));
        $this->appendCandidates($selected, $this->recentCandidates(
            $user,
            $onset,
            $this->mergeExcludedIds($this->selectedIds($selected), $baselineExcludeIds),
            (int) ceil($limit * $mix['recent']),
            $type,
            'recent'
        ));
        $this->appendCandidates($selected, $this->oldGoodCandidates(
            $user,
            $onset,
            $this->mergeExcludedIds($this->selectedIds($selected), $baselineExcludeIds),
            $limit - $selected->count(),
            $type,
            'old_good'
        ));

        if($selected->count() < $limit) {
            $this->appendCandidates($selected, $this->recentCandidates(
                $user,
                $onset,
                $this->mergeExcludedIds($this->selectedIds($selected), $baselineExcludeIds),
                $limit - $selected->count(),
                $type,
                'recent'
            ));
        }

        if($type === FeedService::TYPE_REELS && $selected->count() < $limit) {
            $this->appendCandidates($selected, $this->oldGoodCandidates(
                $user,
                $onset,
                $this->mergeExcludedIds($this->selectedIds($selected), $feedbackExcludeIds),
                $limit - $selected->count(),
                $type,
                'old_good'
            ));
        }

        return $selected->unique('id')->take($limit)->values();
    }

    private function homeV2Candidates(User $user, int $onset, int $limit): Collection
    {
        $selected = collect();
        $followedAuthorIds = $this->followedAuthorIds($user);
        $interactedAuthorIds = $this->interactedAuthorIds($user);
        $userTopics = $this->positiveUserTopics($user);
        // Home seen posts are excluded directly in the indexed base query so the
        // full history never needs to be loaded into PHP or truncated to a limit.
        $recentSeenPostIds = [];
        $isColdUser = ! $this->hasWarmSignals($followedAuthorIds, $interactedAuthorIds, $userTopics);

        if($isColdUser) {
            $this->appendCandidates($selected, $this->recentCandidates($user, $onset, $recentSeenPostIds, (int) ceil($limit * 0.50), FeedService::TYPE_FOR_YOU, 'recent_safe'));
            $this->appendCandidates($selected, $this->popularCandidates($user, $onset, $this->mergeExcludedIds($this->selectedIds($selected), $recentSeenPostIds), (int) ceil($limit * 0.30), FeedService::TYPE_FOR_YOU, 'popular_general'));
            $this->appendCandidates($selected, $this->explorationCandidates($user, $onset, $this->mergeExcludedIds($this->selectedIds($selected), $recentSeenPostIds), $limit - $selected->count(), FeedService::TYPE_FOR_YOU, 'exploration'));

            if($selected->count() < $limit) {
                $this->appendCandidates($selected, $this->recentCandidates($user, $onset,
                    $this->mergeExcludedIds($this->selectedIds($selected), $recentSeenPostIds),
                    $limit - $selected->count(), FeedService::TYPE_FOR_YOU, 'recent_fallback'));
            }

            return $selected->unique('id')->take($limit)->values();
        }

        $v3 = app(FeedPolicy::class)->enabled($user);
        $this->appendCandidates($selected, $this->followedCandidates($user, $onset, $followedAuthorIds, $recentSeenPostIds, (int) ceil($limit * ($v3 ? 0.60 : 0.45)), FeedService::TYPE_FOR_YOU, 'followed'));
        $this->appendCandidates($selected, $this->authorAffinityCandidates($user, $onset, $interactedAuthorIds, $this->mergeExcludedIds($this->selectedIds($selected), $recentSeenPostIds), (int) ceil($limit * ($v3 ? 0.10 : 0.20)), FeedService::TYPE_FOR_YOU, 'interacted_author'));
        $this->appendCandidates($selected, $this->interestCandidates($user, $onset, $userTopics, $this->mergeExcludedIds($this->selectedIds($selected), $recentSeenPostIds), (int) ceil($limit * 0.15), FeedService::TYPE_FOR_YOU, 'topic_match'));
        $this->appendCandidates($selected, $this->recentCandidates($user, $onset, $this->mergeExcludedIds($this->selectedIds($selected), $recentSeenPostIds), (int) ceil($limit * 0.10), FeedService::TYPE_FOR_YOU, 'fresh_exploration'));
        $this->appendCandidates($selected, $this->oldGoodCandidates($user, $onset, $this->mergeExcludedIds($this->selectedIds($selected), $recentSeenPostIds), $limit - $selected->count(), FeedService::TYPE_FOR_YOU, 'old_good_recovery'));

        if($selected->count() < $limit) {
            $this->appendCandidates($selected, $this->explorationCandidates($user, $onset, $this->mergeExcludedIds($this->selectedIds($selected), $recentSeenPostIds), $limit - $selected->count(), FeedService::TYPE_FOR_YOU, 'fresh_exploration'));
        }

        if($selected->count() < $limit) {
            $this->appendCandidates($selected, $this->recentCandidates($user, $onset,
                $this->mergeExcludedIds($this->selectedIds($selected), $recentSeenPostIds),
                $limit - $selected->count(), FeedService::TYPE_FOR_YOU, 'recent_fallback'));
        }

        return $selected->unique('id')->take($limit)->values();
    }

    private function reelsV2Candidates(User $user, int $onset, int $limit, array $sessionReelIds): Collection
    {
        $selected = collect();
        $followedAuthorIds = $this->followedAuthorIds($user);
        $affinityAuthorIds = $this->interactedAuthorIds($user, 24);
        $userTopics = $this->positiveUserTopics($user);
        $seenExcludeIds = $this->recentlySeenReelIds($user);
        $feedbackExcludeIds = $this->mergeExcludedIds($this->feedbackSuppressedReelIds($user), $sessionReelIds);
        $baselineExcludeIds = $this->mergeExcludedIds($seenExcludeIds, $feedbackExcludeIds);

        $this->appendCandidates($selected, $this->authorAffinityCandidates($user, $onset, $affinityAuthorIds, $baselineExcludeIds, (int) ceil($limit * 0.26), FeedService::TYPE_REELS, 'affinity_creators'));
        $this->appendCandidates($selected, $this->interestCandidates($user, $onset, $userTopics, $this->mergeExcludedIds($this->selectedIds($selected), $baselineExcludeIds), (int) ceil($limit * 0.22), FeedService::TYPE_REELS, 'topic_match'));
        $this->appendCandidates($selected, $this->highRetentionCandidates($user, $onset, $this->mergeExcludedIds($this->selectedIds($selected), $baselineExcludeIds), (int) ceil($limit * 0.22), 'high_retention_unseen'));
        $this->appendCandidates($selected, $this->followedCandidates($user, $onset, $followedAuthorIds, $this->mergeExcludedIds($this->selectedIds($selected), $baselineExcludeIds), (int) ceil($limit * 0.14), FeedService::TYPE_REELS, 'followed_creators'));
        $this->appendCandidates($selected, $this->explorationCandidates($user, $onset, $this->mergeExcludedIds($this->selectedIds($selected), $baselineExcludeIds), (int) ceil($limit * 0.10), FeedService::TYPE_REELS, 'exploration'));
        $this->appendCandidates($selected, $this->oldGoodCandidates($user, $onset, $this->mergeExcludedIds($this->selectedIds($selected), $baselineExcludeIds), $limit - $selected->count(), FeedService::TYPE_REELS, 'recovery_diversity'));

        if($selected->count() < $limit) {
            $this->appendCandidates($selected, $this->recentCandidates($user, $onset,
                $this->mergeExcludedIds($this->selectedIds($selected), $baselineExcludeIds),
                $limit - $selected->count(), FeedService::TYPE_REELS, 'fresh_exploration'));
        }

        return $selected->unique('id')->take($limit)->values();
    }

    private function followedCandidates(User $user, int $onset, array $followedAuthorIds, array $excludeIds, int $limit, string $type, string $source = 'followed'): Collection
    {
        if(empty($followedAuthorIds) || $limit <= 0) {
            return collect();
        }

        $query = $this->baseTimelineQuery($user, $onset, $type)
            ->whereIn('user_id', $followedAuthorIds);

        $this->excludeSelected($query, $excludeIds);

        return $this->tagCandidateSource(
            $this->orderByRecencyAndEngagement($query, $type)->limit($limit)->get(),
            $source
        );
    }

    private function interestCandidates(User $user, int $onset, array $topics, array $excludeIds, int $limit, string $type, string $source = 'interest'): Collection
    {
        if(empty($topics) || $limit <= 0) {
            return collect();
        }

        $query = $this->baseTimelineQuery($user, $onset, $type)
            ->whereHas('topics', function($query) use ($topics) {
                $query->whereIn('topic', $topics);
            });

        $this->excludeSelected($query, $excludeIds);

        return $this->tagCandidateSource(
            $this->orderByRecencyAndEngagement($query, $type)->limit($limit)->get(),
            $source
        );
    }

    private function recentCandidates(User $user, int $onset, array $excludeIds, int $limit, string $type, string $source = 'recent'): Collection
    {
        if($limit <= 0) {
            return collect();
        }

        $query = $this->baseTimelineQuery($user, $onset, $type);
        $this->excludeSelected($query, $excludeIds);

        return $this->tagCandidateSource(
            $this->orderByRecencyAndEngagement($query, $type)->limit($limit)->get(),
            $source
        );
    }

    private function oldGoodCandidates(User $user, int $onset, array $excludeIds, int $limit, string $type, string $source = 'old_good'): Collection
    {
        if($limit <= 0) {
            return collect();
        }

        $query = $this->baseTimelineQuery($user, $onset, $type)
            ->where('created_at', '<=', now()->subDay());

        $this->excludeSelected($query, $excludeIds);

        return $this->tagCandidateSource(
            $this->orderByEngagement($query, $type)->limit($limit)->get(),
            $source
        );
    }

    private function popularCandidates(User $user, int $onset, array $excludeIds, int $limit, string $type, string $source): Collection
    {
        if($limit <= 0) {
            return collect();
        }

        $query = $this->baseTimelineQuery($user, $onset, $type)
            ->where('created_at', '>=', now()->subDays(10));

        $this->excludeSelected($query, $excludeIds);

        return $this->tagCandidateSource(
            $this->orderByEngagement($query, $type)->limit($limit)->get(),
            $source
        );
    }

    private function explorationCandidates(User $user, int $onset, array $excludeIds, int $limit, string $type, string $source): Collection
    {
        if($limit <= 0) {
            return collect();
        }

        $query = $this->baseTimelineQuery($user, $onset, $type)
            ->where('created_at', '>=', now()->subDays(7));

        $this->excludeSelected($query, $excludeIds);

        return $this->tagCandidateSource(
            $this->orderByRecencyAndEngagement($query, $type)->limit($limit)->get(),
            $source
        );
    }

    private function authorAffinityCandidates(User $user, int $onset, array $authorIds, array $excludeIds, int $limit, string $type, string $source): Collection
    {
        if(empty($authorIds) || $limit <= 0) {
            return collect();
        }

        $query = $this->baseTimelineQuery($user, $onset, $type)
            ->whereIn('user_id', $authorIds);

        $this->excludeSelected($query, $excludeIds);

        return $this->tagCandidateSource(
            $this->orderByRecencyAndEngagement($query, $type)->limit($limit)->get(),
            $source
        );
    }

    private function highRetentionCandidates(User $user, int $onset, array $excludeIds, int $limit, string $source): Collection
    {
        if($limit <= 0) {
            return collect();
        }

        $query = $this->baseTimelineQuery($user, $onset, FeedService::TYPE_REELS)
            ->where('created_at', '>=', now()->subDays(14));

        $this->excludeSelected($query, $excludeIds);

        return $this->tagCandidateSource(
            $this->orderByEngagement($query, FeedService::TYPE_REELS)->limit($limit)->get(),
            $source
        );
    }

    private function appendCandidates(Collection $selected, Collection $candidates): void
    {
        $existingIds = $this->selectedIds($selected);

        $candidates->each(function(Post $post) use ($selected, &$existingIds) {
            if(! in_array((int) $post->id, $existingIds, true)) {
                $selected->push($post);
                $existingIds[] = (int) $post->id;
            }
        });
    }

    private function selectedIds(Collection $selected): array
    {
        return $selected->pluck('id')->map(fn($id) => (int) $id)->all();
    }

    private function mergeExcludedIds(array $left, array $right): array
    {
        return collect($left)
            ->merge($right)
            ->map(fn($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    private function excludeSelected(Builder $query, array $excludeIds): void
    {
        if(! empty($excludeIds)) {
            $query->whereIntegerNotInRaw('id', $excludeIds);
        }
    }

    private function followedAuthorIds(User $user): array
    {
        return collect(\Illuminate\Support\Facades\DB::table(Table::FOLLOWS)
            ->where('follower_id', $user->id)
            ->where('status', FollowStatus::FOLLOWING->value)
            ->pluck('following_id'))
            ->map(fn($id) => (int) $id)
            ->all();
    }

    private function positiveUserTopics(User $user): array
    {
        return $user->interestScores()
            ->where('topic', 'not like', '%:%')
            ->where('score', '>', 0)
            ->orderByDesc('score')
            ->limit(12)
            ->pluck('topic')
            ->all();
    }

    private function interactedAuthorIds(User $user, int $limit = 18): array
    {
        $authorIds = collect($this->userInterestService->topPositiveAffinityValues($user, 'author:', $limit))
            ->map(fn($authorId) => (int) $authorId)
            ->filter()
            ->unique()
            ->values();

        if($authorIds->isNotEmpty()) {
            return $authorIds->all();
        }

        return DB::table(Table::FEED_EVENTS)
            ->join(Table::POSTS, Table::POSTS . '.id', '=', Table::FEED_EVENTS . '.post_id')
            ->where(Table::FEED_EVENTS . '.user_id', $user->id)
            ->whereIn(Table::FEED_EVENTS . '.event_type', FeedTelemetryService::SEEN_EVENT_TYPES)
            ->where(Table::FEED_EVENTS . '.created_at', '>=', now()->subDays(45))
            ->groupBy(Table::POSTS . '.user_id')
            ->orderByRaw('COUNT(*) DESC')
            ->limit($limit)
            ->pluck(Table::POSTS . '.user_id')
            ->map(fn($authorId) => (int) $authorId)
            ->all();
    }

    public function recentlySeenReelIds(User $user): array
    {
        if (app(FeedPolicy::class)->enabled($user) && config('feed.seen_backfill_complete')) {
            return app(FeedSeenService::class)->recentIds($user->id);
        }

        return DB::table(Table::FEED_EVENTS)
            ->select('post_id', DB::raw('MAX(created_at) as last_seen_at'))
            ->where('user_id', $user->id)
            ->whereNotNull('post_id')
            ->whereIn('event_type', FeedTelemetryService::SEEN_EVENT_TYPES)
            ->where('created_at', '>=', now()->subHours((int) config('feed.seen_cooldown_hours', 24)))
            ->groupBy('post_id')
            ->orderByDesc('last_seen_at')
            ->limit(10000)
            ->pluck('post_id')
            ->map(fn($id) => (int) $id)
            ->all();
    }

    public function recentlySeenPostIds(User $user): array
    {
        if (app(FeedPolicy::class)->enabled($user) && config('feed.seen_backfill_complete')) {
            return app(FeedSeenService::class)->recentIds($user->id);
        }

        return DB::table(Table::FEED_EVENTS)
            ->select('post_id', DB::raw('MAX(created_at) as last_seen_at'))
            ->where('user_id', $user->id)
            ->whereNotNull('post_id')
            ->whereIn('event_type', FeedTelemetryService::SEEN_EVENT_TYPES)
            ->where('created_at', '>=', now()->subHours(24))
            ->groupBy('post_id')
            ->orderByDesc('last_seen_at')
            ->limit(900)
            ->pluck('post_id')
            ->map(fn($id) => (int) $id)
            ->all();
    }

    private function feedbackSuppressedReelIds(User $user): array
    {
        return DB::table(Table::FEED_EVENTS)
            ->select('post_id', DB::raw('MAX(created_at) as last_feedback_at'))
            ->where('user_id', $user->id)
            ->whereNotNull('post_id')
            ->whereIn('event_type', FeedTelemetryService::FEEDBACK_EVENT_TYPES)
            ->where('created_at', '>=', now()->subDays(120))
            ->groupBy('post_id')
            ->orderByDesc('last_feedback_at')
            ->limit(1000)
            ->pluck('post_id')
            ->map(fn($id) => (int) $id)
            ->all();
    }

    private function orderByRecencyAndEngagement(Builder $query, string $type = ''): Builder
    {
        if($type === FeedService::TYPE_REELS) {
            $this->orderByReelsWatchQuality($query);
        }

        return $query
            ->orderBy('created_at', 'desc')
            ->orderBy('comments_count', 'desc')
            ->orderBy('bookmarks_count', 'desc')
            ->orderBy('shares_count', 'desc')
            ->orderBy('views_count', 'desc')
            ->orderBy('id', 'desc');
    }

    private function orderByEngagement(Builder $query, string $type = ''): Builder
    {
        if($type === FeedService::TYPE_REELS) {
            $this->orderByReelsWatchQuality($query);
        }

        return $query
            ->orderBy('comments_count', 'desc')
            ->orderBy('bookmarks_count', 'desc')
            ->orderBy('shares_count', 'desc')
            ->orderBy('views_count', 'desc')
            ->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc');
    }

    private function orderByReelsWatchQuality(Builder $query): Builder
    {
        return $query
            ->orderByDesc(PostVideoMetric::query()
                ->select('intelligence_score')
                ->whereColumn(Table::POST_VIDEO_METRICS . '.post_id', Table::POSTS . '.id')
                ->limit(1))
            ->orderByDesc(PostVideoMetric::query()
                ->select('avg_completion_rate')
                ->whereColumn(Table::POST_VIDEO_METRICS . '.post_id', Table::POSTS . '.id')
                ->limit(1))
            ->orderByDesc(PostVideoMetric::query()
                ->select('rewatch_rate')
                ->whereColumn(Table::POST_VIDEO_METRICS . '.post_id', Table::POSTS . '.id')
                ->limit(1));
    }

    private function applyReelsFilter(Builder $query, bool $shortOnly = true): void
    {
        $query
            ->where('type', PostType::VIDEO->value)
            ->whereHas('media', function($mediaQuery) use ($shortOnly) {
                $mediaQuery
                    ->where('type', MediaType::VIDEO->value)
                    ->where('status', MediaStatus::PROCESSED->value)
                    ->when($shortOnly && config('post.reels_max_duration_seconds') > 0,
                        fn($media) => $media->where(fn($duration) => $duration
                            ->whereNull('metadata->duration_seconds')
                            ->orWhere('metadata->duration_seconds', '<=', config('post.reels_max_duration_seconds'))));
            });
    }

    private function candidateMixForType(string $type): array
    {
        if($type === FeedService::TYPE_REELS) {
            return [
                'followed' => 0.30,
                'interest' => 0.25,
                'recent' => 0.15,
            ];
        }

        return [
            'followed' => 0.65,
            'interest' => 0.15,
            'recent' => 0.10,
        ];
    }

    private function tagCandidateSource(Collection $posts, string $source): Collection
    {
        return $posts->map(function(Post $post) use ($source) {
            $post->setAttribute('candidate_source', $source);
            if ($this->retrievingCandidates) $post->setAttribute('feed_compact_candidate', true);

            return $post;
        });
    }

    private function hasWarmSignals(array $followedAuthorIds, array $interactedAuthorIds, array $userTopics): bool
    {
        return ! empty($followedAuthorIds) || ! empty($interactedAuthorIds) || ! empty($userTopics);
    }

    private function isHomeRankingV2Enabled(): bool
    {
        return ($this->featureRollouts ?? app(FeatureRolloutService::class))->enabled('feed_ranking_v2');
    }

    private function isReelsRankingV2Enabled(): bool
    {
        return ($this->featureRollouts ?? app(FeatureRolloutService::class))->enabled('reels_ranking_v2');
    }
}
