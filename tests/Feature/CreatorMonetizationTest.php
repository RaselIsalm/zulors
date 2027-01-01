<?php

namespace Tests\Feature;

use App\Enums\Post\PostStatus;
use App\Enums\Post\PostType;
use App\Enums\Story\StoryPrivacy;
use App\Enums\Story\StoryStatus;
use App\Enums\Story\StoryType;
use App\Enums\User\UserRole;
use App\Enums\User\UserStatus;
use App\Enums\User\UserType;
use App\Models\CreatorMonetizationApplication;
use App\Models\CreatorPayoutAccount;
use App\Models\CreatorQualifiedView;
use App\Models\FeedEvent;
use App\Models\Follow;
use App\Models\Post;
use App\Models\Story;
use App\Models\StoryFrame;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Creator\CreatorMonetizationService;
use App\Services\Wallet\CashoutService;
use App\Settings\CreatorMonetizationSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CreatorMonetizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_followers_threshold_controls_application_and_admin_approval_unlocks_dashboard(): void
    {
        $user = $this->createUser('creator-threshold');
        $settings = app(CreatorMonetizationSettings::class);
        $settings->enabled = true;
        $settings->minimum_followers = 500;
        $settings->save();

        $this->actingAs($user)->getJson('/api/creator/status')->assertOk()
            ->assertJsonPath('data.followers', 0)
            ->assertJsonPath('data.minimum_followers', 500)
            ->assertJsonPath('data.can_apply', false)
            ->assertJsonPath('data.earning_eligible', false)
            ->assertJsonPath('data.payout_account', null);
        $user->update(['followers_count' => 499]);
        $this->actingAs($user)->getJson('/api/creator/status')->assertOk()
            ->assertJsonPath('data.followers', 499)
            ->assertJsonPath('data.can_apply', false);
        $user->update(['followers_count' => 500]);
        $this->actingAs($user)->getJson('/api/creator/status')->assertOk()
            ->assertJsonPath('data.followers', 500)
            ->assertJsonPath('data.can_apply', true);
        $this->actingAs($user)->postJson('/api/creator/apply')->assertOk()->assertJsonPath('data.status', 'pending');

        CreatorMonetizationApplication::query()->where('user_id', $user->id)->update([
            'status' => 'approved', 'approved_at' => now(),
        ]);
        $this->actingAs($user)->getJson('/api/creator/dashboard?days=30')->assertOk()
            ->assertJsonPath('data.days', 30)->assertJsonStructure(['data' => ['summary', 'content', 'chart', 'community']]);
    }

    public function test_creator_status_and_analytics_are_private_to_each_authenticated_user(): void
    {
        $settings = app(CreatorMonetizationSettings::class);
        $settings->enabled = true;
        $settings->minimum_followers = 500;
        $settings->save();

        $firstCreator = $this->createUser('creator-private-first');
        $firstCreator->update(['followers_count' => 42]);
        $secondCreator = $this->createUser('creator-private-second');
        $secondCreator->update(['followers_count' => 301]);

        $this->getJson('/api/creator/status')->assertUnauthorized();
        $this->actingAs($firstCreator)->getJson('/api/creator/status')->assertOk()
            ->assertJsonPath('data.followers', 42)
            ->assertJsonPath('data.can_apply', false);
        $this->actingAs($firstCreator)->getJson('/api/creator/dashboard')->assertForbidden();
        $this->actingAs($secondCreator)->getJson('/api/creator/status')->assertOk()
            ->assertJsonPath('data.followers', 301)
            ->assertJsonPath('data.can_apply', false);
    }

    public function test_qualified_post_view_requires_time_and_obeys_the_rolling_24_hour_limit(): void
    {
        $creator = $this->createUser('qualified-creator');
        $viewer = $this->createUser('qualified-viewer');
        Wallet::query()->create(['user_id' => $creator->id, 'balance' => 0, 'currency' => 'USD', 'wallet_number' => 'ZLR-QUALIFIED']);
        $settings = app(CreatorMonetizationSettings::class);
        $settings->enabled = true;
        $settings->minimum_followers = 1;
        $settings->monthly_budget_cents = 1000000;
        $settings->currency = 'USD';
        $settings->save();
        $now = Carbon::parse('2026-12-20 10:00:00');
        CreatorMonetizationApplication::query()->create([
            'user_id' => $creator->id,
            'status' => 'approved',
            'followers_at_application' => 500,
            'applied_at' => $now->copy()->subDay(),
            'approved_at' => $now->copy()->subDay(),
        ]);
        CreatorPayoutAccount::query()->create([
            'creator_id' => $creator->id, 'payment_method' => 'bKash', 'details' => '01700000000',
            'status' => 'verified', 'submitted_at' => $now->copy()->subDay(), 'verified_at' => $now->copy()->subDay(),
        ]);
        $post = Post::query()->create([
            'user_id' => $creator->id,
            'title' => '',
            'content' => 'Creator post',
            'status' => PostStatus::ACTIVE,
            'type' => PostType::IMAGE,
        ]);
        $service = app(CreatorMonetizationService::class);
        $this->travelTo($now);

        $this->assertFalse($service->recordQualifiedPostView($viewer, $post, ['visible_ms' => 2999], 'post_dwell', $now));
        $this->assertTrue($service->recordQualifiedPostView($viewer, $post, ['visible_ms' => 3000], 'post_dwell', $now));
        $this->assertSame(1000000, (int) DB::table('creator_monetization_periods')->where('period_start', now()->startOfMonth()->toDateString())->value('budget_cents'));
        $settings->monthly_budget_cents = 2500000;
        $settings->save();
        $budgetPeriod = $service->budgetPeriod();
        $this->assertTrue($budgetPeriod['locked']);
        $this->assertSame(1000000, $budgetPeriod['budget_cents']);
        $this->assertSame(2500000, $budgetPeriod['next_month_budget_cents']);
        $this->assertSame(1000000.0, $service->estimatedRateCents($creator));
        $this->assertFalse($service->recordQualifiedPostView($viewer, $post, ['visible_ms' => 7000], 'post_dwell', $now->copy()->addHours(23)));
        $this->assertTrue($service->recordQualifiedPostView($viewer, $post, ['visible_ms' => 3000], 'post_dwell', $now->copy()->addDay()));
        $this->assertSame(2, CreatorQualifiedView::query()->where('content_id', $post->id)->count());
    }

    public function test_monthly_earnings_are_split_by_qualified_views_and_credited_once(): void
    {
        $firstCreator = $this->createUser('settlement-creator-one');
        $secondCreator = $this->createUser('settlement-creator-two');
        Wallet::query()->create(['user_id' => $firstCreator->id, 'balance' => 0, 'currency' => 'USD', 'wallet_number' => 'ZLR-SETTLE-1']);
        Wallet::query()->create(['user_id' => $secondCreator->id, 'balance' => 0, 'currency' => 'USD', 'wallet_number' => 'ZLR-SETTLE-2']);

        $settings = app(CreatorMonetizationSettings::class);
        $settings->enabled = true;
        $settings->minimum_followers = 1;
        $settings->monthly_budget_cents = 1000;
        $settings->currency = 'USD';
        $settings->save();

        $monthStart = now()->startOfMonth()->subMonth();
        DB::table('creator_monetization_periods')->insert([
            'period_start' => $monthStart->toDateString(),
            'currency' => 'USD',
            'budget_cents' => 1000,
            'qualified_views' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        for ($index = 0; $index < 3; $index++) {
            CreatorQualifiedView::query()->create([
                'creator_id' => $index < 2 ? $firstCreator->id : $secondCreator->id,
                'viewer_id' => $this->createUser('settlement-viewer-'.$index)->id,
                'content_type' => 'post',
                'content_id' => 100 + $index,
                'currency' => 'USD',
                'view_date' => $monthStart->toDateString(),
                'source' => 'feed',
                'earning_eligible' => true,
                'qualified_at' => $monthStart->copy()->addDays(4),
            ]);
        }
        CreatorQualifiedView::query()->create([
            'creator_id' => $firstCreator->id, 'viewer_id' => $this->createUser('settlement-unverified-viewer')->id,
            'content_type' => 'post', 'content_id' => 200, 'currency' => 'USD',
            'view_date' => $monthStart->toDateString(), 'source' => 'feed',
            'earning_eligible' => false, 'qualified_at' => $monthStart->copy()->addDays(5),
        ]);

        $service = app(CreatorMonetizationService::class);
        $this->assertDatabaseHas('creator_monetization_periods', ['period_start' => $monthStart->toDateString(), 'currency' => 'USD']);
        $this->assertSame(3, $service->monetizableViewsQuery()->where('currency', 'USD')
            ->where('qualified_at', '>=', $monthStart)->where('qualified_at', '<', $monthStart->copy()->addMonth())->count());
        $this->assertSame(2, $service->settlePreviousMonth());
        $this->assertSame(6.67, (float) $firstCreator->wallet->fresh()->balance->getAmount());
        $this->assertSame(3.33, (float) $secondCreator->wallet->fresh()->balance->getAmount());
        $this->assertSame(0, $service->settlePreviousMonth());
        $this->assertDatabaseCount('creator_monetization_earnings', 2);
    }

    public function test_story_view_thresholds_and_rolling_duplicate_window_are_enforced(): void
    {
        $creator = $this->createUser('story-threshold-creator');
        $viewer = $this->createUser('story-threshold-viewer');
        $shortVideoViewer = $this->createUser('story-short-video-viewer');
        Wallet::query()->create(['user_id' => $creator->id, 'balance' => 0, 'currency' => 'USD', 'wallet_number' => 'ZLR-STORY-THRESHOLD']);
        $settings = app(CreatorMonetizationSettings::class);
        $settings->enabled = true;
        $settings->monthly_budget_cents = 100000;
        $settings->currency = 'USD';
        $settings->save();
        $at = now();
        CreatorMonetizationApplication::query()->create([
            'user_id' => $creator->id, 'status' => 'approved', 'followers_at_application' => 500,
            'applied_at' => $at->copy()->subDay(), 'approved_at' => $at->copy()->subDay(),
        ]);
        CreatorPayoutAccount::query()->create([
            'creator_id' => $creator->id, 'payment_method' => 'bKash', 'details' => '01700000000',
            'status' => 'verified', 'submitted_at' => $at->copy()->subDay(), 'verified_at' => $at->copy()->subDay(),
        ]);
        $story = Story::query()->create(['story_uuid' => (string) Str::uuid(), 'user_id' => $creator->id, 'updated_at' => $at]);
        $image = StoryFrame::query()->create([
            'story_id' => $story->id, 'content' => 'Story image', 'status' => StoryStatus::ACTIVE,
            'type' => StoryType::IMAGE, 'privacy' => StoryPrivacy::ALL, 'views_count' => 0,
            'is_highlight' => false, 'duration_seconds' => 10, 'meta' => [], 'created_at' => $at,
            'expires_at' => $at->copy()->addDays(2),
        ]);
        $video = StoryFrame::query()->create([
            'story_id' => $story->id, 'content' => 'Short story video', 'status' => StoryStatus::ACTIVE,
            'type' => StoryType::VIDEO, 'privacy' => StoryPrivacy::ALL, 'views_count' => 0,
            'is_highlight' => false, 'duration_seconds' => 4, 'meta' => [], 'created_at' => $at,
            'expires_at' => $at->copy()->addDays(2),
        ]);
        $service = app(CreatorMonetizationService::class);

        $this->assertFalse($service->recordQualifiedStoryView($viewer, $image, 2999, $at));
        $this->assertTrue($service->recordQualifiedStoryView($viewer, $image, 3000, $at));
        $this->assertFalse($service->recordQualifiedStoryView($viewer, $image, 5000, $at->copy()->addHours(23)));
        $this->assertTrue($service->recordQualifiedStoryView($viewer, $image, 3000, $at->copy()->addDay()));
        $this->assertFalse($service->recordQualifiedStoryView($shortVideoViewer, $video, 3999, $at));
        $this->assertTrue($service->recordQualifiedStoryView($shortVideoViewer, $video, 4000, $at));
        $this->assertSame(3, CreatorQualifiedView::query()->where('content_type', 'story')->count());

        $sessionViewer = $this->createUser('story-session-viewer');
        $token = $service->startStoryViewSession($sessionViewer, $image);
        $this->assertNotNull($token);
        DB::table('creator_story_view_sessions')->where('id', $token)->update(['started_at' => now()->subMinutes(31)]);
        $this->assertFalse($service->completeStoryViewSession($sessionViewer, $image, $token));
        $this->assertNotNull(DB::table('creator_story_view_sessions')->where('id', $token)->value('completed_at'));
        $this->assertFalse($service->completeStoryViewSession($sessionViewer, $image, $token));

        $expiredFrame = StoryFrame::query()->create([
            'story_id' => $story->id, 'content' => 'Expired story', 'status' => StoryStatus::ACTIVE,
            'type' => StoryType::IMAGE, 'privacy' => StoryPrivacy::ALL, 'views_count' => 0,
            'is_highlight' => false, 'duration_seconds' => 10, 'meta' => [],
            'created_at' => $at->copy()->subHours(2), 'expires_at' => $at->copy()->subMinute(),
        ]);
        $this->assertNull($service->startStoryViewSession($sessionViewer, $expiredFrame));
        $this->assertFalse($service->recordQualifiedStoryView($sessionViewer, $expiredFrame, 5000, $at));
    }

    public function test_dashboard_counts_a_video_playback_session_once_and_shows_post_insights(): void
    {
        $creator = $this->createUser('analytics-creator');
        $viewer = $this->createUser('analytics-viewer');
        CreatorMonetizationApplication::query()->create([
            'user_id' => $creator->id,
            'status' => 'approved',
            'followers_at_application' => 500,
            'applied_at' => now()->subDay(),
            'approved_at' => now()->subDay(),
        ]);
        $image = Post::query()->create([
            'user_id' => $creator->id, 'title' => '', 'content' => 'Image',
            'status' => PostStatus::ACTIVE, 'type' => PostType::IMAGE,
        ]);
        $video = Post::query()->create([
            'user_id' => $creator->id, 'title' => '', 'content' => 'Video',
            'status' => PostStatus::ACTIVE, 'type' => PostType::VIDEO,
        ]);
        $story = Story::query()->create([
            'story_uuid' => (string) Str::uuid(), 'user_id' => $creator->id, 'updated_at' => now(),
        ]);
        StoryFrame::query()->create([
            'story_id' => $story->id, 'content' => 'Active story', 'status' => StoryStatus::ACTIVE,
            'type' => StoryType::IMAGE, 'privacy' => StoryPrivacy::ALL, 'views_count' => 0,
            'is_highlight' => false, 'duration_seconds' => 10, 'meta' => [],
            'created_at' => now(), 'expires_at' => now()->addHours(24),
        ]);

        foreach ([
            [$image->id, 'post_impression', 0, 'feed-1'],
            [$image->id, 'post_dwell', 3.5, 'feed-1'],
            [$video->id, 'video_play', 1.5, 'play-1'],
            [$video->id, 'video_watch', 2.0, 'play-1'],
            [$video->id, 'video_watch', 1.0, 'play-2'],
        ] as [$postId, $type, $seconds, $session]) {
            FeedEvent::query()->create([
                'user_id' => $viewer->id, 'post_id' => $postId,
                'event_type' => $type, 'watch_time_seconds' => $seconds,
                'session_id' => $session, 'metadata' => ['source' => 'feed'],
            ]);
        }
        Follow::query()->create(['follower_id' => $viewer->id, 'following_id' => $creator->id, 'status' => 'following']);
        DB::table('creator_story_views')->insert([
            'creator_id' => $creator->id, 'viewer_id' => $viewer->id,
            'frame_id' => 91, 'viewed_at' => now(),
        ]);

        $this->actingAs($creator)->getJson('/api/creator/dashboard?days=7')->assertOk()
            ->assertJsonPath('data.summary.views', 3)
            ->assertJsonPath('data.summary.viewers', 1)
            ->assertJsonFragment(['story_uuid' => $story->story_uuid]);
        $this->actingAs($creator)->getJson('/api/creator/posts/'.$video->id.'/insights?days=7')->assertOk()
            ->assertJsonPath('data.views', 1)
            ->assertJsonPath('data.viewers', 1);
        $this->actingAs($creator)->getJson('/api/creator/posts/'.$image->id.'/insights?days=7')->assertOk()
            ->assertJsonPath('data.reach', 1)
            ->assertJsonPath('data.views', 1)
            ->assertJsonPath('data.audience.followers', 1)
            ->assertJsonPath('data.audience.non_followers', 0);
        $this->actingAs($creator)->getJson('/api/creator/posts/'.$video->id.'/insights?days=7')->assertOk()
            ->assertJsonPath('data.video_metrics.three_second_views', 1)
            ->assertJsonPath('data.video_metrics.completions', 0);
        $this->actingAs($creator)->getJson('/api/creator/content?days=7&type=video&sort=views')->assertOk()
            ->assertJsonPath('data.items.0.id', $video->id)
            ->assertJsonPath('data.items.0.views', 1)
            ->assertJsonPath('data.has_more', false);
        $this->actingAs($creator)->getJson('/api/creator/content?days=7&type=all')->assertOk()
            ->assertJsonFragment(['story_uuid' => $story->story_uuid]);
    }

    public function test_video_earnings_require_server_observed_playback_time(): void
    {
        $creator = $this->createUser('video-creator');
        $viewer = $this->createUser('video-viewer');
        Wallet::query()->create(['user_id' => $creator->id, 'balance' => 0, 'currency' => 'USD', 'wallet_number' => 'ZLR-VIDEO']);
        $settings = app(CreatorMonetizationSettings::class);
        $settings->enabled = true;
        $settings->currency = 'USD';
        $settings->save();
        CreatorMonetizationApplication::query()->create([
            'user_id' => $creator->id, 'status' => 'approved', 'followers_at_application' => 500,
            'applied_at' => now()->subDay(), 'approved_at' => now()->subDay(),
        ]);
        CreatorPayoutAccount::query()->create([
            'creator_id' => $creator->id, 'payment_method' => 'Bank Transfer', 'details' => 'Test bank account 12345678',
            'status' => 'verified', 'submitted_at' => now()->subDay(), 'verified_at' => now()->subDay(),
        ]);
        $post = Post::query()->create([
            'user_id' => $creator->id, 'title' => '', 'content' => 'Video',
            'status' => PostStatus::ACTIVE, 'type' => PostType::VIDEO,
        ]);
        $service = app(CreatorMonetizationService::class);
        $at = now();

        $this->assertFalse($service->recordQualifiedPostView($viewer, $post, ['watch_time_seconds' => 5], 'video_watch', $at));
        $this->assertFalse($service->recordQualifiedPostView($viewer, $post, [
            'watch_time_seconds' => 5, 'server_playback_started_at' => $at->copy()->subSeconds(4)->toIso8601String(),
        ], 'video_watch', $at));
        $this->assertTrue($service->recordQualifiedPostView($viewer, $post, [
            'watch_time_seconds' => 5, 'server_playback_started_at' => $at->copy()->subSeconds(6)->toIso8601String(),
        ], 'video_watch', $at));
        $this->assertDatabaseCount('creator_qualified_views', 1);
    }

    public function test_rejections_appeals_and_share_attribution_are_audited(): void
    {
        $creator = $this->createUser('audit-creator');
        $viewer = $this->createUser('audit-viewer');
        Wallet::query()->create(['user_id' => $creator->id, 'balance' => 0, 'currency' => 'USD', 'wallet_number' => 'ZLR-AUDIT']);
        $settings = app(CreatorMonetizationSettings::class);
        $settings->enabled = true; $settings->currency = 'USD'; $settings->save();
        CreatorMonetizationApplication::query()->create([
            'user_id' => $creator->id, 'status' => 'approved', 'followers_at_application' => 500,
            'applied_at' => now()->subDay(), 'approved_at' => now()->subDay(),
        ]);
        CreatorPayoutAccount::query()->create([
            'creator_id' => $creator->id, 'payment_method' => 'bKash', 'details' => '01700000000',
            'status' => 'verified', 'submitted_at' => now()->subDay(), 'verified_at' => now()->subDay(),
        ]);
        $post = Post::query()->create(['user_id' => $creator->id, 'title' => '', 'content' => 'Audit', 'status' => PostStatus::ACTIVE, 'type' => PostType::IMAGE]);
        $service = app(CreatorMonetizationService::class);
        $this->assertFalse($service->recordQualifiedPostView($viewer, $post, ['visible_ms' => 1000], 'post_dwell', now()));
        $this->assertDatabaseHas('creator_view_rejections', ['creator_id' => $creator->id, 'reason_code' => 'below_image_threshold']);

        $this->actingAs($creator)->postJson('/api/creator/appeals', ['reason' => 'The qualified view was incorrectly excluded from my earnings.'])
            ->assertOk()->assertJsonPath('data.status', 'pending');
        $this->assertDatabaseHas('creator_earning_appeals', ['creator_id' => $creator->id, 'status' => 'pending']);

        $this->actingAs($viewer)->withoutMiddleware()->postJson('/api/timeline/post/share/add', ['id' => $post->id, 'source' => 'profile', 'session_id' => 'audit-session'])
            ->assertOk();
        $this->assertDatabaseHas('creator_post_interactions', ['post_id' => $post->id, 'interaction_type' => 'share', 'source' => 'profile']);
    }

    public function test_payout_account_must_be_verified_before_qualified_views_can_earn(): void
    {
        config(['wallet.cashout.methods' => ['bKash', 'Nagad', 'Bank Transfer']]);
        $creator = $this->createUser('payout-gate-creator');
        $viewer = $this->createUser('payout-gate-viewer');
        Wallet::query()->create(['user_id' => $creator->id, 'balance' => 0, 'currency' => 'USD', 'wallet_number' => 'ZLR-PAYOUT-GATE']);
        $settings = app(CreatorMonetizationSettings::class);
        $settings->enabled = true; $settings->currency = 'USD'; $settings->save();
        CreatorMonetizationApplication::query()->create([
            'user_id' => $creator->id, 'status' => 'approved', 'followers_at_application' => 500,
            'applied_at' => now()->subDay(), 'approved_at' => now()->subDay(),
        ]);
        $post = Post::query()->create([
            'user_id' => $creator->id, 'title' => '', 'content' => 'Payout gate',
            'status' => PostStatus::ACTIVE, 'type' => PostType::IMAGE,
        ]);
        $service = app(CreatorMonetizationService::class);

        $this->actingAs($creator)->getJson('/api/creator/status')->assertOk()
            ->assertJsonPath('data.earning_eligible', false)
            ->assertJsonPath('data.payout_methods.0', 'bKash');
        $beforeVerification = now();
        $this->assertFalse($service->recordQualifiedPostView($viewer, $post, ['visible_ms' => 3000], 'post_dwell', $beforeVerification));
        $this->assertDatabaseHas('creator_view_rejections', ['creator_id' => $creator->id, 'reason_code' => 'payout_account_not_verified']);

        $this->actingAs($creator)->postJson('/api/creator/payout-account', [
            'payment_method' => 'bKash', 'details' => '01700000000 personal payout',
        ])->assertOk()->assertJsonPath('data.status', 'pending')->assertJsonMissingPath('data.details');
        $account = CreatorPayoutAccount::query()->where('creator_id', $creator->id)->firstOrFail();
        $this->assertSame('01700000000 personal payout', $account->details);
        $this->assertNotSame('01700000000 personal payout', DB::table('creator_payout_accounts')->where('id', $account->id)->value('details'));

        $admin = $this->createUser('payout-gate-admin');
        $admin->update(['role' => UserRole::ADMIN]);
        $controller = app(\App\Http\Controllers\Admin\Creator\CreatorMonetizationController::class);
        $rejectRequest = \Illuminate\Http\Request::create('/payout-accounts/'.$account->id.'/review', 'POST', [
            'status' => 'rejected', 'review_reason' => 'The payout details do not identify an account owner.',
        ]);
        $rejectRequest->setUserResolver(fn () => $admin);
        $controller->reviewPayoutAccount($rejectRequest, $account);
        $this->actingAs($creator)->getJson('/api/creator/status')->assertOk()
            ->assertJsonPath('data.payout_account.status', 'rejected')
            ->assertJsonPath('data.payout_account.review_reason', 'The payout details do not identify an account owner.');

        $this->actingAs($creator)->postJson('/api/creator/payout-account', [
            'payment_method' => 'bKash', 'details' => '01700000000 verified personal payout',
        ])->assertOk()->assertJsonPath('data.status', 'pending');
        $account->refresh();
        $verifyRequest = \Illuminate\Http\Request::create('/payout-accounts/'.$account->id.'/review', 'POST', ['status' => 'verified']);
        $verifyRequest->setUserResolver(fn () => $admin);
        $controller->reviewPayoutAccount($verifyRequest, $account);
        $account->refresh();
        $this->assertSame('verified', $account->status);
        $this->actingAs($creator)->getJson('/api/creator/status')->assertOk()
            ->assertJsonPath('data.earning_eligible', true)
            ->assertJsonMissingPath('data.payout_account.details');

        $afterVerification = now()->addSecond();
        $this->assertTrue($service->recordQualifiedPostView($viewer, $post, ['visible_ms' => 3000], 'post_dwell', $afterVerification));
        $qualifiedView = CreatorQualifiedView::query()->where('content_id', $post->id)->firstOrFail();
        $this->assertTrue($qualifiedView->earning_eligible);

        $this->actingAs($creator)->postJson('/api/creator/payout-account', [
            'payment_method' => 'Nagad', 'details' => '01800000000 updated payout account',
        ])->assertOk()->assertJsonPath('data.status', 'pending');
        $this->assertSame('pending', $account->fresh()->status);
        $this->assertTrue($qualifiedView->fresh()->earning_eligible, 'A previously eligible view remains payable after account details change.');
    }

    public function test_admin_adjustment_and_audit_commit_once_and_conflicting_retries_fail(): void
    {
        $creator = $this->createUser('adjustment-creator');
        $admin = $this->createUser('adjustment-admin');
        $admin->update(['role' => UserRole::ADMIN]);
        Wallet::query()->create(['user_id' => $creator->id, 'balance' => 10, 'currency' => 'USD', 'wallet_number' => 'ZLR-ADJUSTMENT']);
        $controller = app(\App\Http\Controllers\Admin\Creator\CreatorMonetizationController::class);
        $data = ['creator_id' => $creator->id, 'amount' => '2.50', 'reason' => 'Correct a verified earnings amount', 'idempotency_key' => 'test-adjustment-one'];
        $request = \Illuminate\Http\Request::create('/adjustments', 'POST', $data);
        $request->setUserResolver(fn () => $admin);
        $controller->adjustEarnings($request);
        $controller->adjustEarnings($request);
        $this->assertSame(12.5, (float) $creator->wallet->fresh()->balance->getAmount());
        $this->assertDatabaseCount('creator_earning_adjustments', 1);
        $this->assertDatabaseCount('wallet_transactions', 1);

        $conflict = \Illuminate\Http\Request::create('/adjustments', 'POST', array_replace($data, ['amount' => '3.00']));
        $conflict->setUserResolver(fn () => $admin);
        try {
            $controller->adjustEarnings($conflict);
            $this->fail('Conflicting adjustments must be rejected.');
        } catch (ValidationException) {
            $this->assertSame(12.5, (float) $creator->wallet->fresh()->balance->getAmount());
            $this->assertDatabaseCount('creator_earning_adjustments', 1);
        }
        $overdraft = \Illuminate\Http\Request::create('/adjustments', 'POST', array_replace($data, ['amount' => '-20.00', 'idempotency_key' => 'overdraft']));
        $overdraft->setUserResolver(fn () => $admin);
        try {
            $controller->adjustEarnings($overdraft);
            $this->fail('An adjustment cannot overdraw a wallet.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('creator_earning_adjustments', 1);
            $this->assertSame(12.5, (float) $creator->wallet->fresh()->balance->getAmount());
        }
    }

    public function test_content_library_paginates_posts_active_stories_and_archived_stories_without_duplicates(): void
    {
        $creator = $this->createUser('creator-content-pages');
        CreatorMonetizationApplication::query()->create([
            'user_id' => $creator->id, 'status' => 'approved', 'followers_at_application' => 500,
            'applied_at' => now()->subDay(), 'approved_at' => now()->subDay(),
        ]);
        for ($index = 1; $index <= 26; $index++) {
            Post::query()->create([
                'user_id' => $creator->id, 'title' => '', 'content' => 'Post '.$index,
                'status' => PostStatus::ACTIVE, 'type' => PostType::IMAGE,
                'created_at' => now()->subMinutes($index), 'updated_at' => now()->subMinutes($index),
            ]);
        }
        $story = Story::query()->create([
            'story_uuid' => (string) Str::uuid(), 'user_id' => $creator->id, 'updated_at' => now(),
        ]);
        $frame = StoryFrame::query()->create([
            'story_id' => $story->id, 'content' => 'Active story', 'status' => StoryStatus::ACTIVE,
            'type' => StoryType::IMAGE, 'privacy' => StoryPrivacy::ALL, 'views_count' => 0,
            'is_highlight' => false, 'duration_seconds' => 10, 'meta' => [],
            'created_at' => now()->subSeconds(5), 'expires_at' => now()->addHours(24),
        ]);
        foreach ([900001, 900002] as $offset => $frameId) {
            DB::table('creator_story_contents')->insert([
                'creator_id' => $creator->id, 'frame_id' => $frameId, 'type' => 'image',
                'caption' => 'Archived story '.$frameId, 'published_at' => now()->subDays($offset + 1),
                'expires_at' => now()->subHours(1), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $first = $this->actingAs($creator)->getJson('/api/creator/content?type=all&days=30&page=1')->assertOk()
            ->assertJsonPath('data.page', 1)->assertJsonPath('data.has_more', true)->assertJsonPath('data.total', 29);
        $second = $this->actingAs($creator)->getJson('/api/creator/content?type=all&days=30&page=2')->assertOk()
            ->assertJsonPath('data.page', 2)->assertJsonPath('data.has_more', false)->assertJsonPath('data.total', 29);
        $items = array_merge($first->json('data.items'), $second->json('data.items'));
        $keys = array_map(fn (array $item): string => $item['content_type'].':'.$item['id'], $items);

        $this->assertCount(29, $items);
        $this->assertCount(29, array_unique($keys));
        $this->assertContains('story:'.$frame->id, $keys);
        $this->assertContains('story:900001', $keys);
        $this->assertContains('story:900002', $keys);
    }

    public function test_creator_can_read_only_own_appeals_and_adjustments(): void
    {
        $creator = $this->createUser('creator-history-owner');
        $otherCreator = $this->createUser('creator-history-other');
        CreatorMonetizationApplication::query()->create([
            'user_id' => $creator->id, 'status' => 'approved', 'followers_at_application' => 500,
            'applied_at' => now()->subDay(), 'approved_at' => now()->subDay(),
        ]);
        CreatorMonetizationApplication::query()->create([
            'user_id' => $otherCreator->id, 'status' => 'approved', 'followers_at_application' => 500,
            'applied_at' => now()->subDay(), 'approved_at' => now()->subDay(),
        ]);
        DB::table('creator_earning_appeals')->insert([
            ['creator_id' => $creator->id, 'reason' => 'Please review this eligible view.', 'status' => 'accepted', 'admin_note' => 'Reviewed and approved.', 'created_at' => now(), 'updated_at' => now()],
            ['creator_id' => $otherCreator->id, 'reason' => 'Private other creator appeal.', 'status' => 'pending', 'admin_note' => null, 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('creator_earning_adjustments')->insert([
            ['creator_id' => $creator->id, 'amount_cents' => 125, 'currency' => 'USD', 'reason' => 'Correction for reviewed creator earnings.', 'created_by' => $creator->id, 'idempotency_key' => 'history-adjustment-owner', 'created_at' => now(), 'updated_at' => now()],
            ['creator_id' => $otherCreator->id, 'amount_cents' => 999, 'currency' => 'USD', 'reason' => 'Other creator adjustment.', 'created_by' => $creator->id, 'idempotency_key' => 'history-adjustment-other', 'created_at' => now(), 'updated_at' => now()],
        ]);

        $this->actingAs($creator)->getJson('/api/creator/appeals')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.admin_note', 'Reviewed and approved.');
        $this->actingAs($creator)->getJson('/api/creator/adjustments')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.amount_cents', 125);
    }

    public function test_existing_cashout_enforces_minimum_and_repeated_request_is_idempotent(): void
    {
        $creator = $this->createUser('cashout-creator');
        Wallet::query()->create(['user_id' => $creator->id, 'balance' => 500, 'currency' => 'BDT', 'wallet_number' => 'ZLR-CASHOUT']);
        config([
            'wallet.withdraw.min_amount' => 500,
            'wallet.withdraw.max_amount' => 10000,
            'wallet.cashout.methods' => ['bKash', 'Nagad', 'Bank Transfer'],
            'wallet.commission.withdraw' => 0,
        ]);
        $cashoutService = new CashoutService($creator);
        $key = (string) Str::uuid();

        try {
            $cashoutService->createCashout(['amount' => 25, 'payment_method' => 'bKash', 'credentials' => '01700000000']);
            $this->fail('Amounts below the configured minimum must be rejected.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('cashouts', 0);
        }

        $request = ['amount' => 500, 'payment_method' => 'bKash', 'credentials' => '01700000000', 'request_key' => $key];
        $cashout = $cashoutService->createCashout($request);
        $this->assertSame($cashout->id, $cashoutService->createCashout($request)->id);
        $this->assertSame(0.0, (float) $creator->wallet->fresh()->balance->getAmount());
        $cashoutService->markAsPaid($cashout->id, 'BKASH-REF-123');
        $cashoutService->markAsPaid($cashout->id, 'BKASH-REF-123');
        $this->assertSame('BKASH-REF-123', $cashout->fresh()->payment_reference);
        $this->assertDatabaseCount('cashouts', 1);
    }

    public function test_admin_creator_history_filters_status_search_and_preserves_review_location(): void
    {
        $admin = $this->createUser('history-admin');
        $admin->update(['role' => UserRole::ADMIN]);
        $pending = $this->createUser('pending-creator');
        $approved = $this->createUser('approved-creator');
        foreach ([$pending, $approved] as $creator) {
            CreatorMonetizationApplication::query()->create([
                'user_id' => $creator->id, 'status' => $creator->is($pending) ? 'pending' : 'approved',
                'followers_at_application' => 500, 'applied_at' => now(),
            ]);
        }
        $this->actingAs($admin)->get('/admin/creator-monetization')
            ->assertOk()->assertViewMissing('applications')->assertSee('Program settings')->assertSee('Earnings adjustment');
        $this->get('/admin/creator-monetization/history?status=pending&search=pending-creator')
            ->assertOk()->assertViewHas('records', fn ($records) => $records->total() === 1 && $records->first()->user_id === $pending->id);
        $this->get('/admin/creator-monetization/history?status=approved')
            ->assertOk()->assertViewHas('records', fn ($records) => $records->total() === 1 && $records->first()->user_id === $approved->id);
        $application = CreatorMonetizationApplication::query()->where('user_id', $pending->id)->firstOrFail();
        $returnUrl = '/admin/creator-monetization/history?status=pending&search=pending-creator';
        $this->from($returnUrl)->post(route('admin.creator-monetization.review', $application), ['status' => 'approved'])
            ->assertRedirect($returnUrl);
        $this->get('/admin/creator-monetization/history?status=pending')
            ->assertOk()->assertViewHas('records', fn ($records) => $records->total() === 0);
        $this->get('/admin/creator-monetization/history?status=approved')
            ->assertOk()->assertViewHas('records', fn ($records) => $records->total() === 2);
        $this->get('/admin/creator-monetization/history?section=unknown')->assertNotFound();
        $this->get('/admin/creator-monetization/history?status=unknown')->assertStatus(422);
    }

    public function test_admin_history_retains_completed_payout_appeal_and_traffic_reviews(): void
    {
        $admin = $this->createUser('completed-history-admin');
        $admin->update(['role' => UserRole::ADMIN]);
        $creator = $this->createUser('completed-history-creator');
        CreatorPayoutAccount::query()->create([
            'creator_id' => $creator->id, 'payment_method' => 'bKash', 'details' => 'Account owner details',
            'status' => 'verified', 'submitted_at' => now(), 'verified_at' => now(),
        ]);
        DB::table('creator_earning_appeals')->insert([
            'creator_id' => $creator->id, 'reason' => 'Please review these creator earnings.',
            'status' => 'accepted', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('creator_traffic_flags')->insert([
            'creator_id' => $creator->id, 'reason_code' => 'repeat_views', 'event_count' => 10,
            'status' => 'cleared', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('creator_earning_adjustments')->insert([
            'creator_id' => $creator->id, 'amount_cents' => 125, 'currency' => 'USD',
            'reason' => 'Correction for creator earnings.', 'created_by' => $admin->id,
            'idempotency_key' => 'admin-history-adjustment', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs($admin);
        foreach (['payouts' => 'verified', 'appeals' => 'accepted', 'traffic' => 'cleared', 'adjustments' => 'all'] as $section => $status) {
            $this->get('/admin/creator-monetization/history?section='.$section.'&status='.$status.'&search='.$creator->username)
                ->assertOk()->assertViewHas('records', fn ($records) => $records->total() === 1);
        }
    }

    private function createUser(string $username): User
    {
        return User::query()->create([
            'first_name' => 'Test', 'last_name' => 'Creator', 'username' => $username,
            'caption' => '@'.$username, 'email' => $username.'@example.com', 'phone' => '',
            'website' => '', 'bio' => '', 'country' => null, 'city' => null, 'birth_day' => null,
            'birth_month' => null, 'birth_year' => null, 'age' => null, 'gender' => 'male',
            'last_active' => now()->timestamp, 'language' => 'en', 'avatar' => null, 'cover' => null,
            'verified' => false, 'tips' => [], 'email_verified_at' => now(), 'password' => 'password',
            'role' => UserRole::USER, 'theme' => 'light', 'publications_count' => 0,
            'followers_count' => 0, 'following_count' => 0, 'status' => UserStatus::ACTIVE, 'type' => UserType::AUTHOR,
        ]);
    }
}
