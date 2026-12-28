<?php
/*
|--------------------------------------------------------------------------
| Zulors - The Zulors Web Application.
|--------------------------------------------------------------------------
| Author: Mansur Terla. Full-Stack Web Developer, UI/UX Designer.
| Website: www.terla.me
| E-mail: mansurtl.contact@gmail.com
| Instagram: @mansur_terla
| Telegram: @mansurtl_contact
|--------------------------------------------------------------------------
| Copyright (c)  Zulors. All rights reserved.
|--------------------------------------------------------------------------
*/

namespace App\Http\Controllers\Api\User\Timeline;

use App\Models\Post;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use App\Enums\Post\PostStatus;
use App\Http\Controllers\Controller;
use App\Services\Timeline\FeedService;
use App\Services\Features\FeatureRolloutService;
use App\Services\Timeline\FeedCursor;
use App\Services\Timeline\TimelineFollowRelationshipEnricher;
use App\Services\Timeline\CandidateGenerationService;
use App\Http\Resources\Ad\AdResource;
use App\Services\Ad\AdRelevanceSignals;
use App\Services\Ad\CampaignRelevanceRanker;
use App\Services\Ad\TargetedAdService;
use Illuminate\Support\Facades\Cache;
use App\Traits\Http\Api\SupportsApiResponses;
use App\Http\Resources\User\Timeline\TimelineResource;
use App\Http\Resources\User\Timeline\CommentCollection;
use App\Http\Resources\User\Timeline\TimelineCollection;
use App\Http\Resources\User\Overview\UserOverviewResource;
use Illuminate\Support\Arr;

class FeedController extends Controller
{
    use SupportsApiResponses;

    private const HOME_FEED_RESPONSE_CACHE_TTL_SECONDS = 60;

    private $me = null;
    private $filter = [];

    public function __construct()
    {
        $this->me = me();
    }

    public function getFeed()
    {
        $startedAt = microtime(true);
        $filter = $this->normalizedFeedFilter();
        $canUseHomeSwr = $this->canUseHomeFeedSwr($filter);
        $responseCacheKey = $canUseHomeSwr ? $this->homeFeedResponseCacheKey($filter) : null;
        $cachedResponse = $responseCacheKey ? Cache::get($responseCacheKey) : null;

        if(is_array($cachedResponse) && ! $this->cachedHomeFeedIsVisible($cachedResponse)) {
            Cache::forget($responseCacheKey);
            $cachedResponse = null;
        }

        if($canUseHomeSwr && is_array($cachedResponse) && is_array(data_get($cachedResponse, 'payload'))) {
            return $this->respondWithHomeFeed(
                $this->homeFeedPayloadForRequest($cachedResponse['payload'], $filter),
                $startedAt,
                'hit'
            );
        }

        $feedResult = app(FeedService::class)->getFeed($this->me, $filter);
        $payload = [
            'data' => $this->timelineCollectionData($feedResult->posts),
            'meta' => $feedResult->meta,
        ];
        if ($filter['reels_compact']) {
            $payload['data'] = $this->compactReelPayload($payload['data']);
        }

        if(! $canUseHomeSwr) {
            return $this->responseSuccess($this->withNativeSponsoredAd(
                $this->withTimelineFollowRelationships($payload),
                $this->nativeAdPlacement($filter),
                (int) data_get($filter, 'sponsored_ad_id', 0),
                $this->compactReelsAdSlot($filter)
            ))
                ->withHeaders([
                    'Server-Timing' => 'timeline-feed;dur=' . $this->toMilliseconds($startedAt),
                ]);
        }

        Cache::put($responseCacheKey, [
            'payload' => $payload,
        ], now()->addSeconds(self::HOME_FEED_RESPONSE_CACHE_TTL_SECONDS));

        return $this->respondWithHomeFeed($payload, $startedAt, 'miss');
    }

    private function respondWithHomeFeed(array $payload, float $startedAt, string $cacheStatus)
    {
        $payload = $this->withTimelineFollowRelationships($payload);
        $snapshotHash = $this->homeFeedSnapshotHash($payload);
        $etag = $this->formatHomeFeedEtag($snapshotHash);

        if($this->requestEtagMatches($etag)) {
            return $this->homeFeedNotModifiedResponse(
                $etag,
                $snapshotHash,
                $startedAt,
                $cacheStatus === 'miss' ? 'miss-validated' : $cacheStatus
            );
        }

        return $this->homeFeedSuccessResponse(
            $this->withNativeSponsoredAd($payload, 'feed'),
            $etag,
            $snapshotHash,
            $startedAt,
            $cacheStatus
        );
    }

    public function getFeedUpdate()
    {
        return $this->getFeed();
    }

    public function resumeReels()
    {
        request()->validate([
            'filter.type' => 'required|in:reels',
            'filter.session_id' => 'required|string|max:80',
            'filter.reels_resume_ids' => 'required|array|max:10000',
            'filter.reels_resume_ids.*' => 'integer|min:1',
        ]);

        return $this->getFeed();
    }

    public function resumeHome(Request $request)
    {
        $request->validate([
            'filter.type' => 'required|in:for_you,following,latest',
            'filter.session_id' => 'required|string|max:80',
            'filter.resume_post_ids' => 'required|array|max:200',
            'filter.resume_post_ids.*' => 'integer|min:1',
        ]);
        $filter = $request->array('filter');
        $filter['page'] = 1;
        unset($filter['cursor'], $filter['onset']);
        $request->merge(['filter' => $filter]);
        return $this->getFeed();
    }

    public function getPostData(Request $request)
    {
        $postHashId = $request->route('hashId');

        $postData = Post::query()
            ->whereHashId($postHashId)
            ->timelineFormatPosts(true, ! $request->boolean('without_comments'))
            ->first();
        
        if($postData && ($postData->status === PostStatus::ACTIVE || $postData->user_id === me()->id)) {
            $postComments = $request->boolean('without_comments') ? collect() : $this->fetchPostItemComments($postData);
            $postResource = TimelineResource::make($postData)
                ->response($request)
                ->getData(true)['data'] ?? [];
            $postResource = data_get($this->withTimelineFollowRelationships(['data' => [$postResource]]), 'data.0', $postResource);

            return $this->responseSuccess([
                'data' => [
                    'author' => UserOverviewResource::make($postData->user),
                    'post' => $postResource,
                    'comments' => CommentCollection::make($postComments),
                    'meta' => [
                        'comments_per_page' => config('post.comments.paginate_per')
                    ]
                ]
            ]);
        }

        else{
            return $this->responseResourceNotFoundError('Post', $postHashId);
        }
    }

    public function getPostComments(Request $request)
    {
        $postHashId = $request->route('hashId');
        $cursorId = $request->integer('cursor');

        $postData = Post::active()->whereHashId($postHashId)->first();

        if(empty($postData)) {
            return $this->responseResourceNotFoundError('Post', $postHashId);
        }

        $postComments = $this->fetchPostItemComments($postData, $cursorId);

        return $this->responseSuccess([
            'data' => CommentCollection::make($postComments)
        ]);
    }

    private function fetchPostItemComments(Post $postData, int|string $cursorId = 0)
    {   
        $postComments = $postData->comments()->with([
            'post:id,user_id',
            'user:id,first_name,last_name,avatar,username',
            'reactions',
            'parent.user:id,first_name,last_name,username'
        ])->when($cursorId, function($query) use ($cursorId) {
            $query->where('id', '<', $cursorId);
        })->latest('id');

        return $postComments->take(config('post.comments.paginate_per'))->get();
    }

    private function normalizedFeedFilter(): array
    {
        $filter = request()->array('filter');

        $filter['type'] = request()->string('type', data_get($filter, 'type', FeedService::TYPE_FOR_YOU))->toString();

        foreach(['page', 'onset', 'candidate_limit'] as $filterKey) {
            if(request()->has($filterKey) && empty($filter[$filterKey])) {
                $filter[$filterKey] = request()->integer($filterKey);
            }
        }

        foreach(['session_id', 'refresh_reason', 'seed_hash_id', 'fast_start'] as $filterKey) {
            if(request()->has($filterKey) && empty($filter[$filterKey])) {
                $filter[$filterKey] = request()->string($filterKey)->toString();
            }
        }

        $filter['reels_compact'] = $filter['type'] === FeedService::TYPE_REELS
            && filter_var(data_get($filter, 'reels_compact'), FILTER_VALIDATE_BOOLEAN)
            && app(FeatureRolloutService::class)->enabled('reels_compact_feed', $this->me->id);
        $filter['reels_continuation'] = $filter['reels_compact'] || ($filter['type'] === FeedService::TYPE_REELS
            && filter_var(data_get($filter, 'reels_continuation'), FILTER_VALIDATE_BOOLEAN)
            && app(FeatureRolloutService::class)->enabled('reels_smooth_playback', $this->me->id));

        // The offset may only come from a cursor authenticated for this viewer.
        unset($filter['reels_offset']);

        $cursor = trim((string) request()->input('cursor', data_get($filter, 'cursor', '')));
        abort_if($filter['reels_continuation'] && $cursor === '' && data_get_integer($filter, 'page', 1) > 1,
            422, 'Reels continuation requires a cursor.');

        if($cursor !== '') {
            $type = app(FeedService::class)->normalizeType((string) data_get($filter, 'type'));
            $sessionId = substr(trim((string) data_get($filter, 'session_id', '')), 0, 80);
            $cursors = app(FeedCursor::class);
            if($filter['reels_compact']) {
                $position = $cursors->decodeOffset($cursor, $this->me->id, FeedService::REELS_COMPACT_CURSOR, $sessionId);
                abort_if($position === null, 422, 'Invalid Reels cursor.');
                $filter['page'] = $position['page'];
                $filter['reels_offset'] = $position['offset'];
            }
            else {
                $cursorType = $filter['reels_continuation'] ? FeedService::REELS_CONTINUATION_CURSOR : $type;
                $page = $cursors->decode($cursor, $this->me->id, $cursorType, $sessionId);
                abort_if($page === null, 422, 'Invalid feed cursor.');
                $filter['page'] = $page;
            }
            $filter['cursor'] = $cursor;
        }

        if(request()->filled('filter.sponsored_ad_id')) {
            $filter['sponsored_ad_id'] = request()->integer('filter.sponsored_ad_id');
        }

        if(
            app(FeedService::class)->normalizeType((string) data_get($filter, 'type')) === FeedService::TYPE_REELS
            && data_get($filter, 'refresh_reason') === 'manual'
        ) {
            $currentId = filter_var(data_get($filter, 'refresh_current_id', 0), FILTER_VALIDATE_INT);
            $filter['refresh_current_id'] = $currentId !== false && $currentId > 0 ? $currentId : 0;
            $seenIds = data_get($filter, 'refresh_seen_ids', []);
            $filter['refresh_seen_ids'] = collect(is_array($seenIds) ? $seenIds : [])
                ->map(fn($id) => filter_var($id, FILTER_VALIDATE_INT))
                ->filter(fn($id) => $id !== false && $id > 0)
                ->unique()
                ->take(-20)
                ->values()
                ->all();
        }

        return $filter;
    }

    private function canUseHomeFeedSwr(array $filter): bool
    {
        return data_get($filter, 'type', FeedService::TYPE_FOR_YOU) === FeedService::TYPE_FOR_YOU
            && data_get_integer($filter, 'page', 1) === 1
            && data_get_integer($filter, 'onset', 0) === 0;
    }

    private function timelineCollectionData($posts): array
    {
        return TimelineCollection::make($posts)
            ->response(request())
            ->getData(true)['data'] ?? [];
    }

    private function compactReelPayload(array $posts): array
    {
        return array_map(static function (array $post): array {
            foreach ($post['relations']['media'] ?? [] as $index => $media) {
                if ($media['type'] !== 'video') continue;
                $media['metadata'] = Arr::only($media['metadata'] ?? [], [
                    'duration', 'duration_seconds', 'dimensions', 'display_dimensions', 'rotation',
                    'aspect_ratio', 'is_portrait', 'provider', 'playback_state',
                    'processing_state', 'playback', 'caption_tracks',
                ]);
                if (is_array($media['metadata']['playback'] ?? null)) {
                    $media['metadata']['playback'] = Arr::only($media['metadata']['playback'], [
                        'hls', 'dash', 'hls_state', 'encoding_version', 'source_dimensions',
                    ]);
                }
                $post['relations']['media'][$index] = $media;
            }

            return $post;
        }, $posts);
    }

    /**
     * Add the viewer's follow state to feed creators in a few batched queries.
     * This runs after cached feed payloads are read so relationship state stays fresh.
     */
    private function withTimelineFollowRelationships(array $payload): array
    {
        return $this->me
            ? app(TimelineFollowRelationshipEnricher::class)->enrich($payload, $this->me)
            : $payload;
    }

    private function homeFeedResponseCacheKey(array $filter): string
    {
        return 'timeline.feed.response.home.v1.' . sha1(json_encode([
            'user_id' => $this->me->id,
            'type' => FeedService::TYPE_FOR_YOU,
            'page' => 1,
            'candidate_limit' => data_get_integer($filter, 'candidate_limit', 0),
            'seed_hash_id' => substr((string) data_get($filter, 'seed_hash_id', ''), 0, 80),
            'fast_start' => filter_var(data_get($filter, 'fast_start', false), FILTER_VALIDATE_BOOLEAN),
            'refresh_profile' => $this->homeFeedRefreshProfile($filter),
            'session_id' => substr(trim((string) data_get($filter, 'session_id', '')), 0, 80),
            'policy_version' => app(\App\Services\Timeline\FeedPolicy::class)->cacheVersion($this->me),
            'resume_post_ids' => data_get($filter, 'resume_post_ids', []),
        ]));
    }

    private function cachedHomeFeedIsVisible(array $cachedResponse): bool
    {
        $ids = collect(data_get($cachedResponse, 'payload.data', []))
            ->pluck('id')
            ->filter(fn($id) => is_numeric($id) && (int) $id > 0)
            ->map(fn($id) => (int) $id)
            ->all();

        if(empty($ids)) {
            return true;
        }

        $visibleIds = app(CandidateGenerationService::class)
            ->visibleHomePostIds($this->me, $ids);
        $missingIds = array_diff($ids, $visibleIds);

        if(empty($missingIds)) {
            return true;
        }

        $processingCount = Post::query()
            ->whereIn('id', $missingIds)
            ->where('user_id', $this->me->id)
            ->where('status', PostStatus::PROCESSING_VIDEO)
            ->count();

        return $processingCount === count($missingIds);
    }

    private function homeFeedPayloadForRequest(array $payload, array $filter): array
    {
        $sessionId = substr(trim((string) data_get($filter, 'session_id', '')), 0, 80);

        if($sessionId !== '' && data_get($payload, 'meta.feed.session_id') !== null) {
            data_set($payload, 'meta.feed.session_id', $sessionId);
        }

        return $payload;
    }

    private function compactReelsAdSlot(array $filter): ?int
    {
        if(! ($filter['reels_compact'] ?? false)) return null;

        $offset = (int) ($filter['reels_offset'] ?? 0);
        $interval = max(6, min(30, (int) config('post.paginate_per')));
        $slot = (5 - $offset % $interval + $interval) % $interval;

        // Assign the slot to the page ending at its organic offset.
        return $offset > 0 && $slot === 0 ? $interval : $slot;
    }

    private function withNativeSponsoredAd(array $payload, ?string $placement, int $sponsoredAdId = 0, ?int $slot = null): array
    {
        if(! $placement) {
            return $payload;
        }

        try {
            $request = request();
            $request->query->set('placement', $placement);
            $sponsoredAdId = $sponsoredAdId ?: data_get_integer(request()->array('filter'), 'sponsored_ad_id');
            $isSponsoredEntry = $placement === 'reels'
                && $sponsoredAdId > 0
                && (int) data_get_integer(request()->array('filter'), 'page', 1) === 1;

            if($sponsoredAdId > 0 && ! $isSponsoredEntry) {
                return $payload;
            }
            $items = $payload['data'] ?? [];
            $insertAt = $slot ?? ($placement === 'reels' ? 5 : 6);
            if (! $isSponsoredEntry && count($items) < $insertAt) {
                \App\Services\Ad\AdDeliveryDiagnostics::record($request, $placement, 'no_slot', data: ['reason' => 'insufficient_feed_items']);
                return $payload;
            }

            if($isSponsoredEntry) {
                $request->query->set('sponsored_ad_id', $sponsoredAdId);
            }
            $measureRelevance = in_array(CampaignRelevanceRanker::mode($request->user(), $placement), ['pilot', 'shadow'], true);
            if ((config('ads.campaign_topic_matching') || $measureRelevance) && ! $isSponsoredEntry) {
                $nearby = collect(array_slice($items, max(0, $insertAt - 3), 3))
                    ->reject(fn ($item) => data_get($item, 'meta.is_sensitive'));
                if ($measureRelevance) {
                    $posts = Post::query()->active()->whereIn('id', $nearby->pluck('id')->filter())
                        ->where('is_sensitive', false)->get(['id', 'title', 'content']);
                    $request->attributes->set('ad_context_topics', $posts
                        ->flatMap(fn (Post $post) => AdRelevanceSignals::topics($post->title.' '.mb_substr($post->content, 0, 240)))
                        ->unique()->take(10)->values()->all());
                }
                if (config('ads.campaign_topic_matching')) {
                    $request->merge(['context_topics' => $nearby->flatMap(fn ($item) => \App\Services\Ad\AdInterestCatalog::matchText(
                        mb_substr((string) data_get($item, 'content'), 0, 240)))
                        ->unique()->take(10)->values()->all()]);
                }
            }

            $ad = app(TargetedAdService::class)->selectForRequest($request);

            if(! $ad) {
                return $payload;
            }

            if($isSponsoredEntry) {
                $seedHashId = trim((string) data_get(request()->array('filter'), 'seed_hash_id', ''));

                $entryPost = $ad->source_post_id ? $ad->sourcePost : $ad->engagementPost;
                if(blank($seedHashId) || $entryPost?->hash_id !== $seedHashId) {
                    return $payload;
                }
            }

            $delivery = app(\App\Services\Ad\AdDeliveryService::class)->attach($ad, $request);
            if (! $delivery) return $payload;

            $sponsored = [
                'id' => 'ad-' . $ad->id,
                'type' => 'ad',
                'ad' => AdResource::make($ad)->resolve($request),
                'meta' => [
                    'sponsored' => true,
                    'placement' => $placement,
                    'delivery_id' => $delivery->delivery_id,
                ],
            ];
            if($isSponsoredEntry) {
                $sourcePostId = (int) ($ad->source_post_id ?: $ad->engagement_post_id ?: 0);
                if($sourcePostId > 0) {
                    $items = array_values(array_filter(
                        $items,
                        fn($item) => (int) data_get($item, 'id', 0) !== $sourcePostId
                    ));
                }
                array_unshift($items, $sponsored);
            }
            else {
                array_splice($items, $insertAt, 0, [$sponsored]);
            }
            $payload['data'] = $items;
        }
        catch(\Throwable $error) {
            report($error);
            \App\Services\Ad\AdDeliveryDiagnostics::record($request, $placement, 'delivery_error', data: ['type' => $error::class]);
        }

        return $payload;
    }

    private function nativeAdPlacement(array $filter): ?string
    {
        return match(data_get($filter, 'type', FeedService::TYPE_FOR_YOU)) {
            FeedService::TYPE_REELS => 'reels',
            FeedService::TYPE_FOR_YOU => 'feed',
            default => null,
        };
    }

    private function homeFeedRefreshProfile(array $filter): string
    {
        $refreshReason = strtolower(substr(trim((string) data_get($filter, 'refresh_reason', '')), 0, 32));

        if(filter_var(data_get($filter, 'fast_start', false), FILTER_VALIDATE_BOOLEAN)) {
            return in_array($refreshReason, ['initial', 'open', 'warm', 'resume'], true)
                ? "fast_start:{$refreshReason}"
                : 'fast_start:other';
        }

        return 'ranked';
    }

    private function homeFeedSnapshotHash(array $payload): string
    {
        $postMarkers = collect(data_get($payload, 'data', []))->map(function(array $postData) {
            return [
                'id' => data_get($postData, 'id'),
                'hash_id' => data_get($postData, 'hash_id'),
                'updated_at' => data_get($postData, 'date.updated_at') ?? data_get($postData, 'updated_at'),
                'follow' => collect(data_get($postData, 'relations.user.meta.relationship.follow', []))->except('observed_at')->all(),
            ];
        })->values()->all();

        return sha1(json_encode([
            'viewer' => $this->me->id,
            'session_id' => data_get($payload, 'meta.feed.session_id'),
            'posts' => $postMarkers,
            'meta' => collect(data_get($payload, 'meta.feed', []))->except(['session_id', 'expires_at'])->all(),
        ]));
    }

    private function formatHomeFeedEtag(string $snapshotHash): string
    {
        return '"zulors-home-feed-' . $snapshotHash . '"';
    }

    private function requestEtagMatches(?string $etag): bool
    {
        if(empty($etag)) {
            return false;
        }

        $clientEtags = collect(explode(',', (string) request()->headers->get('If-None-Match', '')))
            ->map(fn($value) => trim($value))
            ->filter()
            ->all();

        return in_array($etag, $clientEtags, true) || in_array(trim($etag, '"'), $clientEtags, true);
    }

    private function homeFeedSuccessResponse(array $payload, ?string $etag, ?string $snapshotHash, float $startedAt, string $cacheStatus)
    {
        return $this->responseSuccess($payload)->withHeaders($this->homeFeedSwrHeaders($etag, $snapshotHash, $startedAt, $cacheStatus));
    }

    private function homeFeedNotModifiedResponse(?string $etag, ?string $snapshotHash, float $startedAt, string $cacheStatus)
    {
        return response('', Response::HTTP_NOT_MODIFIED)
            ->withHeaders($this->homeFeedSwrHeaders($etag, $snapshotHash, $startedAt, $cacheStatus));
    }

    private function homeFeedSwrHeaders(?string $etag, ?string $snapshotHash, float $startedAt, string $cacheStatus): array
    {
        return array_filter([
            'Cache-Control' => 'private, max-age=0, stale-while-revalidate=60',
            'ETag' => $etag,
            'X-Zulors-Feed-Snapshot' => $snapshotHash,
            'X-Zulors-Feed-Cache' => $cacheStatus,
            'Server-Timing' => 'timeline-feed;dur=' . $this->toMilliseconds($startedAt),
        ], fn($value) => $value !== null && $value !== '');
    }

    private function toMilliseconds(float $startedAt): string
    {
        return number_format((microtime(true) - $startedAt) * 1000, 1, '.', '');
    }
}
