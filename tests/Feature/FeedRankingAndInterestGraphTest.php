<?php

namespace Tests\Feature;

use App\Database\Configs\Table;
use App\Enums\Media\MediaStatus;
use App\Enums\Media\MediaType;
use App\Enums\Media\MediaVisibility;
use App\Enums\Post\PostStatus;
use App\Enums\Post\PostType;
use App\Enums\NotificationType;
use App\Enums\Report\ReportType;
use App\Enums\User\UserRole;
use App\Enums\User\UserStatus;
use App\Enums\User\UserType;
use App\Models\Bookmark;
use App\Models\Comment;
use App\Models\Media;
use App\Models\Post;
use App\Models\PostVideoMetric;
use App\Models\User;
use App\Models\UserNotificationSettings;
use App\Services\Timeline\CandidateGenerationService;
use App\Services\Timeline\TopicExtractionService;
use App\Services\Timeline\UserInterestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class FeedRankingAndInterestGraphTest extends TestCase
{
    use RefreshDatabase;

    public function test_for_you_feed_keeps_recent_recency_band_ahead_of_older_interacted_posts(): void
    {
        $viewer = $this->createUser('rank-viewer');
        $preferredAuthor = $this->createUser('preferred-author');
        $unrelatedAuthor = $this->createUser('unrelated-author');

        $preferredPost = $this->createPost($preferredAuthor, 'Older preferred post #sports', now()->subDays(2), [
            'comments_count' => 8,
            'bookmarks_count' => 4,
            'shares_count' => 3,
            'views_count' => 80,
        ]);

        $newerUnrelatedPost = $this->createPost($unrelatedAuthor, 'Newest unrelated post #random', now(), [
            'views_count' => 1,
        ]);

        Comment::query()->create([
            'post_id' => $preferredPost->id,
            'user_id' => $viewer->id,
            'parent_id' => null,
            'content' => 'I like this one',
            'text_language' => 'en',
        ]);

        Bookmark::query()->create([
            'user_id' => $viewer->id,
            'bookmarkable_id' => $preferredPost->id,
            'bookmarkable_type' => Post::class,
        ]);

        app(UserInterestService::class)->recordPostInteraction($viewer, $preferredPost, UserInterestService::EVENT_COMMENT);

        $forYouResponse = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/timeline/feed?type=for_you')
            ->assertOk()
            ->assertJsonPath('meta.feed.type', 'for_you')
            ->assertJsonPath('meta.feed.scored', true);

        $forYouPostIds = array_column($forYouResponse->json('data'), 'id');

        $this->assertLessThan(
            array_search($preferredPost->id, $forYouPostIds, true),
            array_search($newerUnrelatedPost->id, $forYouPostIds, true)
        );

        $preferredPayload = collect($forYouResponse->json('data'))->firstWhere('id', $preferredPost->id);

        $this->assertArrayHasKey('ranking', $preferredPayload['meta']);
        $this->assertArrayHasKey('relationship', $preferredPayload['meta']['ranking']['signals']);

        $latestResponse = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/timeline/feed?type=latest')
            ->assertOk()
            ->assertJsonPath('meta.feed.type', 'latest')
            ->assertJsonPath('meta.feed.scored', false);

        $latestPostIds = array_column($latestResponse->json('data'), 'id');

        $this->assertSame($newerUnrelatedPost->id, $latestPostIds[0]);
    }

    public function test_candidate_generation_caps_at_150_and_pagination_has_no_duplicates(): void
    {
        $viewer = $this->createUser('candidate-viewer');
        $author = $this->createUser('candidate-author');

        foreach(range(1, 170) as $index) {
            $this->createPost($author, "Candidate post {$index}", now()->subMinutes($index));
        }

        $startedAt = microtime(true);
        $candidates = app(CandidateGenerationService::class)->getCandidates($viewer, 'for_you');
        $elapsedMs = (microtime(true) - $startedAt) * 1000;

        $this->assertCount(150, $candidates);
        $this->assertLessThan(1000, $elapsedMs);

        $pageOne = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/timeline/feed?type=for_you&page=1')
            ->assertOk();

        $pageTwo = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/timeline/feed?type=for_you&page=2')
            ->assertOk();

        $pageOneIds = array_column($pageOne->json('data'), 'id');
        $pageTwoIds = array_column($pageTwo->json('data'), 'id');

        $this->assertCount(30, $pageOneIds);
        $this->assertCount(30, $pageTwoIds);
        $this->assertEmpty(array_intersect($pageOneIds, $pageTwoIds));
        $this->assertSame(150, $pageOne->json('meta.feed.candidate_limit'));
    }

    public function test_same_session_pagination_stays_stable_after_page_one_impressions(): void
    {
        $viewer = $this->createUser('session-viewer');
        $author = $this->createUser('session-author');
        $sessionId = 'feed-session-stable';

        foreach(range(1, 170) as $index) {
            $this->createPost($author, "Session post {$index}", now()->subMinutes($index));
        }

        $pageOne = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson("/api/timeline/feed?type=for_you&page=1&session_id={$sessionId}")
            ->assertOk();

        $pageOneIds = array_column($pageOne->json('data'), 'id');
        $cursor = $pageOne->json('meta.feed.next_cursor');

        $this->assertNotEmpty($cursor);
        $this->assertNotEmpty($pageOne->json('meta.feed.snapshot_id'));

        $this->actingAs($viewer)
            ->withoutMiddleware()
            ->postJson('/api/timeline/telemetry/events', [
                'events' => collect($pageOneIds)->take(10)->map(fn($postId, $index) => [
                    'event_type' => 'post_impression',
                    'post_id' => $postId,
                    'session_id' => $sessionId,
                    'feed_type' => 'for_you',
                    'source' => 'home',
                    'position' => $index + 1,
                ])->values()->all(),
            ])
            ->assertOk()
            ->assertJsonPath('data.accepted', 10);

        $pageTwo = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson("/api/timeline/feed?type=for_you&page=2&session_id={$sessionId}")
            ->assertOk();

        $pageTwoIds = array_column($pageTwo->json('data'), 'id');

        $this->assertEmpty(array_intersect($pageOneIds, $pageTwoIds));

        $cursorPageTwo = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/timeline/feed?type=for_you&session_id='.$sessionId.'&cursor='.urlencode($cursor))
            ->assertOk();

        $this->assertSame($pageTwoIds, array_column($cursorPageTwo->json('data'), 'id'));
    }

    public function test_v2_feed_meta_exposes_rank_version_and_candidate_sources(): void
    {
        $viewer = $this->createUser('meta-viewer');
        $followedAuthor = $this->createUser('meta-followed-author');
        $topicAuthor = $this->createUser('meta-topic-author');
        $topicOnlyAuthor = $this->createUser('meta-topic-only-author');

        DB::table(Table::FOLLOWS)->insert([
            'follower_id' => $viewer->id,
            'following_id' => $followedAuthor->id,
            'status' => \App\Enums\User\FollowStatus::FOLLOWING->value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $followedPost = $this->createPost($followedAuthor, 'Followed home post #travel', now()->subMinutes(3));
        $topicPost = $this->createPost($topicAuthor, 'Topic matched home post #travel', now()->subMinutes(5));
        $topicOnlyPost = $this->createPost($topicOnlyAuthor, 'Fresh topic-only home post #travel', now()->subMinutes(6));

        app(UserInterestService::class)->recordPostInteraction($viewer, $topicPost, UserInterestService::EVENT_COMMENT);

        $response = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/timeline/feed?type=for_you&debug_ranking=1')
            ->assertOk()
            ->assertJsonPath('meta.feed.rank_version', 'home_recency_bands_v1')
            ->assertJsonPath('meta.feed.feed_family', 'home')
            ->assertJsonPath('meta.feed.re_rank_allowed', true)
            ->assertJsonPath('meta.feed.session_window_size', 50);

        $candidateSources = $response->json('meta.feed.candidate_sources');

        $this->assertContains('followed', $candidateSources);
        $this->assertTrue(
            in_array('topic_match', $candidateSources, true) || in_array('interacted_author', $candidateSources, true)
        );
        $this->assertSame('home_recency_bands_v1', data_get($response->json('data.0.meta.ranking'), 'version'));
        $this->assertContains($topicOnlyPost->id, array_column($response->json('data'), 'id'));
    }

    public function test_post_level_telemetry_updates_interests_and_seen_penalty_changes_new_session_feed(): void
    {
        $viewer = $this->createUser('telemetry-viewer');
        $author = $this->createUser('telemetry-author');

        $seenPost = $this->createPost($author, 'Seen high value post #travel', now(), [
            'comments_count' => 20,
            'bookmarks_count' => 20,
            'shares_count' => 20,
            'views_count' => 300,
        ]);

        $freshPost = $this->createPost($author, 'Fresh alternative post #coffee', now()->subMinutes(5), [
            'comments_count' => 2,
            'bookmarks_count' => 2,
            'shares_count' => 2,
            'views_count' => 50,
        ]);

        $this->actingAs($viewer)
            ->withoutMiddleware()
            ->postJson('/api/timeline/telemetry/events', [
                'events' => [[
                    'event_type' => 'post_dwell',
                    'post_id' => $seenPost->id,
                    'dwell_time_seconds' => 12,
                    'session_id' => 'feed-seen-session',
                    'feed_type' => 'for_you',
                    'source' => 'home',
                    'position' => 1,
                    'viewport_ratio' => 0.8,
                ]]
            ])
            ->assertOk()
            ->assertJsonPath('data.accepted', 1);

        $this->assertDatabaseHas(Table::FEED_EVENTS, [
            'user_id' => $viewer->id,
            'post_id' => $seenPost->id,
            'event_type' => 'post_dwell',
            'session_id' => 'feed-seen-session',
        ]);

        $this->assertGreaterThan(0, $this->interestScore($viewer, 'travel'));

        $feedResponse = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/timeline/feed?type=for_you&session_id=feed-new-session')
            ->assertOk();

        $feedIds = array_column($feedResponse->json('data'), 'id');

        $this->assertContains($freshPost->id, $feedIds);
        $this->assertLessThan(
            array_search($seenPost->id, $feedIds, true),
            array_search($freshPost->id, $feedIds, true),
            'Unseen inventory must precede least-recently-seen refill items.'
        );
        $freshPayload = collect($feedResponse->json('data'))->firstWhere('id', $freshPost->id);
        $this->assertGreaterThan(0, $freshPayload['meta']['ranking']['signals']['session_jitter']);
    }

    public function test_repeat_seen_posts_receive_stronger_repeat_penalty_on_new_sessions(): void
    {
        $viewer = $this->createUser('repeat-seen-viewer');
        $author = $this->createUser('repeat-seen-author');

        $repeatPost = $this->createPost($author, 'Repeat high value post #design', now(), [
            'comments_count' => 25,
            'bookmarks_count' => 25,
            'shares_count' => 25,
            'views_count' => 500,
        ]);

        $alternativePost = $this->createPost($author, 'Fresh replacement post #design', now()->subMinutes(4), [
            'comments_count' => 1,
            'bookmarks_count' => 1,
            'shares_count' => 1,
            'views_count' => 10,
        ]);

        $this->actingAs($viewer)
            ->withoutMiddleware()
            ->postJson('/api/timeline/telemetry/events', [
                'events' => [
                    [
                        'event_type' => 'post_dwell',
                        'post_id' => $repeatPost->id,
                        'dwell_time_seconds' => 10,
                        'session_id' => 'repeat-seen-one',
                        'feed_type' => 'for_you',
                        'source' => 'home',
                        'position' => 1,
                    ],
                    [
                        'event_type' => 'post_dwell',
                        'post_id' => $repeatPost->id,
                        'dwell_time_seconds' => 9,
                        'session_id' => 'repeat-seen-two',
                        'feed_type' => 'for_you',
                        'source' => 'home',
                        'position' => 4,
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.accepted', 2);

        $feedResponse = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/timeline/feed?type=for_you&session_id=repeat-seen-new-open')
            ->assertOk();

        $feedIds = array_column($feedResponse->json('data'), 'id');

        $this->assertContains($alternativePost->id, $feedIds);
        $this->assertLessThan(
            array_search($repeatPost->id, $feedIds, true),
            array_search($alternativePost->id, $feedIds, true),
            'Unseen alternatives must precede the seen rotation.'
        );
    }

    public function test_home_candidate_fallback_keeps_recently_seen_posts_out_while_unseen_posts_exist(): void
    {
        $viewer = $this->createUser('home-seen-fallback-viewer');
        $author = $this->createUser('home-seen-fallback-author');
        $seenPost = $this->createPost($author, 'Already seen fallback post', now());
        $freshPost = $this->createPost($author, 'Unseen fallback post', now()->subMinute());

        app(\App\Services\Timeline\FeedTelemetryService::class)->record($viewer, $seenPost, [
            'event_type' => 'post_impression',
            'session_id' => 'home-seen-fallback-old-session',
            'exposure_id' => 'home-seen-fallback-exposure',
            'feed_type' => 'for_you',
            'source' => 'home',
        ]);

        $candidates = app(CandidateGenerationService::class)->getCandidates($viewer, 'for_you');
        $candidateIds = $candidates->pluck('id')->map(fn ($id) => (int) $id)->all();

        $this->assertContains($freshPost->id, $candidateIds);
        $this->assertNotContains($seenPost->id, $candidateIds);
    }

    public function test_reel_candidate_fallbacks_keep_recently_seen_reels_out_while_unseen_inventory_exists(): void
    {
        $viewer = $this->createUser('reel-seen-fallback-viewer');
        $author = $this->createUser('reel-seen-fallback-author');
        $seenReel = $this->createVideoPost($author, 'Already seen fallback Reel', now());
        $freshReel = $this->createVideoPost($author, 'Unseen fallback Reel', now()->subMinute());

        app(\App\Services\Timeline\FeedTelemetryService::class)->record($viewer, $seenReel, [
            'event_type' => 'post_impression',
            'session_id' => 'reel-seen-fallback-old-session',
            'exposure_id' => 'reel-seen-fallback-exposure',
            'feed_type' => 'reels',
            'source' => 'reels',
        ]);

        $service = app(CandidateGenerationService::class);
        $rankedCandidates = $service->getCandidates($viewer, 'reels')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $compactCandidates = $service->compactReelCandidates($viewer, [])->pluck('id')->map(fn ($id) => (int) $id)->all();

        $this->assertContains($freshReel->id, $rankedCandidates);
        $this->assertNotContains($seenReel->id, $rankedCandidates);
        $this->assertContains($freshReel->id, $compactCandidates);
        $this->assertNotContains($seenReel->id, $compactCandidates);
    }

    public function test_explore_posts_use_session_ranked_feed_and_suppress_seen_posts(): void
    {
        $viewer = $this->createUser('explore-posts-viewer');
        $author = $this->createUser('explore-posts-author');

        $seenPost = $this->createPost($author, 'Seen explore post #travel', now(), [
            'comments_count' => 20,
            'bookmarks_count' => 20,
            'shares_count' => 20,
            'views_count' => 300,
        ]);

        $freshPost = $this->createPost($author, 'Fresh explore replacement #coffee', now()->subMinutes(5), [
            'comments_count' => 1,
            'bookmarks_count' => 1,
            'shares_count' => 1,
            'views_count' => 20,
        ]);

        $this->actingAs($viewer)
            ->withoutMiddleware()
            ->postJson('/api/timeline/telemetry/events', [
                'events' => [[
                    'event_type' => 'post_dwell',
                    'post_id' => $seenPost->id,
                    'dwell_time_seconds' => 12,
                    'session_id' => 'explore-posts-old-session',
                    'feed_type' => 'for_you',
                    'source' => 'explore_posts',
                    'position' => 1,
                ]],
            ])
            ->assertOk()
            ->assertJsonPath('data.accepted', 1);

        $response = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->postJson('/api/explore/posts', [
                'filter' => [
                    'page' => 1,
                    'session_id' => 'explore-posts-new-session',
                    'refresh_reason' => 'open',
                ],
            ])
            ->assertOk()
            ->assertJsonPath('meta.feed.type', 'for_you')
            ->assertJsonPath('meta.feed.scored', true);

        $postIds = array_column($response->json('data'), 'id');

        $this->assertContains($freshPost->id, $postIds);
        $this->assertLessThan(
            array_search($seenPost->id, $postIds, true),
            array_search($freshPost->id, $postIds, true),
            'Unseen posts must precede the seen rotation on Explore too.'
        );
    }

    public function test_interest_graph_learns_bangla_and_english_hashtags_and_changes_for_you_feed(): void
    {
        Notification::fake();

        $viewer = $this->createUser('interest-viewer');
        $author = $this->createUser('interest-author');

        $sportsPost = $this->createPost($author, 'Bangla sports post #Sports #খেলা', now()->subHours(2));
        $techPost = $this->createPost($author, 'Fresh tech post #tech', now());

        $topics = app(TopicExtractionService::class)->extractFromText($sportsPost->content);

        $this->assertContains('sports', $topics);
        $this->assertContains('খেলা', $topics);

        $this->actingAs($viewer)
            ->withoutMiddleware()
            ->postJson('/api/timeline/post/comment/create', [
                'post_id' => $sportsPost->id,
                'content' => 'Great topic',
            ])
            ->assertOk();

        $this->actingAs($viewer)
            ->withoutMiddleware()
            ->postJson('/api/timeline/post/share/add', [
                'id' => $sportsPost->id,
            ])
            ->assertOk();

        $this->assertDatabaseHas(Table::POST_TOPICS, [
            'post_id' => $sportsPost->id,
            'topic' => 'sports',
        ]);

        $sportsScore = $this->interestScore($viewer, 'sports');
        $this->assertGreaterThan(0, $sportsScore);

        $feedResponse = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/timeline/feed?type=for_you')
            ->assertOk();

        $feedIds = array_column($feedResponse->json('data'), 'id');

        $this->assertLessThan(
            array_search($techPost->id, $feedIds, true),
            array_search($sportsPost->id, $feedIds, true)
        );

        $this->actingAs($viewer)
            ->withoutMiddleware()
            ->postJson('/api/feedback/report/send', [
                'type' => ReportType::POST->value,
                'reason_index' => 0,
                'reportable_id' => $sportsPost->id,
            ])
            ->assertOk();

        $this->assertLessThan($sportsScore, $this->interestScore($viewer, 'sports'));
    }

    public function test_reels_feed_returns_only_active_playable_video_posts(): void
    {
        $viewer = $this->createUser('reels-video-viewer');
        $author = $this->createUser('reels-video-author');

        $playableVideo = $this->createVideoPost($author, 'Playable video #travel', now());
        $textPost = $this->createPost($author, 'Regular text post #travel', now()->subMinute());
        $failedVideo = $this->createVideoPost($author, 'Failed video #travel', now()->subMinutes(2), [], MediaStatus::FAILED);
        $inactiveVideo = $this->createVideoPost($author, 'Inactive video #travel', now()->subMinutes(3), [
            'status' => PostStatus::PROCESSING_VIDEO,
        ]);

        $response = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/timeline/feed?type=reels&session_id=reels-video-only')
            ->assertOk()
            ->assertJsonPath('meta.feed.type', 'reels')
            ->assertJsonPath('meta.feed.scored', true);

		$this->assertNotEmpty($response->headers->get('Server-Timing'));

        $postIds = array_column($response->json('data'), 'id');

        $this->assertContains($playableVideo->id, $postIds);
        $this->assertNotContains($textPost->id, $postIds);
        $this->assertNotContains($failedVideo->id, $postIds);
        $this->assertNotContains($inactiveVideo->id, $postIds);
    }

    public function test_reels_cursor_continues_past_200_without_repeating_or_reordering(): void
    {
        config(['features.reels_smooth_playback.enabled' => true, 'post.paginate_per' => 30]);
        $viewer = $this->createUser('continuous-reels-viewer');
        $author = $this->createUser('continuous-reels-author');
        $expectedIds = [];
        foreach (range(1, 230) as $index) {
            $expectedIds[] = $this->createVideoPost($author, "Reel {$index}", now()->subMinutes($index))->id;
        }

        $this->withoutMiddleware()->actingAs($viewer);
        $filter = ['type' => 'reels', 'session_id' => 'continuous-test', 'reels_continuation' => 1];
        $fetch = function (array $params = []) use ($filter) {
            $route = app('router')->getRoutes()->match(\Illuminate\Http\Request::create('/api/timeline/feed'));
            $route->flushController();

            return $this->getJson('/api/timeline/feed?'.http_build_query(['filter' => $params + $filter]));
        };
        $fetch(['page' => 2])->assertUnprocessable();
        $cursor = null;
        $ids = [];
        $firstCursor = null;

        for ($page = 1; $page <= 8; $page++) {
            $response = $fetch($cursor ? ['cursor' => $cursor] : [])
                ->assertOk()
                ->assertJsonPath('meta.feed.page', $page)
                ->assertJsonPath('meta.feed.reels_continuation', true)
                ->assertJsonPath('meta.feed.has_more', $page < 8)
                ->assertJsonCount($page === 8 ? 20 : 30, 'data');
            $pageIds = array_column($response->json('data'), 'id');
            if ($page === 5) {
                $this->assertSame($pageIds, array_column($fetch(['cursor' => $cursor])->assertOk()->json('data'), 'id'));
            }
            $ids = array_merge($ids, $pageIds);
            $cursor = $response->json('meta.feed.next_cursor');
            $firstCursor ??= $cursor;
        }

        $this->assertNull($cursor);
        $this->assertCount(230, array_unique($ids));
        $this->assertEqualsCanonicalizing($expectedIds, $ids);
        $this->actingAs($this->createUser('continuous-other-viewer'));
        $fetch(['cursor' => $firstCursor])->assertUnprocessable();
        $this->actingAs($viewer);
        $policyVersion = app(\App\Services\Timeline\FeedPolicy::class)->cacheVersion($viewer);
        \Illuminate\Support\Facades\Cache::forget('timeline.reels.'.$policyVersion.'.continuation.v1.'.sha1($viewer->id.'|continuous-test'));
        $fetch(['cursor' => $firstCursor])->assertConflict();

        $resumed = $fetch([
            'session_id' => 'continuous-resume',
            'reels_resume_ids' => implode(',', array_slice($ids, 0, 200)),
        ])->assertOk()->assertJsonPath('meta.feed.has_more', false);
        $this->assertEqualsCanonicalizing(array_slice($ids, 200), array_column($resumed->json('data'), 'id'));
    }

    public function test_reels_continuation_keeps_recently_seen_reels_out_without_fast_start(): void
    {
        config(['features.reels_smooth_playback.enabled' => true, 'post.paginate_per' => 30]);
        $viewer = $this->createUser('continuous-seen-viewer');
        $author = $this->createUser('continuous-seen-author');
        $seenReel = $this->createVideoPost($author, 'Previously seen Reel', now()->subHours(2));
        foreach(range(1, 36) as $index) {
            $this->createVideoPost($author, 'Fresh continuation Reel '.$index, now()->subMinutes(37 - $index));
        }
        app(\App\Services\Timeline\FeedTelemetryService::class)->record($viewer, $seenReel, [
            'event_type' => 'post_impression',
            'session_id' => 'previous-reels-open',
            'exposure_id' => 'previous-reels-exposure',
            'feed_type' => 'reels',
            'source' => 'reels',
        ]);

        $this->actingAs($viewer)->withoutMiddleware();
        $first = $this->getJson('/api/timeline/feed?'.http_build_query([
            'type' => 'reels',
            'session_id' => 'continuous-seen-session',
            'reels_continuation' => 1,
            'reels_fast_start' => 0,
        ]))->assertOk();
        $second = $this->getJson('/api/timeline/feed?'.http_build_query([
            'type' => 'reels',
            'session_id' => 'continuous-seen-session',
            'reels_continuation' => 1,
            'reels_fast_start' => 0,
            'cursor' => $first->json('meta.feed.next_cursor'),
        ]))->assertOk();

        $allIds = [...array_column($first->json('data'), 'id'), ...array_column($second->json('data'), 'id')];
        $this->assertCount(36, $allIds);
        $this->assertNotContains($seenReel->id, $allIds);
    }

    public function test_reels_cursor_is_opt_in_and_obeys_the_rollout_flag(): void
    {
        config(['features.reels_smooth_playback.enabled' => false]);
        $viewer = $this->createUser('reels-rollout-viewer');
        $author = $this->createUser('reels-rollout-author');
        $this->createVideoPost($author, 'A playable reel');

        $this->withoutMiddleware()->actingAs($viewer)
            ->getJson('/api/timeline/feed?filter[type]=reels&filter[reels_continuation]=1&filter[session_id]=reels-rollout-test')
            ->assertOk()
            ->assertJsonMissingPath('meta.feed.reels_continuation')
            ->assertJsonCount(1, 'data');
    }

    public function test_legacy_reels_continue_through_10000_posts_and_resume_without_repeating(): void
    {
        $viewer = $this->createUser('large-reels-viewer');
        $author = $this->createUser('large-reels-author');
        $sample = $this->createVideoPost($author, 'Sample reel');
        $postFields = \Illuminate\Support\Arr::except($sample->getAttributes(), ['id']);
        $mediaFields = \Illuminate\Support\Arr::except($sample->media()->firstOrFail()->getAttributes(), ['id']);
        $ids = range($sample->id + 1, $sample->id + 10004);
        foreach (array_chunk($ids, 30) as $chunk) {
            DB::table(Table::POSTS)->insert(array_map(fn ($id) => ['id' => $id] + $postFields, $chunk));
            DB::table(Table::MEDIA)->insert(array_map(fn ($id) => ['mediaable_id' => $id] + $mediaFields, $chunk));
        }
        config(['features.reels_smooth_playback.enabled' => false, 'features.reels_compact_feed.enabled' => false]);
        $this->actingAs($viewer)->withoutMiddleware();
        $service = app(\App\Services\Timeline\FeedService::class);
        $filter = ['type' => 'reels', 'session_id' => 'large-reels'];
        $served = [];
        for ($page = 1; $page <= 333; $page++) {
            $result = $service->getFeed($viewer, $filter + ['page' => $page]);
            $pageIds = $result->posts->pluck('id')->all();
            $this->assertCount(30, $pageIds);
            $this->assertTrue($result->meta['feed']['has_more']);
            $this->assertSame([], array_intersect($served, $pageIds));
            $served = array_merge($served, $pageIds);
        }

        $response = $this->postJson('/api/timeline/feed/reels/resume', ['filter' => [
            'type' => 'reels', 'session_id' => 'large-reels-recovery', 'reels_resume_ids' => $served,
        ]])->assertOk()->assertJsonCount(15, 'data')->assertJsonPath('meta.feed.has_more', false);
        $resumed = array_column($response->json('data'), 'id');
        $this->assertSame([], array_intersect($served, $resumed));
        $this->assertEqualsCanonicalizing([$sample->id, ...$ids], array_merge($served, $resumed));
    }

    public function test_long_reel_stays_playable_from_a_direct_link_and_is_excluded_from_recommendations(): void
    {
        config(['post.reels_max_duration_seconds' => 180]);
        $viewer = $this->createUser('reel-duration-viewer');
        $author = $this->createUser('reel-duration-author');
        $short = $this->createVideoPost($author, 'Short video');
        $long = $this->createPost($author, 'Long video', now(), ['type' => PostType::VIDEO]);
        $this->createVideoMedia($long, 431);
        $this->actingAs($viewer)->withoutMiddleware();
        $this->getJson('/api/timeline/feed?type=reels&session_id=short-feed')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $short->id);
        $this->getJson('/api/timeline/feed?type=reels&session_id=direct-link&seed_hash_id='.$long->hash_id)
            ->assertOk()->assertJsonPath('data.0.id', $long->id)->assertJsonPath('data.1.id', $short->id);
    }

    public function test_reel_caption_tracks_only_expose_same_origin_webvtt(): void
    {
        $author = $this->createUser('reel-caption-author');
        $post = $this->createVideoPost($author, 'Reel with captions');
        $media = $post->media()->firstOrFail();
        $media->update(['metadata' => array_merge($media->metadata, ['caption_tracks' => [
            ['url' => '/captions/reel-bn.vtt', 'language' => 'bn', 'internal' => 'discard'],
            ['url' => '//other-host/track.vtt', 'language' => 'en'],
            ['url' => '/captions/not-vtt.mp4', 'language' => 'es'],
            ['url' => '/captions/duplicate.vtt', 'language' => 'bn'],
        ]])]);

        $resource = \App\Http\Resources\User\Media\MediaResource::make($media->fresh())->resolve(request());
        $this->assertSame([['url' => '/captions/reel-bn.vtt', 'language' => 'bn']], $resource['metadata']['caption_tracks']);
    }

    public function test_compact_reels_paginates_by_signed_offset_and_can_resume_an_expired_session(): void
    {
        config(['features.reels_compact_feed.enabled' => true, 'post.paginate_per' => 30]);
        $viewer = $this->createUser('compact-reels-viewer');
        $author = $this->createUser('compact-reels-author');
        $blockedAuthor = $this->createUser('compact-reels-blocked');
        $posts = collect(range(1, 213))->map(fn ($i) => $this->createVideoPost($author, "Compact reel {$i}"));
        $blocked = $this->createVideoPost($blockedAuthor, 'Blocked reel');
        DB::table(Table::BLOCKS)->insert(['blocker_id' => $viewer->id, 'blocked_id' => $blockedAuthor->id]);
        $seed = $posts->first();
        $this->withoutMiddleware()->actingAs($viewer);
        $filter = ['type' => 'reels', 'session_id' => 'compact-reels', 'reels_compact' => 1, 'seed_hash_id' => $seed->hash_id];
        $fetch = function (array $changes = []) use ($filter) {
            app('router')->getRoutes()->match(\Illuminate\Http\Request::create('/api/timeline/feed'))->flushController();

            return $this->getJson('/api/timeline/feed?'.http_build_query(['filter' => $changes + $filter]));
        };

        $first = $fetch(['reels_offset' => 22])->assertOk()->assertJsonCount(6, 'data')
            ->assertJsonPath('meta.feed.reels_compact', true)->assertJsonPath('data.0.id', $seed->id);
        $cursor = $first->json('meta.feed.next_cursor');
        $firstIds = array_column($first->json('data'), 'id');
        $next = $fetch(['cursor' => $cursor, 'reels_offset' => 1])->assertOk()->assertJsonCount(12, 'data');
        $nextIds = array_column($next->json('data'), 'id');
        $this->assertSame($nextIds, array_column($fetch(['cursor' => $cursor])->assertOk()->json('data'), 'id'));
        $this->assertSame([], array_intersect($firstIds, $nextIds));
        $this->assertNotContains($blocked->id, array_merge($firstIds, $nextIds));
        $allIds = array_merge($firstIds, $nextIds);
        $nextCursor = $next->json('meta.feed.next_cursor');
        $pageCount = 2;
        while($nextCursor) {
            $response = $fetch(['cursor' => $nextCursor])->assertOk();
            $ids = array_column($response->json('data'), 'id');
            $this->assertSame([], array_intersect($allIds, $ids));
            $this->assertNotContains($blocked->id, $ids);
            $allIds = array_merge($allIds, $ids);
            $nextCursor = $response->json('meta.feed.next_cursor');
            if($nextCursor) $this->assertCount(12, $ids);
            $this->assertLessThan(25, ++$pageCount);
        }
        $this->assertCount(213, $allIds);
        $fetch(['cursor' => $cursor.'tampered'])->assertUnprocessable();
        $fetch(['cursor' => $cursor, 'session_id' => 'wrong-session'])->assertUnprocessable();
        $this->actingAs($this->createUser('compact-reels-other'));
        $fetch(['cursor' => $cursor])->assertUnprocessable();
        $this->actingAs($viewer);
        $policyVersion = app(\App\Services\Timeline\FeedPolicy::class)->cacheVersion($viewer);
        \Illuminate\Support\Facades\Cache::forget('timeline.reels.'.$policyVersion.'.compact.v1.'.sha1($viewer->id.'|compact-reels'));
        $fetch(['cursor' => $cursor])->assertConflict();

        $resumed = $fetch([
            'session_id' => 'compact-resume', 'seed_hash_id' => '',
            'reels_resume_ids' => implode(',', array_merge($firstIds, $nextIds)),
        ])->assertOk()->assertJsonCount(6, 'data');
        $this->assertSame([], array_intersect($firstIds, array_column($resumed->json('data'), 'id')));
        $this->assertSame([], array_intersect($nextIds, array_column($resumed->json('data'), 'id')));
        $fetch(['reels_compact' => 0, 'session_id' => 'legacy-reels'])->assertOk()
            ->assertJsonMissingPath('meta.feed.reels_compact')->assertJsonCount(30, 'data');
    }

    public function test_direct_compact_reel_starts_before_recommendations_and_continues_without_duplicates(): void
    {
        config(['features.reels_compact_feed.enabled' => true]);
        $viewer = $this->createUser('seed-first-viewer');
        $author = $this->createUser('seed-first-author');
        $seed = $this->createVideoPost($author, 'Direct entry seed');
        foreach(range(1, 20) as $index) {
            $this->createVideoPost($author, "Seed continuation {$index}");
        }
        $candidates = app(CandidateGenerationService::class);
        $calls = 0;
        $spy = \Mockery::mock(CandidateGenerationService::class, [app(UserInterestService::class)])->makePartial();
        $spy->shouldReceive('compactReelCandidates')->andReturnUsing(function (...$args) use ($candidates, &$calls) {
            $calls++;
            return $candidates->compactReelCandidates(...$args);
        });
        $this->app->instance(CandidateGenerationService::class, $spy);
        $this->withoutMiddleware()->actingAs($viewer);
        $filter = ['type' => 'reels', 'session_id' => 'seed-first-session', 'reels_compact' => 1,
            'reels_seed_first' => 1, 'seed_hash_id' => $seed->hash_id];
        $fetch = function(array $changes = []) use ($filter) {
            app('router')->getRoutes()->match(\Illuminate\Http\Request::create('/api/timeline/feed'))->flushController();
            return $this->getJson('/api/timeline/feed?'.http_build_query(['filter' => $changes + $filter]));
        };
        $first = $fetch()->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $seed->id)
            ->assertJsonPath('meta.feed.per_page', 1)->assertJsonPath('meta.feed.has_more', true);
        $this->assertSame(0, $calls, 'Direct entry must not build recommendations before returning the seed.');
        $fetch()->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $seed->id);
        $this->assertSame(0, $calls);
        $cursor = $first->json('meta.feed.next_cursor');
        $next = $fetch(['cursor' => $cursor])->assertOk()->assertJsonCount(12, 'data');
        $this->assertSame(1, $calls);
        $ids = array_column($next->json('data'), 'id');
        $this->assertNotContains($seed->id, $ids);
        $this->assertSame($ids, array_column($fetch(['cursor' => $cursor])->assertOk()->json('data'), 'id'));
        $fetch()->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $seed->id);
    }

    public function test_direct_compact_reel_does_not_return_a_blocked_seed(): void
    {
        config(['features.reels_compact_feed.enabled' => true]);
        $viewer = $this->createUser('seed-blocked-viewer');
        $blockedAuthor = $this->createUser('seed-blocked-author');
        $allowedAuthor = $this->createUser('seed-allowed-author');
        $blocked = $this->createVideoPost($blockedAuthor, 'Blocked direct entry');
        $allowed = $this->createVideoPost($allowedAuthor, 'Allowed fallback');
        DB::table(Table::BLOCKS)->insert(['blocker_id' => $viewer->id, 'blocked_id' => $blockedAuthor->id]);
        $response = $this->withoutMiddleware()->actingAs($viewer)->getJson('/api/timeline/feed?'.http_build_query([
            'filter' => ['type' => 'reels', 'session_id' => 'blocked-seed-first', 'reels_compact' => 1,
                'reels_seed_first' => 1, 'seed_hash_id' => $blocked->hash_id],
        ]))->assertOk();
        $ids = array_column($response->json('data'), 'id');
        $this->assertContains($allowed->id, $ids);
        $this->assertNotContains($blocked->id, $ids);
        $this->assertSame(6, $response->json('meta.feed.per_page'));
    }

    public function test_reels_seed_hash_appears_first_and_pagination_has_no_duplicates(): void
    {
        $viewer = $this->createUser('reels-seed-viewer');
        $author = $this->createUser('reels-seed-author');

        $seedPost = $this->createVideoPost($author, 'Seed reel #design', now()->subHours(2));

        foreach(range(1, 65) as $index) {
            $this->createVideoPost($author, "Ranked reel {$index} #design", now()->subMinutes($index), [
                'views_count' => 200 - $index,
                'comments_count' => 20,
                'shares_count' => 10,
            ]);
        }

        $pageOne = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson("/api/timeline/feed?type=reels&page=1&session_id=reels-seed-session&seed_hash_id={$seedPost->hash_id}")
            ->assertOk();

        $pageOneIds = array_column($pageOne->json('data'), 'id');

        $this->assertSame($seedPost->id, $pageOneIds[0]);

        $pageTwo = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson("/api/timeline/feed?type=reels&page=2&session_id=reels-seed-session&seed_hash_id={$seedPost->hash_id}")
            ->assertOk();

        $pageTwoIds = array_column($pageTwo->json('data'), 'id');

        $this->assertEmpty(array_intersect($pageOneIds, $pageTwoIds));
    }

    public function test_manual_reels_refresh_excludes_current_reel_and_prioritizes_unseen_playable_reels(): void
    {
        $viewer = $this->createUser('reels-manual-refresh-viewer');
        $author = $this->createUser('reels-manual-refresh-author');

        $currentReel = $this->createVideoPost($author, 'Current reel #travel', now()->subHours(2));
        $seenReel = $this->createVideoPost($author, 'Recently seen reel #travel', now()->subHour());
        $unseenReel = $this->createVideoPost($author, 'Unseen reel #travel', now());

        $filter = http_build_query([
            'type' => 'reels',
            'session_id' => 'reels-manual-refresh-session',
            'refresh_reason' => 'manual',
            'filter' => [
                'refresh_reason' => 'manual',
                'refresh_current_id' => $currentReel->id,
                'refresh_seen_ids' => [$seenReel->id],
            ],
        ]);

        $response = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson("/api/timeline/feed?{$filter}")
            ->assertOk()
            ->assertJsonPath('meta.feed.type', 'reels');

        $postIds = array_column($response->json('data'), 'id');

        $this->assertSame($unseenReel->id, $postIds[0]);
        $this->assertNotContains($currentReel->id, $postIds);
        $this->assertContains($seenReel->id, $postIds);
    }

    public function test_reels_invalid_or_inaccessible_seed_falls_back_without_crashing(): void
    {
        $viewer = $this->createUser('reels-invalid-seed-viewer');
        $author = $this->createUser('reels-invalid-seed-author');

        $textSeed = $this->createPost($author, 'Not a reel seed', now());
        $fallbackVideo = $this->createVideoPost($author, 'Fallback reel #video', now()->subMinute());

        $response = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson("/api/timeline/feed?type=reels&session_id=reels-invalid-seed&seed_hash_id={$textSeed->hash_id}")
            ->assertOk()
            ->assertJsonPath('meta.feed.type', 'reels');

        $postIds = array_column($response->json('data'), 'id');

        $this->assertContains($fallbackVideo->id, $postIds);
        $this->assertNotContains($textSeed->id, $postIds);
    }

    public function test_reels_feed_excludes_blocked_and_muted_authors(): void
    {
        $viewer = $this->createUser('reels-safety-viewer');
        $visibleAuthor = $this->createUser('reels-visible-author');
        $mutedAuthor = $this->createUser('reels-muted-author');
        $blockedAuthor = $this->createUser('reels-blocked-author');

        $visibleVideo = $this->createVideoPost($visibleAuthor, 'Visible reel #food', now());
        $mutedVideo = $this->createVideoPost($mutedAuthor, 'Muted reel #food', now()->subMinute());
        $blockedVideo = $this->createVideoPost($blockedAuthor, 'Blocked reel #food', now()->subMinutes(2));

        DB::table(Table::MUTES)->insert([
            'muter_id' => $viewer->id,
            'muted_id' => $mutedAuthor->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table(Table::BLOCKS)->insert([
            'blocker_id' => $viewer->id,
            'blocked_id' => $blockedAuthor->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/timeline/feed?type=reels&session_id=reels-blocks')
            ->assertOk();

        $postIds = array_column($response->json('data'), 'id');

        $this->assertContains($visibleVideo->id, $postIds);
        $this->assertNotContains($mutedVideo->id, $postIds);
        $this->assertNotContains($blockedVideo->id, $postIds);
    }

    public function test_reels_video_telemetry_updates_video_metrics_and_interests(): void
    {
        $viewer = $this->createUser('reels-telemetry-viewer');
        $author = $this->createUser('reels-telemetry-author');
        $post = $this->createVideoPost($author, 'Telemetry reel #music', now());
        $media = $post->media()->first();

        $this->actingAs($viewer)
            ->withoutMiddleware()
            ->postJson('/api/timeline/telemetry/events', [
                'events' => [[
                    'event_type' => 'video_watch',
                    'post_id' => $post->id,
                    'media_id' => $media->id,
                    'watch_time_seconds' => 4,
                    'duration_seconds' => 6,
                    'completion_rate' => 0.67,
                    'session_id' => 'reels-telemetry-session',
                    'feed_type' => 'reels',
                    'source' => 'reels',
                    'position' => 1,
                    'playback_session_id' => 'reels-playback-session',
                    'is_muted' => true,
                    'first_frame_ms' => 220,
                    'stall_count' => 1,
                    'swipe_away_ms' => 4200,
                    '3s_view' => true,
                    '50p_complete' => true,
                    '95p_complete' => false,
                    'follow_after_view' => true,
                    'share_after_view' => false,
                    'mute_state' => 'muted',
                    'visible_window_index' => 1,
                ]]
            ])
            ->assertOk()
            ->assertJsonPath('data.accepted', 1);

        $this->assertDatabaseHas(Table::FEED_EVENTS, [
            'user_id' => $viewer->id,
            'post_id' => $post->id,
            'media_id' => $media->id,
            'event_type' => 'video_watch',
            'session_id' => 'reels-telemetry-session',
        ]);

        $event = \App\Models\FeedEvent::query()
            ->where('user_id', $viewer->id)
            ->where('post_id', $post->id)
            ->first();

        $this->assertSame('reels', $event->metadata['feed_type']);
        $this->assertSame(1, $event->metadata['position']);
        $this->assertSame('reels-playback-session', $event->metadata['playback_session_id']);
        $this->assertTrue($event->metadata['is_muted']);
        $this->assertSame(220.0, (float) $event->metadata['first_frame_ms']);
        $this->assertSame(1, $event->metadata['stall_count']);
        $this->assertTrue($event->metadata['3s_view']);
        $this->assertTrue($event->metadata['50p_complete']);
        $this->assertSame('muted', $event->metadata['mute_state']);

        $this->assertDatabaseHas(Table::POST_VIDEO_METRICS, [
            'post_id' => $post->id,
            'media_id' => $media->id,
        ]);

        $this->assertGreaterThan(0, $this->interestScore($viewer, 'music'));
    }

    public function test_reel_progress_batches_count_as_one_play_and_one_completion(): void
    {
        $viewer = $this->createUser('reel-progress-viewer');
        $post = $this->createVideoPost($this->createUser('reel-progress-author'), 'A twelve-second reel');
        $media = $post->media()->firstOrFail();
        $service = app(\App\Services\Timeline\VideoIntelligenceService::class);
        $session = [
            'playback_clock_version' => 2,
            'playback_session_id' => 'reel-progress-session',
            'feed_type' => 'reels',
            'duration_seconds' => 12,
        ];

        $service->record($viewer, $post, $media, $session + [
            'event_type' => 'video_play', 'watch_time_seconds' => 4, 'completion_rate' => 1 / 3,
        ]);
        $service->record($viewer, $post, $media, $session + [
            'event_type' => 'video_watch', 'watch_time_seconds' => 7, 'completion_rate' => 11 / 12,
        ]);
        $metric = $service->record($viewer, $post, $media, $session + [
            'event_type' => 'video_loop', 'watch_time_seconds' => 1, 'completion_rate' => 1, 'loop_count' => 1,
        ]);

        $this->assertEquals(1, $metric->plays_count);
        $this->assertEquals(1, $metric->completions_count);
        $this->assertEquals(1, $metric->loops_count);
        $this->assertEquals(12, $metric->watch_time_seconds);
    }

    public function test_reels_feed_exposes_topic_match_candidates_after_video_interest_is_learned(): void
    {
        $viewer = $this->createUser('reels-topic-viewer');
        $watchedAuthor = $this->createUser('reels-topic-watched-author');
        $topicAuthor = $this->createUser('reels-topic-match-author');
        $unrelatedAuthor = $this->createUser('reels-topic-unrelated-author');

        $watchedReel = $this->createVideoPost($watchedAuthor, 'Watched sports reel #sports', now()->subDays(2), [
            'comments_count' => 12,
            'bookmarks_count' => 9,
            'shares_count' => 8,
            'views_count' => 500,
        ]);
        $topicMatchedReel = $this->createVideoPost($topicAuthor, 'Fresh sports pickup reel #sports', now()->subMinutes(4), [
            'comments_count' => 14,
            'bookmarks_count' => 10,
            'shares_count' => 9,
            'views_count' => 760,
        ]);
        $unrelatedReel = $this->createVideoPost($unrelatedAuthor, 'Fresh cooking reel #cooking', now()->subMinutes(1), [
            'comments_count' => 1,
            'bookmarks_count' => 1,
            'shares_count' => 0,
            'views_count' => 18,
        ]);
        $watchedMedia = $watchedReel->media()->first();

        app(TopicExtractionService::class)->syncPostTopics($watchedReel);
        app(TopicExtractionService::class)->syncPostTopics($topicMatchedReel);
        app(TopicExtractionService::class)->syncPostTopics($unrelatedReel);

        PostVideoMetric::query()->create([
            'post_id' => $topicMatchedReel->id,
            'media_id' => $topicMatchedReel->media()->value('id'),
            'plays_count' => 70,
            'completions_count' => 58,
            'loops_count' => 8,
            'rewatches_count' => 10,
            'avg_completion_rate' => 0.94,
            'completion_rate' => 0.82,
            'skip_rate' => 0.06,
            'rewatch_rate' => 0.14,
            'intelligence_score' => 56,
        ]);

        PostVideoMetric::query()->create([
            'post_id' => $unrelatedReel->id,
            'media_id' => $unrelatedReel->media()->value('id'),
            'plays_count' => 35,
            'completions_count' => 10,
            'loops_count' => 1,
            'rewatches_count' => 1,
            'avg_completion_rate' => 0.28,
            'completion_rate' => 0.22,
            'skip_rate' => 0.42,
            'rewatch_rate' => 0.03,
            'intelligence_score' => -8,
        ]);

        $this->actingAs($viewer)
            ->withoutMiddleware()
            ->postJson('/api/timeline/telemetry/events', [
                'events' => [[
                    'event_type' => 'video_complete',
                    'post_id' => $watchedReel->id,
                    'media_id' => $watchedMedia->id,
                    'watch_time_seconds' => 9,
                    'duration_seconds' => 9,
                    'completion_rate' => 1,
                    'session_id' => 'reels-topic-interest-session',
                    'feed_type' => 'reels',
                    'source' => 'reels',
                    'position' => 1,
                ]],
            ])
            ->assertOk()
            ->assertJsonPath('data.accepted', 1);

        $response = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/timeline/feed?type=reels&session_id=reels-topic-match-session&debug_ranking=1')
            ->assertOk()
            ->assertJsonPath('meta.feed.rank_version', 'reels_ranking_v2')
            ->assertJsonPath('meta.feed.re_rank_allowed', true);

        $candidateSources = $response->json('meta.feed.candidate_sources');
        $postIds = array_column($response->json('data'), 'id');

        $this->assertContains('topic_match', $candidateSources);
        $this->assertGreaterThan(0, $this->interestScore($viewer, 'sports'));
        $this->assertContains($topicMatchedReel->id, $postIds);
        $this->assertContains($unrelatedReel->id, $postIds);
        $this->assertLessThan(
            array_search($unrelatedReel->id, $postIds, true),
            array_search($topicMatchedReel->id, $postIds, true)
        );
    }

    public function test_reels_ranking_prefers_retention_quality_over_simple_recency(): void
    {
        $viewer = $this->createUser('reels-retention-viewer');
        $author = $this->createUser('reels-retention-author');

        $newSkippedReel = $this->createVideoPost($author, 'Brand new low retention reel #dance', now());
        $oldLovedReel = $this->createVideoPost($author, 'Older high retention reel #dance', now()->subDays(3));

        PostVideoMetric::query()->create([
            'post_id' => $newSkippedReel->id,
            'media_id' => $newSkippedReel->media()->value('id'),
            'plays_count' => 40,
            'skips_count' => 34,
            'avg_completion_rate' => 0.18,
            'completion_rate' => 0.05,
            'skip_rate' => 0.85,
            'intelligence_score' => -35,
        ]);

        PostVideoMetric::query()->create([
            'post_id' => $oldLovedReel->id,
            'media_id' => $oldLovedReel->media()->value('id'),
            'plays_count' => 40,
            'completions_count' => 32,
            'loops_count' => 8,
            'rewatches_count' => 10,
            'avg_completion_rate' => 0.98,
            'completion_rate' => 0.80,
            'skip_rate' => 0.05,
            'rewatch_rate' => 0.25,
            'intelligence_score' => 62,
        ]);

        $response = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/timeline/feed?type=reels&session_id=reels-retention-quality')
            ->assertOk();

        $postIds = array_column($response->json('data'), 'id');

        $this->assertLessThan(
            array_search($newSkippedReel->id, $postIds, true),
            array_search($oldLovedReel->id, $postIds, true)
        );
    }

    public function test_reels_seen_video_is_suppressed_after_app_reopen_but_topic_interest_remains(): void
    {
        $viewer = $this->createUser('reels-reopen-viewer');
        $author = $this->createUser('reels-reopen-author');

        $seenReel = $this->createVideoPost($author, 'Watched high retention reel #music', now(), [
            'comments_count' => 30,
            'bookmarks_count' => 30,
            'shares_count' => 30,
            'views_count' => 1000,
        ]);
        $alternativeReel = $this->createVideoPost($author, 'Related fresh replacement reel #music', now()->subMinutes(5), [
            'comments_count' => 1,
            'bookmarks_count' => 1,
            'shares_count' => 1,
            'views_count' => 20,
        ]);
        $media = $seenReel->media()->first();

        PostVideoMetric::query()->create([
            'post_id' => $seenReel->id,
            'media_id' => $media->id,
            'plays_count' => 60,
            'completions_count' => 54,
            'loops_count' => 12,
            'rewatches_count' => 16,
            'avg_completion_rate' => 1.10,
            'completion_rate' => 0.90,
            'skip_rate' => 0.02,
            'rewatch_rate' => 0.27,
            'intelligence_score' => 65,
        ]);

        $this->actingAs($viewer)
            ->withoutMiddleware()
            ->postJson('/api/timeline/telemetry/events', [
                'events' => [[
                    'event_type' => 'video_complete',
                    'post_id' => $seenReel->id,
                    'media_id' => $media->id,
                    'watch_time_seconds' => 12,
                    'duration_seconds' => 12,
                    'completion_rate' => 1,
                    'session_id' => 'reels-old-app-session',
                    'feed_type' => 'reels',
                    'source' => 'reels',
                    'position' => 1,
                ]],
            ])
            ->assertOk()
            ->assertJsonPath('data.accepted', 1);

        $feedResponse = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/timeline/feed?type=reels&session_id=reels-new-app-session')
            ->assertOk();

        $feedIds = array_column($feedResponse->json('data'), 'id');

        $this->assertContains($alternativeReel->id, $feedIds);
        $this->assertNotContains($seenReel->id, $feedIds, 'Recently seen Reels must stay out while unseen inventory exists.');
        $this->assertGreaterThan(0, $this->interestScore($viewer, 'music'));
    }

    public function test_recently_seen_reels_stay_out_of_early_slots_when_unseen_pool_exists(): void
    {
        $viewer = $this->createUser('reels-unseen-pool-viewer');
        $seenAuthor = $this->createUser('reels-unseen-pool-seen-author');

        $seenReel = $this->createVideoPost($seenAuthor, 'Already watched hero reel #travel', now(), [
            'comments_count' => 40,
            'bookmarks_count' => 40,
            'shares_count' => 40,
            'views_count' => 4000,
        ]);
        $seenMedia = $seenReel->media()->first();

        PostVideoMetric::query()->create([
            'post_id' => $seenReel->id,
            'media_id' => $seenMedia->id,
            'plays_count' => 120,
            'completions_count' => 110,
            'loops_count' => 24,
            'rewatches_count' => 28,
            'avg_completion_rate' => 1.16,
            'completion_rate' => 0.91,
            'skip_rate' => 0.01,
            'rewatch_rate' => 0.23,
            'intelligence_score' => 65,
        ]);

        foreach(range(1, 14) as $index) {
            $author = $this->createUser("reels-unseen-pool-alt-{$index}");
            $this->createVideoPost($author, "Fresh unseen reel {$index} #travel", now()->subMinutes($index), [
                'comments_count' => 2,
                'bookmarks_count' => 2,
                'shares_count' => 1,
                'views_count' => 40 + $index,
            ]);
        }

        $this->actingAs($viewer)
            ->withoutMiddleware()
            ->postJson('/api/timeline/telemetry/events', [
                'events' => [[
                    'event_type' => 'video_complete',
                    'post_id' => $seenReel->id,
                    'media_id' => $seenMedia->id,
                    'watch_time_seconds' => 11,
                    'duration_seconds' => 11,
                    'completion_rate' => 1,
                    'session_id' => 'reels-unseen-pool-old-session',
                    'feed_type' => 'reels',
                    'source' => 'reels',
                    'position' => 1,
                ]],
            ])
            ->assertOk()
            ->assertJsonPath('data.accepted', 1);

        $response = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/timeline/feed?type=reels&session_id=reels-unseen-pool-new-session')
            ->assertOk();

        $postIds = array_column($response->json('data'), 'id');

        $this->assertNotContains($seenReel->id, array_slice($postIds, 0, 10));
    }

    public function test_reels_skip_event_suppresses_a_quickly_skipped_reel_after_reopen(): void
    {
        $viewer = $this->createUser('reels-skip-viewer');
        $author = $this->createUser('reels-skip-author');

        $skippedReel = $this->createVideoPost($author, 'Quickly skipped reel #sports', now(), [
            'comments_count' => 20,
            'bookmarks_count' => 20,
            'shares_count' => 20,
            'views_count' => 1800,
        ]);
        $replacementReel = $this->createVideoPost($author, 'Fresh replacement reel #sports', now()->subMinutes(4), [
            'comments_count' => 2,
            'bookmarks_count' => 1,
            'shares_count' => 1,
            'views_count' => 20,
        ]);
        $media = $skippedReel->media()->first();

        PostVideoMetric::query()->create([
            'post_id' => $skippedReel->id,
            'media_id' => $media->id,
            'plays_count' => 90,
            'completions_count' => 82,
            'loops_count' => 10,
            'rewatches_count' => 9,
            'avg_completion_rate' => 0.94,
            'completion_rate' => 0.83,
            'skip_rate' => 0.03,
            'rewatch_rate' => 0.10,
            'intelligence_score' => 58,
        ]);

        $this->actingAs($viewer)
            ->withoutMiddleware()
            ->postJson('/api/timeline/telemetry/events', [
                'events' => [[
                    'event_type' => 'video_skip',
                    'post_id' => $skippedReel->id,
                    'media_id' => $media->id,
                    'watch_time_seconds' => 0.2,
                    'duration_seconds' => 9,
                    'completion_rate' => 0.02,
                    'session_id' => 'reels-skip-old-session',
                    'feed_type' => 'reels',
                    'source' => 'reels',
                    'position' => 1,
                ]],
            ])
            ->assertOk()
            ->assertJsonPath('data.accepted', 1);

        $response = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/timeline/feed?type=reels&session_id=reels-skip-new-session')
            ->assertOk();

        $postIds = array_column($response->json('data'), 'id');
        $this->assertDatabaseHas(Table::FEED_EVENTS, [
            'user_id' => $viewer->id,
            'post_id' => $skippedReel->id,
            'event_type' => 'video_skip',
        ]);
        $this->assertContains($replacementReel->id, $postIds);
        $this->assertNotContains($skippedReel->id, $postIds, 'A skipped Reel must stay out while a fresh replacement exists.');
    }

    public function test_reels_ranking_limits_single_author_takeover_when_alternatives_exist(): void
    {
        $viewer = $this->createUser('reels-diversity-viewer');
        $dominantAuthor = $this->createUser('reels-dominant-author');

        $dominantIds = [];

        foreach(range(1, 4) as $index) {
            $post = $this->createVideoPost($dominantAuthor, "Dominant reel {$index} #tech", now()->subMinutes($index), [
                'comments_count' => 18,
                'bookmarks_count' => 18,
                'shares_count' => 18,
                'views_count' => 1000 + $index,
            ]);

            $dominantIds[] = $post->id;

            PostVideoMetric::query()->create([
                'post_id' => $post->id,
                'media_id' => $post->media()->value('id'),
                'plays_count' => 60,
                'completions_count' => 48,
                'loops_count' => 8,
                'rewatches_count' => 7,
                'avg_completion_rate' => 0.95,
                'completion_rate' => 0.80,
                'skip_rate' => 0.05,
                'rewatch_rate' => 0.12,
                'intelligence_score' => 59,
            ]);
        }

        foreach(range(1, 4) as $index) {
            $author = $this->createUser("reels-diversity-alt-{$index}");
            $post = $this->createVideoPost($author, "Alternative reel {$index} #tech", now()->subMinutes(10 + $index), [
                'comments_count' => 14,
                'bookmarks_count' => 14,
                'shares_count' => 14,
                'views_count' => 900 + $index,
            ]);

            PostVideoMetric::query()->create([
                'post_id' => $post->id,
                'media_id' => $post->media()->value('id'),
                'plays_count' => 58,
                'completions_count' => 44,
                'loops_count' => 7,
                'rewatches_count' => 6,
                'avg_completion_rate' => 0.92,
                'completion_rate' => 0.76,
                'skip_rate' => 0.06,
                'rewatch_rate' => 0.10,
                'intelligence_score' => 55,
            ]);
        }

        $response = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/timeline/feed?type=reels&session_id=reels-author-diversity')
            ->assertOk();

        $postIds = array_column($response->json('data'), 'id');
        $topThreeDominantCount = count(array_intersect(array_slice($postIds, 0, 3), $dominantIds));

        $this->assertLessThanOrEqual(2, $topThreeDominantCount);
    }

    public function test_reels_not_interested_event_excludes_the_reel_and_records_negative_interest(): void
    {
        $viewer = $this->createUser('reels-not-interested-viewer');
        $author = $this->createUser('reels-not-interested-author');
        $alternateAuthor = $this->createUser('reels-not-interested-alt-author');

        $suppressedReel = $this->createVideoPost($author, 'Do not show me this reel #fashion', now(), [
            'comments_count' => 18,
            'bookmarks_count' => 14,
            'shares_count' => 12,
            'views_count' => 950,
        ]);
        $alternateReel = $this->createVideoPost($alternateAuthor, 'Fresh fashion alternative reel #fashion', now()->subMinutes(4), [
            'comments_count' => 4,
            'bookmarks_count' => 4,
            'shares_count' => 3,
            'views_count' => 140,
        ]);

        $this->actingAs($viewer)
            ->withoutMiddleware()
            ->postJson('/api/timeline/telemetry/events', [
                'events' => [[
                    'event_type' => 'post_not_interested',
                    'post_id' => $suppressedReel->id,
                    'session_id' => 'reels-not-interested-old-session',
                    'feed_type' => 'reels',
                    'source' => 'reels',
                    'position' => 1,
                ]],
            ])
            ->assertOk()
            ->assertJsonPath('data.accepted', 1);

        $this->assertDatabaseHas(Table::FEED_EVENTS, [
            'user_id' => $viewer->id,
            'post_id' => $suppressedReel->id,
            'event_type' => 'post_not_interested',
        ]);
        $this->assertLessThan(0, $this->interestScore($viewer, 'fashion'));

        $response = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/timeline/feed?type=reels&session_id=reels-not-interested-new-session')
            ->assertOk();

        $postIds = array_column($response->json('data'), 'id');

        $this->assertContains($alternateReel->id, $postIds);
        $this->assertNotContains($suppressedReel->id, $postIds);
    }

    public function test_reels_hide_event_never_reintroduces_the_same_reel_in_fallback_slots(): void
    {
        $viewer = $this->createUser('reels-hide-viewer');
        $author = $this->createUser('reels-hide-author');
        $alternateAuthor = $this->createUser('reels-hide-alt-author');

        $hiddenReel = $this->createVideoPost($author, 'Hide this reel forever #travel', now(), [
            'comments_count' => 24,
            'bookmarks_count' => 20,
            'shares_count' => 18,
            'views_count' => 1200,
        ]);
        $remainingReel = $this->createVideoPost($alternateAuthor, 'Only remaining travel reel #travel', now()->subMinutes(6), [
            'comments_count' => 2,
            'bookmarks_count' => 2,
            'shares_count' => 1,
            'views_count' => 60,
        ]);

        $this->actingAs($viewer)
            ->withoutMiddleware()
            ->postJson('/api/timeline/telemetry/events', [
                'events' => [[
                    'event_type' => 'post_hide',
                    'post_id' => $hiddenReel->id,
                    'session_id' => 'reels-hide-old-session',
                    'feed_type' => 'reels',
                    'source' => 'reels',
                    'position' => 1,
                ]],
            ])
            ->assertOk()
            ->assertJsonPath('data.accepted', 1);

        $response = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/timeline/feed?type=reels&session_id=reels-hide-new-session')
            ->assertOk();

        $postIds = array_column($response->json('data'), 'id');

        $this->assertContains($remainingReel->id, $postIds);
        $this->assertNotContains($hiddenReel->id, $postIds);
    }

    private function interestScore(User $user, string $topic): float
    {
        return (float) \App\Models\UserInterestScore::query()
            ->where('user_id', $user->id)
            ->where('topic', $topic)
            ->value('score');
    }

    private function createUser(string $username, UserType $type = UserType::AUTHOR): User
    {
        $user = User::query()->create([
            'first_name' => 'Test',
            'last_name' => 'User',
            'username' => $username,
            'caption' => '@' . $username,
            'email' => "{$username}@example.com",
            'phone' => '',
            'website' => '',
            'bio' => '',
            'country' => null,
            'city' => null,
            'birth_day' => null,
            'birth_month' => null,
            'birth_year' => null,
            'age' => null,
            'gender' => 'male',
            'last_active' => now()->timestamp,
            'language' => 'en',
            'avatar' => null,
            'cover' => null,
            'verified' => false,
            'tips' => [],
            'email_verified_at' => now(),
            'password' => Hash::make('password'),
            'role' => UserRole::USER,
            'theme' => 'light',
            'publications_count' => 0,
            'followers_count' => 0,
            'following_count' => 0,
            'status' => UserStatus::ACTIVE,
            'type' => $type,
        ]);

        UserNotificationSettings::query()->create([
            'user_id' => $user->id,
            'type' => NotificationType::EMAIL,
        ]);

        UserNotificationSettings::query()->create([
            'user_id' => $user->id,
            'type' => NotificationType::PUSH,
        ]);

        return $user;
    }

    private function createPost(User $author, string $content, $createdAt = null, array $overrides = []): Post
    {
        $createdAt = $createdAt ?: now();

        return Post::query()->create(array_merge([
            'user_id' => $author->id,
            'quote_post_id' => null,
            'title' => '',
            'content' => $content,
            'status' => PostStatus::ACTIVE,
            'type' => PostType::TEXT,
            'text_language' => 'en',
            'edited' => false,
            'profile_pinned' => false,
            'global_pinned' => false,
            'is_sensitive' => false,
            'is_ai_generated' => false,
            'views_count' => 0,
            'comments_count' => 0,
            'shares_count' => 0,
            'bookmarks_count' => 0,
            'quotes_count' => 0,
            'preview_lqip_base64' => null,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ], $overrides));
    }

    private function createVideoPost(User $author, string $content, $createdAt = null, array $postOverrides = [], MediaStatus $mediaStatus = MediaStatus::PROCESSED): Post
    {
        $post = $this->createPost($author, $content, $createdAt, array_merge([
            'type' => PostType::VIDEO,
        ], $postOverrides));

        $this->createVideoMedia($post, 12, $mediaStatus);

        return $post;
    }

    private function createVideoMedia(Post $post, int $durationSeconds, MediaStatus $status = MediaStatus::PROCESSED): Media
    {
        return $post->media()->create([
            'source_path' => "posts/videos/{$post->id}.mp4",
            'thumbnail_path' => "posts/video_thumbnails/{$post->id}.jpg",
            'type' => MediaType::VIDEO,
            'status' => $status,
            'disk' => 'public',
            'thumbnail_disk' => 'public',
            'extension' => 'mp4',
            'visibility' => MediaVisibility::VISIBLE,
            'mime' => 'video/mp4',
            'size' => '100',
            'thumbnail_size' => '10',
            'order' => 0,
            'metadata' => [
                'duration' => [
                    'seconds' => $durationSeconds,
                    'formatted' => "0:{$durationSeconds}",
                ],
                'duration_seconds' => $durationSeconds,
                'aspect_ratio' => 0.5625,
                'is_portrait' => true,
            ],
        ]);
    }
}
