<?php

namespace Tests\Feature;

use App\Enums\NotificationType;
use App\Database\Configs\Table;
use App\Enums\Post\PostStatus;
use App\Enums\Post\PostType;
use App\Enums\User\FollowStatus;
use App\Enums\User\UserRole;
use App\Enums\User\UserStatus;
use App\Enums\User\UserType;
use App\Models\Bookmark;
use App\Models\Comment;
use App\Models\Post;
use App\Models\User;
use App\Models\UserNotificationSettings;
use App\Services\Timeline\UserInterestService;
use App\Services\Timeline\CandidateGenerationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Mockery;
use Tests\TestCase;

class ColdStartTimelineFeedTest extends TestCase
{
    use RefreshDatabase;

    public function test_confirmed_qa_exposure_updates_seen_state_without_public_metrics(): void
    {
        $viewer = $this->createUser('qa-exposure-viewer');
        $viewer->forceFill(['is_feed_test_account' => true])->save();
        $author = $this->createUser('qa-exposure-author');
        $post = $this->createPost($author, 'Organic post visited by QA', now());
        \Illuminate\Support\Facades\Queue::fake();
        $payload = ['event_id' => (string) \Illuminate\Support\Str::uuid(), 'idempotency_key' => 'qa-seen-projection',
            'event_name' => 'impression', 'object_type' => 'post', 'object_id' => (string) $post->id,
            'surface' => 'feed', 'session_id' => 'qa-seen-session', 'payload_version' => 1,
            'consent_state' => 'granted', 'metadata' => ['exposure_id' => 'qa-seen-exposure']];
        $this->actingAs($viewer)->withoutMiddleware()->postJson('/api/events', ['events' => [$payload]])->assertOk();
        $ingest = \App\Models\EventIngest::firstOrFail();
        app(\App\Services\Events\EventIngestionService::class)->process($ingest);
        $this->assertDatabaseHas('feed_seen_summaries', ['user_id' => $viewer->id, 'post_id' => $post->id]);
        $this->assertDatabaseCount('feed_events', 0);
        $this->assertDatabaseCount('platform_events', 1);
    }

    public function test_following_resume_never_falls_back_to_unfollowed_authors(): void
    {
        config(['feed.enabled' => true]);
        $viewer = $this->createUser('following-resume-viewer');
        $other = $this->createUser('following-resume-other');
        $post = $this->createPost($other, 'Must not enter Following', now());
        $this->actingAs($viewer)->withoutMiddleware()->postJson('/api/timeline/feed/resume', [
            'filter' => ['type' => 'following', 'session_id' => 'following-resumed', 'resume_post_ids' => [$post->id]],
        ])->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_home_continues_past_candidate_window_without_duplicates(): void
    {
        config(['feed.enabled' => true, 'post.paginate_per' => 25]);
        $viewer = $this->createUser('continuation-viewer');
        $author = $this->createUser('continuation-author');
        foreach (range(1, 105) as $i) $this->createPost($author, 'Continuation '.$i, now()->subMinutes($i));
        $this->actingAs($viewer)->withoutMiddleware();
        $ids = [];
        foreach (range(1, 5) as $page) {
            $response = $this->getJson('/api/timeline/feed?'.http_build_query([
                'type' => 'for_you', 'session_id' => 'continuation-window', 'page' => $page, 'candidate_limit' => 100,
            ]))->assertOk();
            $ids = [...$ids, ...array_column($response->json('data'), 'id')];
            $this->assertSame($page < 5, $response->json('meta.feed.has_more'));
        }
        $this->assertCount(105, $ids);
        $this->assertCount(105, array_unique($ids));
    }

    public function test_fast_start_session_continues_through_the_full_historical_inventory(): void
    {
        Cache::flush();
        config(['post.paginate_per' => 25]);
        $viewer = $this->createUser('fast-history-viewer');
        $author = $this->createUser('fast-history-author');
        $expected = [];
        foreach (range(1, 205) as $index) {
            $expected[] = $this->createPost($author, "Historical inventory $index", now()->subMinutes($index))->id;
        }

        $this->actingAs($viewer)->withoutMiddleware();
        $ids = [];
        $cursor = null;
        for ($page = 1; $page <= 12; $page++) {
            $query = ['type' => 'for_you', 'session_id' => 'fast-history-session', 'page' => $page,
                'refresh_reason' => 'warm', 'fast_start' => 1];
            if($cursor) $query['cursor'] = $cursor;
            $response = $this->getJson('/api/timeline/feed?'.http_build_query($query))->assertOk();
            $ids = [...$ids, ...array_column($response->json('data'), 'id')];
            $cursor = $response->json('meta.feed.next_cursor');
            if(!$cursor) break;
        }

        $this->assertCount(count($expected), $ids);
        $this->assertCount(count($expected), array_unique($ids));
        $this->assertEqualsCanonicalizing($expected, $ids);
    }

    public function test_policy_home_alternates_authors_when_inventory_allows(): void
    {
        config(['feed.enabled' => true]);
        $viewer = $this->createUser('diversity-viewer');
        $first = $this->createUser('diversity-first');
        $second = $this->createUser('diversity-second');
        foreach (range(1, 4) as $i) {
            $this->createPost($first, 'Diverse first '.$i, now()->subMinutes($i));
            $this->createPost($second, 'Diverse second '.$i, now()->subMinutes($i + 10));
        }
        $result = app(\App\Services\Timeline\FeedService::class)->getFeed($viewer, ['type' => 'for_you', 'session_id' => 'diversity-policy']);
        $authors = $result->posts->pluck('user_id')->all();
        $this->assertCount(8, $authors);
        foreach (range(1, 7) as $i) $this->assertNotSame($authors[$i - 1], $authors[$i]);
    }

    public function test_general_home_feed_keeps_confirmed_test_posts_in_the_public_inventory(): void
    {
        // Public feed eligibility must not depend on whether content came from QA.
        config(['feed.enabled' => false, 'feed.pilot_user_ids' => [], 'feed.synthetic_viewer_ids' => []]);
        $viewer = $this->createUser('policy-general');
        $realAuthor = $this->createUser('policy-real');
        $testAuthor = $this->createUser('policy-test');
        $testAuthor->forceFill(['is_feed_test_account' => true])->save();
        $real = $this->createPost($realAuthor, 'Organic policy post #music', now()->subMinute());
        $synthetic = $this->createPost($testAuthor, 'Confirmed fixture #music', now());
        $synthetic->forceFill(['feed_origin' => 'synthetic'])->save();
        $this->actingAs($viewer)->withoutMiddleware();
        $first = $this->getJson('/api/timeline/feed?type=for_you&session_id=policy-same-session&refresh_reason=warm&fast_start=1')
            ->assertOk();
        $this->assertContains($real->id, array_column($first->json('data'), 'id'));
        $this->assertContains($synthetic->id, array_column($first->json('data'), 'id'));
    }

    public function test_home_resume_excludes_already_displayed_posts(): void
    {
        $viewer = $this->createUser('resume-home');
        $author = $this->createUser('resume-author');
        $seen = $this->createPost($author, 'Already displayed', now());
        $next = $this->createPost($author, 'Continue after cached posts', now()->subMinute());
        $response = $this->actingAs($viewer)->withoutMiddleware()->postJson('/api/timeline/feed/resume', [
            'filter' => ['type' => 'for_you', 'session_id' => 'new-resume-session', 'resume_post_ids' => [$seen->id]],
        ])->assertOk();
        $this->assertNotContains($seen->id, array_column($response->json('data'), 'id'));
        $this->assertContains($next->id, array_column($response->json('data'), 'id'));
    }

    public function test_seen_summary_deduplicates_one_exposure_and_preserves_cooldown_time(): void
    {
        $viewer = $this->createUser('summary-viewer');
        $author = $this->createUser('summary-author');
        $post = $this->createPost($author, 'Summary fixture', now());
        $service = app(\App\Services\Timeline\FeedTelemetryService::class);
        $at = now()->subHours(23)->toIso8601String();
        $payload = ['event_type' => 'post_impression', 'session_id' => 'summary-session',
            'exposure_id' => 'one-exposure', 'occurred_at' => $at];
        $service->record($viewer, $post, $payload);
        $service->record($viewer, $post, array_merge($payload, ['occurred_at' => now()->toIso8601String()]));
        $row = DB::table('feed_seen_summaries')->where('user_id', $viewer->id)->first();
        $this->assertSame(1, (int) $row->exposures_count);
        $this->assertLessThanOrEqual(2, abs(\Illuminate\Support\Carbon::parse($row->last_seen_at)->diffInSeconds($at)));
        $this->assertContains($post->id, app(\App\Services\Timeline\FeedSeenService::class)->recentIds($viewer->id));
        $this->travel(2)->hours();
        $this->assertNotContains($post->id, app(\App\Services\Timeline\FeedSeenService::class)->recentIds($viewer->id));
    }

    public function test_fast_home_prioritizes_fresh_posts_then_refills_with_older_seen_posts(): void
    {
        Cache::flush();
        config(['post.paginate_per' => 2]);
        $viewer = $this->createUser('unseen-fast-viewer');
        $author = $this->createUser('unseen-fast-author');
        $seen = $this->createPost($author, 'Newest but already seen', now());
        $oldSeen = $this->createPost($author, 'Seen more than a day ago', now()->subDays(35));
        $unseen = $this->createPost($author, 'Unseen recent post', now()->subMinutes(2));
        $olderUnseen = $this->createPost($author, 'Older unseen post', now()->subMinutes(3));
        $lastUnseen = $this->createPost($author, 'Last unseen post', now()->subMinutes(4));
        foreach([[$seen->id, now()->subHours(23)], [$oldSeen->id, now()->subDays(35)]] as [$id, $at]) {
            DB::table(Table::FEED_EVENTS)->insert([
                'user_id' => $viewer->id, 'post_id' => $id,
                'event_type' => 'post_impression', 'session_id' => 'previous-open',
                'created_at' => $at, 'updated_at' => $at,
            ]);
        }
        $this->actingAs($viewer)->withoutMiddleware();
        $first = $this->getJson('/api/timeline/feed?type=for_you&page=1&session_id=unseen-fast&refresh_reason=warm&fast_start=1')
            ->assertOk();
        $this->assertEqualsCanonicalizing([$unseen->id, $olderUnseen->id], array_column($first->json('data'), 'id'));

        $second = $this->getJson('/api/timeline/feed?'.http_build_query([
            'type' => 'for_you', 'session_id' => 'unseen-fast',
            'cursor' => $first->json('meta.feed.next_cursor'),
        ]))->assertOk();
        $secondIds = array_column($second->json('data'), 'id');
        $this->assertEqualsCanonicalizing([$lastUnseen->id, $oldSeen->id], $secondIds);
        $this->assertNotContains($seen->id, array_column($first->json('data'), 'id'));
        $this->assertNotContains($seen->id, $secondIds, 'Recently viewed posts stay out while older inventory exists.');
    }

    public function test_fast_home_refills_a_partially_unseen_page_with_least_recently_seen_posts(): void
    {
        Cache::flush();
        config(['post.paginate_per' => 3, 'feed.seen_once_backfill_complete' => true]);
        $viewer = $this->createUser('partial-refill-viewer');
        $author = $this->createUser('partial-refill-author');
        $unseen = $this->createPost($author, 'Only unseen post', now());
        $seenOlder = $this->createPost($author, 'Least recently seen', now()->subDays(2));
        $seenNewer = $this->createPost($author, 'More recently seen', now()->subDays(3));
        DB::table('feed_seen_summaries')->insert([
            ['user_id' => $viewer->id, 'post_id' => $seenOlder->id,
                'last_seen_at' => now()->subDays(30), 'exposures_count' => 4],
            ['user_id' => $viewer->id, 'post_id' => $seenNewer->id,
                'last_seen_at' => now()->subDays(1), 'exposures_count' => 1],
        ]);

        $response = $this->actingAs($viewer)->withoutMiddleware()
            ->getJson('/api/timeline/feed?type=for_you&session_id=partial-refill&refresh_reason=warm&fast_start=1')
            ->assertOk();

        $this->assertSame([$unseen->id, $seenOlder->id, $seenNewer->id], array_column($response->json('data'), 'id'));
    }

    public function test_home_ranking_keeps_newer_recency_band_ahead_of_followed_archive_posts(): void
    {
        Cache::flush();
        config(['feed.enabled' => false, 'post.paginate_per' => 10]);
        $viewer = $this->createUser('home-band-viewer');
        $followedAuthor = $this->createUser('home-band-followed');
        $newAuthor = $this->createUser('home-band-new');
        DB::table(Table::FOLLOWS)->insert([
            'follower_id' => $viewer->id, 'following_id' => $followedAuthor->id,
            'status' => FollowStatus::FOLLOWING->value, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $archive = $this->createPost($followedAuthor, 'Followed archive post', now()->subDays(2));
        $recent = $this->createPost($newAuthor, 'Recent discovery post', now()->subHours(2));

        $response = $this->actingAs($viewer)->withoutMiddleware()
            ->getJson('/api/timeline/feed?type=for_you&session_id=home-band&refresh_reason=warm&fast_start=1')
            ->assertOk();

        $ids = array_column($response->json('data'), 'id');
        $this->assertSame($recent->id, $ids[0]);
        $this->assertContains($archive->id, $ids);
    }

    public function test_fast_home_refills_after_recent_posts_are_exhausted_instead_of_showing_empty(): void
    {
        Cache::flush();
        config(['post.paginate_per' => 2]);
        $viewer = $this->createUser('fast-unseen-cache-viewer');
        $author = $this->createUser('fast-unseen-cache-author');
        $seenNewest = $this->createPost($author, 'Seen newest cached post', now());
        $seenOlder = $this->createPost($author, 'Seen older cached post', now()->subMinute());
        $freshNewest = $this->createPost($author, 'Fresh post outside public cache', now()->subMinutes(2));
        $freshOlder = $this->createPost($author, 'Second fresh post outside public cache', now()->subMinutes(3));

        foreach([$seenNewest, $seenOlder] as $post) {
            DB::table(Table::FEED_EVENTS)->insert([
                'user_id' => $viewer->id,
                'post_id' => $post->id,
                'event_type' => 'post_impression',
                'session_id' => 'previous-home-open',
                'created_at' => now()->subHours(2),
                'updated_at' => now()->subHours(2),
            ]);
        }

        Cache::put('timeline.feed.fast_start.public_post_ids.v1.300', [$seenNewest->id, $seenOlder->id], now()->addSeconds(30));

        $response = $this->actingAs($viewer)->withoutMiddleware()
            ->getJson('/api/timeline/feed?type=for_you&session_id=fast-unseen-cache&refresh_reason=warm&fast_start=1')
            ->assertOk();

        $this->assertEqualsCanonicalizing([$freshNewest->id, $freshOlder->id], array_column($response->json('data'), 'id'));
        $this->assertNotContains($seenNewest->id, array_column($response->json('data'), 'id'));
        $this->assertNotContains($seenOlder->id, array_column($response->json('data'), 'id'));

        foreach([$freshNewest, $freshOlder] as $post) {
            DB::table('feed_seen_summaries')->insert([
                'user_id' => $viewer->id, 'post_id' => $post->id,
                'last_seen_at' => now(), 'exposures_count' => 1,
            ]);
        }
        $exhausted = $this->getJson('/api/timeline/feed?type=for_you&session_id=fast-unseen-empty&refresh_reason=return&fast_start=1')
            ->assertOk();
        $firstIds = array_column($exhausted->json('data'), 'id');
        $this->assertNotEmpty($firstIds);
        $this->assertSame(2, count($firstIds));
        $continued = $this->getJson('/api/timeline/feed?'.http_build_query([
            'type' => 'for_you', 'session_id' => 'fast-unseen-empty',
            'cursor' => $exhausted->json('meta.feed.next_cursor'),
        ]))->assertOk();
        $allIds = [...$firstIds, ...array_column($continued->json('data'), 'id')];
        $this->assertSame(4, count(array_unique($allIds)));
        $this->assertContains($seenNewest->id, $allIds);
        $this->assertContains($seenOlder->id, $allIds);
        $this->assertContains($freshNewest->id, $allIds);
        $this->assertContains($freshOlder->id, $allIds);
    }

    public function test_seen_backfill_includes_retained_events_older_than_thirty_days(): void
    {
        Cache::flush();
        $viewer = $this->createUser('seen-backfill-viewer');
        $author = $this->createUser('seen-backfill-author');
        $seen = $this->createPost($author, 'Historic seen post', now()->subDays(45));
        $unseen = $this->createPost($author, 'New unseen post', now());
        $at = now()->subDays(45);
        DB::table(Table::FEED_EVENTS)->insert([
            'user_id' => $viewer->id,
            'post_id' => $seen->id,
            'event_type' => 'post_impression',
            'session_id' => 'historic-session',
            'created_at' => $at,
            'updated_at' => $at,
        ]);

        $this->artisan('feed:backfill-seen --limit=100')->assertSuccessful();
        $this->assertDatabaseHas('feed_seen_summaries', [
            'user_id' => $viewer->id, 'post_id' => $seen->id,
        ]);

        $response = $this->actingAs($viewer)->withoutMiddleware()
            ->getJson('/api/timeline/feed?type=for_you&session_id=seen-backfill&refresh_reason=warm&fast_start=1')
            ->assertOk();
        $ids = array_column($response->json('data'), 'id');
        $this->assertContains($unseen->id, $ids);
        $this->assertContains($seen->id, $ids, 'Older posts remain eligible after the recent-seen window.');
    }

    public function test_cached_following_feed_excludes_an_author_immediately_after_unfollow(): void
    {
        Cache::flush();
        $viewer = $this->createUser('cached-follow-viewer');
        $author = $this->createUser('cached-follow-author');
        $post = $this->createPost($author, 'A followed post', now());
        DB::table(Table::FOLLOWS)->insert([
            'follower_id' => $viewer->id, 'following_id' => $author->id,
            'status' => FollowStatus::FOLLOWING->value,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs($viewer)->withoutMiddleware();
        $url = '/api/timeline/feed?type=following&session_id=cached-follow';
        $this->getJson($url)->assertOk()->assertJsonPath('data.0.id', $post->id);
        DB::table(Table::FOLLOWS)->where('follower_id', $viewer->id)->delete();
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_fast_start_only_hydrates_the_requested_page_and_keeps_its_session_order(): void
    {
        Cache::flush();
        config(['post.paginate_per' => 2]);
        $viewer = $this->createUser('fast-page-viewer');
        $author = $this->createUser('fast-page-author');
        $ids = [];
        foreach (range(1, 5) as $index) {
            $ids[] = $this->createPost($author, "Fast page $index", now()->subMinutes($index))->id;
        }
        $hydratedIds = [];
        Post::retrieved(function (Post $post) use (&$hydratedIds) {
            $hydratedIds[] = $post->id;
        });

        $this->actingAs($viewer)->withoutMiddleware();
        $first = $this->getJson('/api/timeline/feed?type=for_you&page=1&session_id=fast-page&refresh_reason=warm&fast_start=1')
            ->assertOk();
        $firstIds = array_column($first->json('data'), 'id');
        $this->assertCount(2, $firstIds);
        $this->assertEmpty(array_diff($firstIds, $ids));
        $this->assertEmpty(array_diff($hydratedIds, $firstIds));
        $cursor = $first->json('meta.feed.next_cursor');
        $this->assertNotEmpty($cursor);

        $hydratedIds = [];
        $second = $this->getJson('/api/timeline/feed?'.http_build_query([
            'type' => 'for_you',
            'session_id' => 'fast-page',
            'cursor' => $cursor,
            'refresh_reason' => 'warm',
        ]))->assertOk();
        $secondIds = array_column($second->json('data'), 'id');
        $this->assertCount(2, $secondIds);
        $this->assertEmpty(array_diff($secondIds, $ids));
        $this->assertEmpty(array_intersect($firstIds, $secondIds));
        $this->assertEmpty(array_diff($hydratedIds, $secondIds));
        $this->assertSame($first->json('meta.feed.snapshot_id'), $second->json('meta.feed.snapshot_id'));
    }

    public function test_new_user_initial_for_you_feed_returns_latest_posts_without_waiting_for_personalization(): void
    {
        $viewer = $this->createUser('cold-start-viewer');
        $author = $this->createUser('cold-start-author');

        $olderPost = $this->createPost($author, 'Older cold start post', now()->subMinutes(5));
        $newerPost = $this->createPost($author, 'Newer cold start post', now());

        $response = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/timeline/feed?type=for_you&refresh_reason=initial')
            ->assertOk()
            ->assertJsonPath('meta.feed.type', 'for_you')
            ->assertJsonPath('meta.feed.strategy', 'home_recency_bands_v1')
            ->assertJsonPath('meta.feed.scored', true);

        $postIds = array_column($response->json('data'), 'id');

        $this->assertSame($newerPost->id, $postIds[0]);
        $this->assertContains($olderPost->id, $postIds);
    }

    public function test_new_user_initial_feed_includes_active_reader_posts(): void
    {
        $viewer = $this->createUser('reader-cold-start-viewer', UserType::READER);
        $creator = $this->createUser('reader-cold-start-creator', UserType::READER);
        $readerPost = $this->createPost($creator, 'Reader account post should be visible', now());

        $response = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/timeline/feed?type=for_you&refresh_reason=initial')
            ->assertOk()
            ->assertJsonPath('meta.feed.strategy', 'home_recency_bands_v1');

        $postIds = array_column($response->json('data'), 'id');

        $this->assertContains($readerPost->id, $postIds);
    }

    public function test_empty_ranked_for_you_feed_falls_back_to_latest_public_posts(): void
    {
        Cache::flush();

        $viewer = $this->createUser('empty-ranked-feed-viewer');
        $author = $this->createUser('empty-ranked-feed-author');
        $latestPost = $this->createPost($author, 'Latest fallback post', now());

        $candidateGeneration = Mockery::mock(CandidateGenerationService::class, [app(UserInterestService::class)])
            ->makePartial();
        $candidateGeneration->shouldReceive('getCandidates')
            ->once()
            ->andReturn(collect());
        $this->app->instance(CandidateGenerationService::class, $candidateGeneration);

        $response = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/timeline/feed?type=for_you&refresh_reason=manual')
            ->assertOk()
            ->assertJsonPath('meta.feed.strategy', 'empty_ranked_feed_latest_fallback')
            ->assertJsonPath('meta.feed.candidate_sources.0', 'latest');

        $this->assertContains($latestPost->id, array_column($response->json('data'), 'id'));
    }

    public function test_fast_start_initial_feed_prioritizes_following_inside_the_same_recency_band(): void
    {
        $viewer = $this->createUser('fast-start-viewer');
        $followedAuthor = $this->createUser('fast-start-followed-author');
        $latestAuthor = $this->createUser('fast-start-latest-author');

        DB::table(Table::FOLLOWS)->insert([
            'follower_id' => $viewer->id,
            'following_id' => $followedAuthor->id,
            'status' => FollowStatus::FOLLOWING->value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $olderPost = $this->createPost($followedAuthor, 'Older followed post', now()->subMinutes(10));
        $newerPost = $this->createPost($latestAuthor, 'Latest fast start post', now());

        $response = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/timeline/feed?type=for_you&refresh_reason=initial&fast_start=1')
            ->assertOk()
            ->assertJsonPath('meta.feed.strategy', 'home_recency_bands_v1')
            ->assertJsonPath('meta.feed.scored', true);

        $postIds = array_column($response->json('data'), 'id');

        $this->assertSame($olderPost->id, $postIds[0]);
        $this->assertContains($olderPost->id, $postIds);
    }

    public function test_new_user_home_tap_uses_the_fast_chronological_feed(): void
    {
        $viewer = $this->createUser('home-tap-cold-start-viewer');
        $author = $this->createUser('home-tap-cold-start-author');
        $latestPost = $this->createPost($author, 'Home tap cold-start post', now());

        $response = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/timeline/feed?type=for_you&refresh_reason=home_tap')
            ->assertOk()
            ->assertJsonPath('meta.feed.strategy', 'home_recency_bands_v1')
            ->assertJsonPath('meta.feed.candidate_sources.0', 'latest');

        $this->assertContains($latestPost->id, array_column($response->json('data'), 'id'));
    }

    public function test_home_tap_fast_start_keeps_the_latest_recency_band_and_personalizes_within_it(): void
    {
        $viewer = $this->createUser('home-tap-fast-start-viewer');
        $followedAuthor = $this->createUser('home-tap-fast-start-followed-author');
        $latestAuthor = $this->createUser('home-tap-fast-start-latest-author');

        DB::table(Table::FOLLOWS)->insert([
            'follower_id' => $viewer->id,
            'following_id' => $followedAuthor->id,
            'status' => FollowStatus::FOLLOWING->value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->createPost($followedAuthor, 'Followed home-tap post', now()->subMinute());
        $latestPost = $this->createPost($latestAuthor, 'Latest home-tap post', now());

        $response = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/timeline/feed?type=for_you&refresh_reason=home_tap&fast_start=1')
            ->assertOk()
            ->assertJsonPath('meta.feed.strategy', 'home_recency_bands_v1')
            ->assertJsonPath('meta.feed.candidate_sources.0', 'latest');

        $this->assertContains($latestPost->id, array_column($response->json('data'), 'id'));
    }

    public function test_home_feed_response_includes_private_swr_headers_and_etag(): void
    {
        Cache::flush();

        $viewer = $this->createUser('home-swr-viewer');
        $author = $this->createUser('home-swr-author');

        $this->createPost($author, 'Home SWR post', now());

        $response = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/timeline/feed?type=for_you&refresh_reason=initial&fast_start=1')
            ->assertOk()
            ->assertJsonPath('meta.feed.type', 'for_you');

        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('stale-while-revalidate=60', (string) $response->headers->get('Cache-Control'));
        $this->assertNotEmpty($response->headers->get('ETag'));
        $this->assertNotEmpty($response->headers->get('X-Zulors-Feed-Snapshot'));
        $this->assertSame('miss', $response->headers->get('X-Zulors-Feed-Cache'));
    }

    public function test_home_feed_matching_etag_returns_not_modified(): void
    {
        Cache::flush();

        $viewer = $this->createUser('home-304-viewer');
        $author = $this->createUser('home-304-author');

        $this->createPost($author, 'Home ETag post', now());

        $firstResponse = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/timeline/feed?type=for_you&refresh_reason=initial&fast_start=1')
            ->assertOk();

        $etag = $firstResponse->headers->get('ETag');

        $this->actingAs($viewer)
            ->withoutMiddleware()
            ->withHeaders([
                'If-None-Match' => $etag,
            ])
            ->getJson('/api/timeline/feed?type=for_you&refresh_reason=initial&fast_start=1')
            ->assertStatus(304)
            ->assertHeader('ETag', $etag)
            ->assertHeader('X-Zulors-Feed-Cache', 'hit');
    }

    public function test_home_feed_response_cache_keeps_sessions_separate(): void
    {
        Cache::flush();

        $viewer = $this->createUser('home-session-cache-viewer');
        $author = $this->createUser('home-session-cache-author');

        DB::table(Table::FOLLOWS)->insert([
            'follower_id' => $viewer->id,
            'following_id' => $author->id,
            'status' => FollowStatus::FOLLOWING->value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->createPost($author, 'Home session cache post', now());

        $firstResponse = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/timeline/feed?type=for_you&page=1&session_id=session-one')
            ->assertOk()
            ->assertJsonPath('meta.feed.session_id', 'session-one')
            ->assertHeader('X-Zulors-Feed-Cache', 'miss');

        $etag = $firstResponse->headers->get('ETag');

        $secondResponse = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->withHeaders([
                'If-None-Match' => $etag,
            ])
            ->getJson('/api/timeline/feed?type=for_you&page=1&session_id=session-two')
            ->assertOk()
            ->assertJsonPath('meta.feed.session_id', 'session-two')
            ->assertHeader('X-Zulors-Feed-Cache', 'miss');

        $this->assertNotSame($etag, $secondResponse->headers->get('ETag'));

        $this->actingAs($viewer)
            ->withoutMiddleware()
            ->withHeaders([
                'If-None-Match' => $secondResponse->headers->get('ETag'),
            ])
            ->getJson('/api/timeline/feed?type=for_you&page=1&session_id=session-two')
            ->assertStatus(304)
            ->assertHeader('ETag', $secondResponse->headers->get('ETag'))
            ->assertHeader('X-Zulors-Feed-Cache', 'hit')
            ;
    }

    public function test_home_feed_cached_response_refreshes_when_follow_status_changes(): void
    {
        Cache::flush();

        $viewer = $this->createUser('home-follow-viewer');
        $author = $this->createUser('home-follow-author');
        $this->createPost($author, 'Home follow state post', now());

        $url = '/api/timeline/feed?type=for_you&refresh_reason=initial&fast_start=1';
        $firstResponse = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson($url)
            ->assertOk()
            ->assertJsonPath('data.0.relations.user.meta.relationship.follow.can_follow', true)
            ->assertJsonPath('data.0.relations.user.meta.relationship.follow.following', false);

        DB::table(Table::FOLLOWS)->insert([
            'follower_id' => $viewer->id,
            'following_id' => $author->id,
            'status' => FollowStatus::FOLLOWING->value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $oldEtag = $firstResponse->headers->get('ETag');
        $response = $this->withHeaders(['If-None-Match' => $oldEtag])
            ->getJson($url)
            ->assertOk()
            ->assertHeader('X-Zulors-Feed-Cache', 'hit')
            ->assertJsonPath('data.0.relations.user.meta.relationship.follow.following', true);

        $this->assertNotSame($oldEtag, $response->headers->get('ETag'));
    }

    public function test_home_feed_non_matching_etag_returns_fresh_payload(): void
    {
        Cache::flush();

        $viewer = $this->createUser('home-etag-miss-viewer');
        $author = $this->createUser('home-etag-miss-author');

        $latestPost = $this->createPost($author, 'Home non-matching ETag post', now());

        $response = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->withHeaders([
                'If-None-Match' => '"zulors-home-feed-stale"',
            ])
            ->getJson('/api/timeline/feed?type=for_you&refresh_reason=initial&fast_start=1')
            ->assertOk()
            ->assertJsonPath('meta.feed.type', 'for_you');

        $postIds = array_column($response->json('data'), 'id');

        $this->assertContains($latestPost->id, $postIds);
        $this->assertNotSame('"zulors-home-feed-stale"', $response->headers->get('ETag'));
    }

    public function test_bootstrap_payload_contains_initial_home_feed_for_authenticated_users(): void
    {
        $viewer = $this->createUser('bootstrap-feed-viewer');
        $preferredAuthor = $this->createUser('bootstrap-feed-preferred-author');
        $latestAuthor = $this->createUser('bootstrap-feed-latest-author');

        DB::table(Table::FOLLOWS)->insert([
            'follower_id' => $viewer->id,
            'following_id' => $preferredAuthor->id,
            'status' => FollowStatus::FOLLOWING->value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $preferredPost = $this->createPost($preferredAuthor, 'Preferred bootstrap post #sports', now()->subMinutes(5));
        $latestPost = $this->createPost($latestAuthor, 'Latest bootstrap post #random', now());

        Comment::query()->create([
            'post_id' => $preferredPost->id,
            'user_id' => $viewer->id,
            'parent_id' => null,
            'content' => 'This is the best one',
            'text_language' => 'en',
        ]);

        Bookmark::query()->create([
            'user_id' => $viewer->id,
            'bookmarkable_id' => $preferredPost->id,
            'bookmarkable_type' => Post::class,
        ]);

        app(UserInterestService::class)->recordPostInteraction($viewer, $preferredPost, UserInterestService::EVENT_COMMENT);

        $response = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/bootstrap/bootstrap')
            ->assertOk()
            ->assertJsonPath('data.auth.status', true)
            ->assertJsonPath('data.home_feed.type', 'for_you')
            ->assertJsonPath('data.home_feed.refresh_reason', 'initial')
            ->assertJsonPath('data.home_feed.meta.feed.strategy', 'home_recency_bands_v1')
            ->assertJsonPath('data.home_feed.meta.feed.rank_version', 'home_recency_bands_v1')
            ->assertJsonPath('data.home_feed.meta.feed.feed_family', 'home')
            ->assertJsonPath('data.home_feed.meta.feed.re_rank_allowed', true)
            ->assertJsonPath('data.home_feed.meta.feed.session_window_size', 50)
            ->assertJsonPath('data.home_feed.meta.feed.scored', true);

        $bootFeedPostIds = array_column($response->json('data.home_feed.posts'), 'id');

        $this->assertSame($preferredPost->id, $bootFeedPostIds[0]);
        $this->assertContains($latestPost->id, $bootFeedPostIds);
    }

    public function test_bootstrap_home_feed_uses_personalized_order_instead_of_public_seed_order(): void
    {
        $viewer = $this->createUser('bootstrap-order-viewer');
        $preferredAuthor = $this->createUser('bootstrap-order-preferred-author');
        $latestAuthor = $this->createUser('bootstrap-order-latest-author');

        $preferredPost = $this->createPost($preferredAuthor, 'Older preferred post #travel', now()->subMinutes(8));
        $latestPost = $this->createPost($latestAuthor, 'Newest public seed post #random', now());

        Comment::query()->create([
            'post_id' => $preferredPost->id,
            'user_id' => $viewer->id,
            'parent_id' => null,
            'content' => 'Show me more like this',
            'text_language' => 'en',
        ]);

        Bookmark::query()->create([
            'user_id' => $viewer->id,
            'bookmarkable_id' => $preferredPost->id,
            'bookmarkable_type' => Post::class,
        ]);

        app(UserInterestService::class)->recordPostInteraction($viewer, $preferredPost, UserInterestService::EVENT_COMMENT);

        $bootstrapResponse = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/bootstrap/bootstrap')
            ->assertOk();

        $publicSeedResponse = $this->withoutMiddleware()
            ->getJson('/api/bootstrap/home-feed-seed')
            ->assertOk();

        $bootstrapPostIds = array_column($bootstrapResponse->json('data.home_feed.posts'), 'id');
        $publicSeedPostIds = array_column($publicSeedResponse->json('data.posts'), 'id');

        $this->assertSame($preferredPost->id, $bootstrapPostIds[0]);
        $this->assertSame($latestPost->id, $publicSeedPostIds[0]);
        $this->assertNotSame($bootstrapPostIds[0], $publicSeedPostIds[0]);
    }

    public function test_public_home_feed_seed_is_available_without_authentication(): void
    {
        $author = $this->createUser('public-seed-author');

        $latestPost = $this->createPost($author, 'Latest public seed post', now());
        $olderPost = $this->createPost($author, 'Older public seed post', now()->subMinutes(4));

        $response = $this->withoutMiddleware()
            ->getJson('/api/bootstrap/home-feed-seed')
            ->assertOk()
            ->assertJsonPath('data.type', 'for_you')
            ->assertJsonPath('data.refresh_reason', 'seed')
            ->assertJsonPath('data.meta.feed.strategy', 'public_seed_cache')
            ->assertJsonPath('data.meta.feed.rank_version', 'chronological_v1')
            ->assertJsonPath('data.meta.feed.scored', false);

        $postIds = array_column($response->json('data.posts'), 'id');

        $this->assertSame($latestPost->id, $postIds[0]);
        $this->assertContains($olderPost->id, $postIds);
    }

    public function test_public_home_feed_seed_route_is_public_with_middleware_enabled(): void
    {
        $author = $this->createUser('public-seed-live-author');

        $this->createPost($author, 'Public middleware seed post', now());

        $this->getJson('/api/bootstrap/home-feed-seed')
            ->assertOk()
            ->assertJsonPath('data.type', 'for_you')
            ->assertJsonPath('data.meta.feed.strategy', 'public_seed_cache');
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

    private function createPost(User $author, string $content, $createdAt): Post
    {
        return Post::query()->create([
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
        ]);
    }
}
