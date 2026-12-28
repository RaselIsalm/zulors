<?php

namespace Tests\Feature;

use App\Database\Configs\Table;
use App\Enums\Ad\AdApproval;
use App\Enums\Ad\AdStatus;
use App\Enums\Media\MediaStatus;
use App\Enums\Media\MediaType;
use App\Enums\Media\MediaVisibility;
use App\Enums\NotificationType;
use App\Enums\Post\PostStatus;
use App\Enums\Post\PostType;
use App\Enums\Report\ReportType;
use App\Enums\User\UserRole;
use App\Enums\User\UserStatus;
use App\Enums\User\UserType;
use App\Enums\User\FollowStatus;
use App\Enums\Wallet\TransactionType;
use App\Enums\Wallet\TransactionStatus;
use App\Enums\Wallet\TransactionDirection;
use App\Models\Ad;
use App\Models\AdImpression;
use App\Models\Media;
use App\Models\Post;
use App\Models\User;
use App\Models\Follow;
use App\Actions\Ad\AdShowAction;
use App\Actions\Ad\DeleteAdAction;
use App\Livewire\Business\Ads\Upsert as AdUpsert;
use App\Models\UserNotificationSettings;
use App\Services\Timeline\UserInterestService;
use App\Services\Relations\FollowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

class VideoSafetyAdsTest extends TestCase
{
    use RefreshDatabase;

    public function test_video_watch_events_update_metrics_and_change_for_you_ranking(): void
    {
        $viewer = $this->createUser('video-viewer');
        $author = $this->createUser('video-author');

        $skippedPost = $this->createPost($author, 'Skipped video #clips', now(), ['type' => PostType::VIDEO]);
        $skippedMedia = $this->createVideoMedia($skippedPost, 10);

        $loopedPost = $this->createPost($author, 'Looped video #clips', now()->subHour(), ['type' => PostType::VIDEO]);
        $loopedMedia = $this->createVideoMedia($loopedPost, 10);
        $freshPost = $this->createPost($author, 'Fresh post after video views', now()->subHours(2));

        $this->actingAs($viewer)
            ->withoutMiddleware()
            ->postJson('/api/timeline/telemetry/events', [
                'events' => [[
                    'event_type' => 'video_watch',
                    'post_id' => $skippedPost->id,
                    'media_id' => $skippedMedia->id,
                    'watch_time_seconds' => 3,
                    'duration_seconds' => 10,
                    'completion_rate' => 0.3,
                    'session_id' => 'skip-session',
                ]]
            ])
            ->assertOk()
            ->assertJsonPath('data.accepted', 1);

        $this->actingAs($viewer)
            ->withoutMiddleware()
            ->postJson('/api/timeline/telemetry/events', [
                'events' => [[
                    'event_type' => 'video_watch',
                    'post_id' => $loopedPost->id,
                    'media_id' => $loopedMedia->id,
                    'watch_time_seconds' => 22,
                    'duration_seconds' => 10,
                    'completion_rate' => 2.2,
                    'loop_count' => 1,
                    'session_id' => 'loop-session',
                ]]
            ])
            ->assertOk()
            ->assertJsonPath('data.accepted', 1);

        $this->assertDatabaseHas(Table::FEED_EVENTS, [
            'post_id' => $skippedPost->id,
            'event_type' => 'video_skip',
        ]);

        $this->assertDatabaseHas(Table::FEED_EVENTS, [
            'post_id' => $loopedPost->id,
            'event_type' => 'video_loop',
        ]);

        $this->assertDatabaseHas(Table::POST_VIDEO_METRICS, [
            'post_id' => $skippedPost->id,
            'skips_count' => 1,
        ]);

        $this->assertDatabaseHas(Table::POST_VIDEO_METRICS, [
            'post_id' => $loopedPost->id,
            'completions_count' => 1,
            'rewatches_count' => 1,
            'completion_rate' => 1,
        ]);

        $feedResponse = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/timeline/feed?type=for_you')
            ->assertOk();

        $feedIds = array_column($feedResponse->json('data'), 'id');

        $this->assertContains($freshPost->id, $feedIds);
        $this->assertNotContains($skippedPost->id, $feedIds);
        $this->assertNotContains($loopedPost->id, $feedIds);
    }

    public function test_spam_burst_freezes_posting_and_report_updates_safety_penalty(): void
    {
        $spammer = $this->createUser('spam-author');

        foreach(range(1, 10) as $index) {
            $this->actingAs($spammer)
                ->withoutMiddleware()
                ->postJson('/api/post/editor/create', [
                    'content' => "Burst post {$index}",
                ])
                ->assertOk();
        }

        $this->assertDatabaseHas(Table::USER_SAFETY_SCORES, [
            'user_id' => $spammer->id,
            'post_burst_count' => 10,
        ]);

        $this->actingAs($spammer)
            ->withoutMiddleware()
            ->postJson('/api/post/editor/create', [
                'content' => 'Blocked burst post',
            ])
            ->assertStatus(429);

        $reporter = $this->createUser('safety-reporter');
        $reportedAuthor = $this->createUser('reported-author');
        $reportedPost = $this->createPost($reportedAuthor, 'Reported unsafe post #risk');

        $this->actingAs($reporter)
            ->withoutMiddleware()
            ->postJson('/api/feedback/report/send', [
                'type' => ReportType::POST->value,
                'reason_index' => 0,
                'reportable_id' => $reportedPost->id,
            ])
            ->assertOk();

        $this->assertDatabaseHas(Table::USER_SAFETY_SCORES, [
            'user_id' => $reportedAuthor->id,
            'content_reports_count' => 1,
        ]);

        $feedResponse = $this->actingAs($reporter)
            ->withoutMiddleware()
            ->getJson('/api/timeline/feed?type=for_you')
            ->assertOk();

        $reportedPayload = collect($feedResponse->json('data'))->firstWhere('id', $reportedPost->id);

        $this->assertLessThan(0, $reportedPayload['meta']['ranking']['signals']['safety_penalty']);
    }

    public function test_ads_use_interest_targeting_and_frequency_cap(): void
    {
        config(['ads.personalization.ranking_enabled' => true]);
        $viewer = $this->createUser('ad-viewer');
        $viewer->forceFill(['birth_year' => 1995, 'birth_month' => 1, 'birth_day' => 1])->save();
        $viewer->adPreference()->create(['personalized_ads' => true, 'consented_at' => now(), 'consent_version' => config('ads.personalization.consent_version')]);
        app(\App\Services\Ad\UserAdInterestService::class)->record($viewer, 'tech', 60);

        $techAd = $this->createAd('Tech launch', ['tech']);
        $sportsAd = $this->createAd('Sports sale', ['sports'], [
            // Keep the relevance and frequency-cap assertions deterministic even
            // when this viewer is assigned to the exploration lane.
            'start_at' => now()->addDay(),
        ]);

        $deliveries = [];
        foreach([0, 1] as $index) {
            $response = $this->actingAs($viewer)->withoutMiddleware()->getJson('/api/ads/ad?placement=sidebar')->assertOk();
            $response->assertJsonPath('data.id', $techAd->id);
            $deliveryId = $response->json('data.delivery_id');
            $deliveries[] = $deliveryId;
            $this->actingAs($viewer)->withoutMiddleware()->postJson("/api/ads/deliveries/{$deliveryId}/viewable?placement=sidebar", [
                'visible_ratio' => 0.7, 'visible_seconds' => 1, 'is_video' => false,
            ])->assertOk();
        }

        $sportsAd->forceFill(['start_at' => now()->subMinute()])->save();

        $this->actingAs($viewer)->withoutMiddleware()->getJson('/api/ads/ad?placement=sidebar')
            ->assertOk()->assertJsonPath('data.id', $sportsAd->id);

        $this->assertSame(2, AdImpression::query()
            ->where('ad_id', $techAd->id)
            ->where('fingerprint', "user:{$viewer->id}")
            ->value('impressions_count'));
    }

    public function test_guest_ad_delivery_fingerprint_fits_database_column_and_keeps_post_cta(): void
    {
        $advertiser = $this->createUser('guest-ad-owner');
        $post = $this->createPost($advertiser, 'Guest campaign post #sale', now(), [
            'title' => 'Guest campaign sale',
            'type' => PostType::IMAGE,
        ]);
        $this->createImageMedia($post);
        $ad = $this->createAd('Guest campaign', [], [
            'owner' => $advertiser,
            'source_type' => 'post',
            'source_post_id' => $post->id,
            'cta_type' => 'LEARN_MORE',
            'cta_text' => 'Shop Now',
            'destination_type' => 'external_url',
            'target_url' => 'https://example.com/guest-campaign',
            'placement_flags' => ['feed'],
        ]);

        $response = $this->withoutMiddleware()
            ->getJson('/api/ads/ad?placement=feed')
            ->assertOk()
            ->assertJsonPath('data.id', $ad->id)
            ->assertJsonPath('data.placement', 'feed')
            ->assertJsonPath('data.placement_creative.kind', 'post')
            ->assertJsonPath('data.placement_creative.source_post.id', $post->id)
            ->assertJsonPath('data.cta_enabled', true)
            ->assertJsonPath('data.cta_text', 'Shop Now');

        $delivery = \App\Models\AdDelivery::query()
            ->where('delivery_id', $response->json('data.delivery_id'))
            ->firstOrFail();

        $this->assertSame(64, strlen($delivery->viewer_key));
        $this->assertNull($delivery->viewable_at);
        $this->assertSame(0, (int) $ad->refresh()->views_count);
        $this->assertSame(0.0, (float) $ad->refresh()->spent_budget);
        $this->assertDatabaseMissing('ad_impressions', [
            'ad_id' => $ad->id,
            'placement' => 'feed',
        ]);
    }

    public function test_hiding_an_ad_marks_delivery_and_suppresses_it_for_viewer(): void
    {
        $viewer = $this->createUser('hide-ad-viewer');
        $firstAd = $this->createAd('First hideable campaign', [], ['placement_flags' => ['feed']]);
        $secondAd = $this->createAd('Second hideable campaign', [], ['placement_flags' => ['feed']]);
        $this->createAdMedia($firstAd);
        $this->createAdMedia($secondAd);

        $firstResponse = $this->actingAs($viewer)->withoutMiddleware()
            ->getJson('/api/ads/ad?placement=feed')
            ->assertOk();
        $hiddenAdId = $firstResponse->json('data.id');
        $deliveryId = $firstResponse->json('data.delivery_id');
        $this->assertContains($hiddenAdId, [$firstAd->id, $secondAd->id]);

        $this->actingAs($viewer)->withoutMiddleware()
            ->postJson("/api/ads/event/{$hiddenAdId}?placement=feed", [
                'event_type' => 'hide',
                'delivery_id' => $deliveryId,
            ])
            ->assertOk();

        $this->assertDatabaseHas('ad_deliveries', [
            'delivery_id' => $deliveryId,
            'ad_id' => $hiddenAdId,
        ]);
        $this->assertNotNull(\App\Models\AdDelivery::query()->where('delivery_id', $deliveryId)->value('negative_feedback_at'));
        $this->assertDatabaseHas('ad_events', [
            'delivery_id' => $deliveryId,
            'event_type' => 'hide',
        ]);

        $nextResponse = $this->actingAs($viewer)->withoutMiddleware()
            ->getJson('/api/ads/ad?placement=feed')
            ->assertOk();
        $this->assertNotSame($hiddenAdId, $nextResponse->json('data.id'));
    }

    public function test_ad_personalization_requires_adult_opt_in_and_interest_reset_is_available(): void
    {
        config(['ads.personalization.ranking_enabled' => true]);
        $viewer = $this->createUser('ad-consent-viewer');
        app(\App\Services\Ad\UserAdInterestService::class)->recordSearch($viewer, 'coffee shops');
        $this->assertDatabaseCount('user_ad_interest_scores', 0);

        $this->actingAs($viewer)->withoutMiddleware()->patchJson('/api/settings/ad-personalization', [
            'personalized_ads' => true,
        ])->assertOk()->assertJsonPath('data.personalized_ads', false);

        $viewer->forceFill(['birth_year' => 1990, 'birth_month' => 1, 'birth_day' => 1])->save();
        $this->actingAs($viewer)->withoutMiddleware()->patchJson('/api/settings/ad-personalization', [
            'personalized_ads' => true,
        ])->assertOk()->assertJsonPath('data.personalized_ads', true);
        app(\App\Services\Ad\UserAdInterestService::class)->recordSearch($viewer, 'coffee shops');
        $this->assertDatabaseHas('user_ad_interest_scores', ['user_id' => $viewer->id, 'topic' => 'coffee shops']);

        $this->actingAs($viewer)->withoutMiddleware()->getJson('/api/settings/ad-interests')
            ->assertOk()->assertJsonPath('data.0.topic', 'coffee shops');
        $this->actingAs($viewer)->withoutMiddleware()->deleteJson('/api/settings/ad-interests')->assertOk();
        $this->assertDatabaseMissing('user_ad_interest_scores', ['user_id' => $viewer->id]);
    }

    public function test_ad_delivery_respects_requested_placement_and_schedule(): void
    {
        $viewer = $this->createUser('placement-viewer');
        $feedAd = $this->createAd('Feed placement ad', [], [
            'placement_flags' => ['feed'],
            'start_at' => now()->subMinute(),
            'end_at' => now()->addMinute(),
        ]);
        $expiredAd = $this->createAd('Expired feed ad', [], [
            'placement_flags' => ['feed'],
            'end_at' => now()->subMinute(),
        ]);

        $response = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/ads/ad?placement=feed')
            ->assertOk()
            ->assertJsonPath('data.id', $feedAd->id)
            ->assertJsonPath('data.placement_flags.0', 'feed');

        $deliveryId = $response->json('data.delivery_id');
        $this->assertDatabaseHas('ad_deliveries', ['delivery_id' => $deliveryId, 'placement' => 'feed']);
        $this->assertEquals(0, (float) $feedAd->refresh()->spent_budget);
        $this->assertDatabaseMissing('ad_impressions', [
            'ad_id' => $feedAd->id,
            'placement' => 'feed',
        ]);
        $this->actingAs($viewer)->withoutMiddleware()->postJson("/api/ads/deliveries/{$deliveryId}/viewable?placement=feed", [
            'visible_ratio' => 0.49, 'visible_seconds' => 1, 'is_video' => false,
        ])->assertStatus(422);
        $this->assertEquals(0, (float) $feedAd->refresh()->spent_budget);
        $this->actingAs($viewer)->withoutMiddleware()->postJson("/api/ads/deliveries/{$deliveryId}/viewable?placement=feed", [
            'visible_ratio' => 0.5, 'visible_seconds' => 1, 'is_video' => false,
        ])->assertOk();
        $this->actingAs($viewer)->withoutMiddleware()->postJson("/api/ads/deliveries/{$deliveryId}/viewable?placement=feed", [
            'visible_ratio' => 0.9, 'visible_seconds' => 5, 'is_video' => false,
        ])->assertOk();
        $this->assertDatabaseHas('ad_impressions', ['ad_id' => $feedAd->id, 'placement' => 'feed']);
        $this->assertSame(1, (int) $feedAd->refresh()->views_count);
        $this->assertEquals(0.01, (float) $feedAd->refresh()->spent_budget);
        $this->assertDatabaseCount('ad_events', 2);

        $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/ads/ad?placement=reels')
            ->assertOk()
            ->assertJsonPath('data', null);

        $this->assertDatabaseMissing('ad_impressions', ['ad_id' => $expiredAd->id]);
    }

    public function test_home_feed_injects_native_sponsored_item_without_replacing_posts(): void
    {
        $viewer = $this->createUser('native-feed-viewer');
        $author = $this->createUser('native-feed-author');

        foreach(range(1, 6) as $index) {
            $this->createPost($author, "Organic feed post {$index}", now()->subMinutes($index));
        }

        $ad = $this->createAd('Native feed campaign', [], [
            'owner' => $author,
            'placement_flags' => ['feed'],
        ]);
        $this->createAdMedia($ad);

        $response = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/timeline/feed?type=for_you&candidate_limit=20')
            ->assertOk();

        $data = $response->json('data');
        $this->assertContains('ad', array_column($data, 'type'));
        $this->assertSame($ad->id, collect($data)->firstWhere('type', 'ad')['ad']['id']);
        $this->assertSame($ad->id, $data[6]['ad']['id']);
        $this->assertDatabaseHas('ad_deliveries', ['ad_id' => $ad->id, 'placement' => 'feed']);
        $this->assertDatabaseMissing('ad_impressions', ['ad_id' => $ad->id, 'placement' => 'feed']);
    }

    public function test_reels_feed_injects_only_reels_placement_ads(): void
    {
        $viewer = $this->createUser('native-reels-viewer');
        $author = $this->createUser('native-reels-author');
        foreach (range(1, 5) as $number) {
            $organic = $this->createPost($author, "Organic reel {$number}", now()->subMinutes($number), ['type' => PostType::VIDEO]);
            $this->createVideoMedia($organic, 12);
        }

        $reelsAd = $this->createAd('Native reels campaign', [], [
            'owner' => $author,
            'placement_flags' => ['reels'],
        ]);
        $this->createAdMedia($reelsAd);

        $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/timeline/feed?type=reels')
            ->assertOk()
            ->assertJsonPath('data.5.type', 'ad')
            ->assertJsonPath('data.5.ad.id', $reelsAd->id)
            ->assertJsonPath('data.5.meta.placement', 'reels');

        $this->assertDatabaseHas('ad_deliveries', ['ad_id' => $reelsAd->id, 'placement' => 'reels']);
        $this->assertDatabaseMissing('ad_impressions', ['ad_id' => $reelsAd->id, 'placement' => 'reels']);
    }

    public function test_feed_sponsored_video_entry_opens_same_campaign_as_first_reel_without_duplicate_source_post(): void
    {
        $viewer = $this->createUser('sponsored-entry-viewer');
        $advertiser = $this->createUser('sponsored-entry-advertiser');
        $sourcePost = $this->createPost($advertiser, 'Sponsored source video #campaign', now(), [
            'type' => PostType::VIDEO,
        ]);
        $sourceMedia = $this->createVideoMedia($sourcePost, 18);
        $ad = $this->createAd('Sponsored entry campaign', [], [
            'owner' => $advertiser,
            'source_type' => 'post',
            'source_post_id' => $sourcePost->id,
            'type' => 'video',
            'cta_type' => 'SIGN_UP',
            'cta_text' => 'Sign Up',
            'placement_flags' => ['feed', 'reels'],
        ]);

        $response = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/timeline/feed?' . http_build_query([
                'type' => 'reels',
                'filter' => [
                    'page' => 1,
                    'seed_hash_id' => $sourcePost->hash_id,
                    'sponsored_ad_id' => $ad->id,
                ],
            ]))
            ->assertOk()
            ->assertJsonPath('data.0.type', 'ad')
            ->assertJsonPath('data.0.ad.id', $ad->id)
            ->assertJsonPath('data.0.ad.placement', 'reels')
            ->assertJsonPath('data.0.ad.placement_creative.kind', 'post')
            ->assertJsonPath('data.0.ad.placement_creative.source_post.id', $sourcePost->id)
            ->assertJsonPath('data.0.ad.cta_text', 'Sign Up');

        $items = $response->json('data');
        $this->assertSame(1, count(array_filter($items, fn($item) => ($item['type'] ?? null) === 'ad')));
        $this->assertNotContains($sourcePost->id, array_map(fn($item) => (int) ($item['id'] ?? 0), $items));
        $deliveryId = $response->json('data.0.ad.delivery_id');
        $this->assertDatabaseHas('ad_deliveries', ['delivery_id' => $deliveryId, 'ad_id' => $ad->id]);
        $this->assertDatabaseMissing('ad_impressions', ['ad_id' => $ad->id, 'placement' => 'reels']);

        $this->actingAs($viewer)
            ->withoutMiddleware()
            ->postJson("/api/ads/event/{$ad->id}?placement=reels", ['event_type' => 'reel_open', 'delivery_id' => $deliveryId])
            ->assertOk();
        $this->assertDatabaseHas('ad_events', [
            'ad_id' => $ad->id,
            'campaign_id' => $ad->id,
            'event_type' => 'reel_open',
            'placement' => 'reels',
        ]);
        $this->assertDatabaseMissing('ad_events', [
            'ad_id' => $ad->id,
            'event_type' => 'cta_click',
            'placement' => 'reels',
        ]);
        $this->assertDatabaseMissing('ad_events', ['ad_id' => $ad->id, 'event_type' => 'cta_click', 'placement' => 'reels']);

        $this->actingAs($viewer)
            ->withoutMiddleware()
            ->get("/api/ads/click/{$ad->id}?placement=reels&delivery_id={$deliveryId}")
            ->assertRedirect();
        $this->assertDatabaseHas('ad_events', [
            'ad_id' => $ad->id,
            'event_type' => 'cta_click',
            'placement' => 'reels',
            'delivery_id' => $deliveryId,
        ]);
        $this->assertDatabaseHas('ad_impressions', [
            'ad_id' => $ad->id,
            'placement' => 'reels',
            'clicks_count' => 1,
        ]);
    }

    public function test_reels_entry_uses_optional_video_asset_and_ineligible_campaign_falls_back_without_impression(): void
    {
        $viewer = $this->createUser('sponsored-asset-viewer');
        $advertiser = $this->createUser('sponsored-asset-advertiser');
        $sourcePost = $this->createPost($advertiser, 'Fallback source video #campaign', now(), [
            'type' => PostType::VIDEO,
        ]);
        $this->createVideoMedia($sourcePost, 18);
        $ad = $this->createAd('Reels asset campaign', [], [
            'owner' => $advertiser,
            'source_type' => 'post',
            'source_post_id' => $sourcePost->id,
            'type' => 'video',
            'placement_flags' => ['feed', 'reels'],
            'cta_type' => 'LEARN_MORE',
        ]);
        $reelsMedia = $ad->media()->create([
            'source_path' => "ads/videos/reels-{$ad->id}.mp4",
            'thumbnail_path' => "ads/video_thumbnails/reels-{$ad->id}.jpg",
            'type' => MediaType::VIDEO,
            'status' => MediaStatus::PROCESSED,
            'disk' => 'public',
            'thumbnail_disk' => 'public',
            'extension' => 'mp4',
            'mime' => 'video/mp4',
            'size' => '100',
            'thumbnail_size' => '10',
            'metadata' => ['duration_seconds' => 15, 'is_portrait' => true, 'aspect_ratio' => 0.5625],
        ]);
        $ad->update(['reels_media_id' => $reelsMedia->id]);

        $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/timeline/feed?' . http_build_query([
                'type' => 'reels',
                'filter' => ['page' => 1, 'seed_hash_id' => $sourcePost->hash_id, 'sponsored_ad_id' => $ad->id],
            ]))
            ->assertOk()
            ->assertJsonPath('data.0.ad.placement_creative.kind', 'asset')
            ->assertJsonPath('data.0.ad.placement_creative.media_type', 'video')
            ->assertJsonPath('data.0.ad.placement_creative.video_url', $reelsMedia->source_url);

        $invalidMediaAd = $this->createAd('Invalid Reels media campaign', [], [
            'owner' => $advertiser,
            'source_type' => 'post',
            'source_post_id' => $sourcePost->id,
            'type' => 'video',
            'placement_flags' => ['feed', 'reels'],
        ]);
        $invalidImage = $this->createAdMedia($invalidMediaAd);
        $invalidMediaAd->update(['reels_media_id' => $invalidImage->id]);

        $invalidResponse = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/timeline/feed?' . http_build_query([
                'type' => 'reels',
                'filter' => ['page' => 1, 'sponsored_ad_id' => $invalidMediaAd->id],
            ]))
            ->assertOk();
        $this->assertSame([], array_values(array_filter($invalidResponse->json('data'), fn($item) => ($item['type'] ?? null) === 'ad')));
        $this->assertDatabaseMissing('ad_impressions', ['ad_id' => $invalidMediaAd->id, 'placement' => 'reels']);

        $pausedAd = $this->createAd('Paused Reels campaign', [], [
            'owner' => $advertiser,
            'source_type' => 'post',
            'source_post_id' => $sourcePost->id,
            'type' => 'video',
            'status' => AdStatus::PAUSED,
            'placement_flags' => ['feed', 'reels'],
        ]);
        $fallback = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/timeline/feed?' . http_build_query([
                'type' => 'reels',
                'filter' => ['page' => 1, 'seed_hash_id' => $sourcePost->hash_id, 'sponsored_ad_id' => $pausedAd->id],
            ]))
            ->assertOk();

        $this->assertSame([], array_values(array_filter($fallback->json('data'), fn($item) => ($item['type'] ?? null) === 'ad')));
        $this->assertDatabaseMissing('ad_impressions', ['ad_id' => $pausedAd->id, 'placement' => 'reels']);
    }

    public function test_campaign_detail_reports_video_metrics_by_placement(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-04 23:00:00', 'UTC'));
        $advertiser = $this->createUser('placement-analytics-owner');
        $ad = $this->createAd('Placement analytics campaign', [], [
            'owner' => $advertiser,
            'placement_flags' => ['feed', 'reels'],
        ]);
        AdImpression::query()->create([
            'ad_id' => $ad->id,
            'fingerprint' => 'user:feed-viewer',
            'placement' => 'feed',
            'impressions_count' => 4,
            'clicks_count' => 1,
        ]);
        AdImpression::query()->create([
            'ad_id' => $ad->id,
            'fingerprint' => 'user:reels-viewer',
            'placement' => 'reels',
            'impressions_count' => 6,
            'clicks_count' => 2,
        ]);
        $ad->events()->createMany([
            ['campaign_id' => $ad->id, 'event_type' => 'video_start', 'placement' => 'reels'],
            ['campaign_id' => $ad->id, 'event_type' => 'three_second_view', 'placement' => 'reels'],
            ['campaign_id' => $ad->id, 'event_type' => 'completed_view', 'placement' => 'reels'],
            ['campaign_id' => $ad->id, 'event_type' => 'video_watch', 'placement' => 'reels', 'watch_time_seconds' => 3],
        ]);

        $this->actingAs($advertiser)
            ->withoutMiddleware()
            ->get(route('business.ads.show', $ad->id))
            ->assertOk()
            ->assertViewHas('adAnalytics', function(array $analytics) {
                return $analytics['placements']['feed']['impressions'] === 4
                    && $analytics['placements']['feed']['ctr'] === 25.0
                    && $analytics['placements']['reels']['video_views'] === 1
                    && $analytics['placements']['reels']['three_second_views'] === 1
                    && $analytics['placements']['reels']['completions'] === 1
                    && $analytics['placements']['reels']['watch_seconds'] === 3.0
                    && $analytics['placements']['reels']['ctr'] === 33.33;
            });

        $ad->events()->create([
            'campaign_id' => $ad->id, 'event_type' => 'video_start', 'placement' => 'reels',
            'created_at' => now()->subDays(2),
        ]);
        $today = now(\App\Services\Ad\BangladeshAdBudget::ZONE)->toDateString();
        $this->get(route('business.ads.show', ['adId' => $ad->id, 'from' => $today, 'to' => $today]))
            ->assertOk()
            ->assertViewHas('adAnalytics', fn (array $analytics) => $analytics['placements']['reels']['video_views'] === 1);
    }

    public function test_no_button_ad_has_no_resolvable_destination(): void
    {
        $ad = $this->createAd('No button campaign', [], ['cta_type' => 'NO_BUTTON']);

        $this->assertNull(app(\App\Services\Ad\AdDestinationResolver::class)->resolve($ad));
    }

    public function test_no_button_ad_click_endpoint_is_not_clickable(): void
    {
        $viewer = $this->createUser('no-button-click-viewer');
        $ad = $this->createAd('No button click campaign', [], [
            'cta_type' => 'NO_BUTTON',
            'target_url' => null,
        ]);

        $this->actingAs($viewer)
            ->withoutMiddleware()
            ->get("/api/ads/click/{$ad->id}")
            ->assertNotFound();

        $this->assertDatabaseHas('ads', [
            'id' => $ad->id,
            'clicks_count' => 0,
        ]);
    }

    public function test_post_sourced_no_button_ad_exposes_native_post_without_destination(): void
    {
        $viewer = $this->createUser('native-post-ad-viewer');
        $advertiser = $this->createUser('native-post-ad-owner');
        $post = $this->createPost($advertiser, 'Native post content #offers', now(), [
            'title' => 'Native post title',
            'type' => PostType::IMAGE,
        ]);
        $this->createImageMedia($post);

        $ad = $this->createAd('Native post campaign', [], [
            'owner' => $advertiser,
            'source_type' => 'post',
            'source_post_id' => $post->id,
            'cta_type' => 'NO_BUTTON',
            'cta_text' => 'No Button',
            'target_url' => null,
            'type' => 'image',
            'placement_flags' => ['feed'],
        ]);

        $response = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/ads/ad?placement=feed')
            ->assertOk()
            ->assertJsonPath('data.id', $ad->id)
            ->assertJsonPath('data.source_type', 'post')
            ->assertJsonPath('data.source_post.id', $post->id)
            ->assertJsonPath('data.source_post.relations.user.id', $advertiser->id)
            ->assertJsonPath('data.click_url', null)
            ->assertJsonPath('data.target_url', null)
            ->assertJsonPath('data.cta_type', 'NO_BUTTON');
    }

    public function test_reviewed_creative_uses_the_original_post_for_engagement_in_feed_and_reels(): void
    {
        $viewer = $this->createUser('reviewed-engagement-viewer');
        $advertiser = $this->createUser('reviewed-engagement-owner');
        $post = $this->createPost($advertiser, 'Current post caption', now(), [
            'type' => PostType::IMAGE,
            'comments_count' => 3,
            'shares_count' => 7,
        ]);
        $this->createImageMedia($post);

        $ad = $this->createAd('Reviewed campaign', [], [
            'owner' => $advertiser,
            'source_type' => 'post',
            'source_post_id' => $post->id,
            'reviewed_post_snapshot' => true,
            'placement_flags' => ['feed', 'reels'],
        ]);
        $asset = $this->createAdMedia($ad);

        foreach (['feed', 'reels'] as $placement) {
            $this->actingAs($viewer)->withoutMiddleware()
                ->getJson("/api/ads/ad?placement={$placement}")
                ->assertOk()
                ->assertJsonPath('data.id', $ad->id)
                ->assertJsonPath('data.source_type', 'creative')
                ->assertJsonPath('data.placement_creative.kind', 'asset')
                ->assertJsonPath('data.creative_items.0.id', $asset->id)
                ->assertJsonPath('data.primary_text', $ad->content)
                ->assertJsonPath('data.engagement_post.id', $post->id)
                ->assertJsonPath('data.engagement_post.hash_id', $post->hash_id)
                ->assertJsonPath('data.engagement_post.comments_count.raw', 3)
                ->assertJsonPath('data.engagement_post.shares_count.raw', 7);
        }
    }

    public function test_advertiser_follow_state_and_requested_follow_cancellation(): void
    {
        $advertiser = $this->createUser('ad-follow-owner');
        $follower = $this->createUser('ad-follow-viewer');
        $requester = $this->createUser('ad-request-viewer');
        $ad = $this->createAd('Follow campaign', [], [
            'owner' => $advertiser,
            'placement_flags' => ['feed'],
        ]);

        Follow::create([
            'follower_id' => $follower->id,
            'following_id' => $advertiser->id,
            'status' => FollowStatus::FOLLOWING->value,
        ]);
        Follow::create([
            'follower_id' => $requester->id,
            'following_id' => $advertiser->id,
            'status' => FollowStatus::REQUESTED->value,
        ]);

        $this->actingAs($follower)->withoutMiddleware()
            ->getJson('/api/ads/ad?placement=feed')
            ->assertOk()
            ->assertJsonPath('data.id', $ad->id)
            ->assertJsonPath('data.advertiser.meta.relationship.follow.following', true)
            ->assertJsonPath('data.advertiser.meta.relationship.follow.requested', false)
            ->assertJsonPath('data.advertiser.meta.relationship.follow.can_follow', true);

        $this->actingAs($requester)->withoutMiddleware()
            ->getJson('/api/ads/ad?placement=feed')
            ->assertOk()
            ->assertJsonPath('data.advertiser.meta.relationship.follow.following', false)
            ->assertJsonPath('data.advertiser.meta.relationship.follow.requested', true);

        (new FollowService($requester, $advertiser))->unfollow();
        $this->assertDatabaseMissing('follows', [
            'follower_id' => $requester->id,
            'following_id' => $advertiser->id,
        ]);
        $this->assertSame(0, $requester->fresh()->following_count);
    }

    public function test_home_feed_injects_post_sourced_ad_with_native_post_payload(): void
    {
        $viewer = $this->createUser('native-post-feed-viewer');
        $advertiser = $this->createUser('native-post-feed-owner');
        $post = $this->createPost($advertiser, 'Feed boost content', now(), [
            'title' => 'Feed boost title',
            'type' => PostType::IMAGE,
        ]);
        $this->createImageMedia($post);

        foreach(range(1, 6) as $index) {
            $this->createPost($advertiser, "Organic post {$index}", now()->subMinutes($index));
        }

        $ad = $this->createAd('Feed post campaign', [], [
            'owner' => $advertiser,
            'source_type' => 'post',
            'source_post_id' => $post->id,
            'cta_type' => 'NO_BUTTON',
            'cta_text' => 'No Button',
            'target_url' => null,
            'placement_flags' => ['feed'],
        ]);

        $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/timeline/feed?type=for_you&candidate_limit=20')
            ->assertOk()
            ->assertJsonPath('data.6.type', 'ad')
            ->assertJsonPath('data.6.ad.id', $ad->id)
            ->assertJsonPath('data.6.ad.source_post.id', $post->id)
            ->assertJsonPath('data.6.ad.share_url', $post->url)
            ->assertJsonPath('data.6.ad.click_url', null);
    }

    public function test_post_sourced_ad_exposes_and_tracks_explicit_cta_destination(): void
    {
        $viewer = $this->createUser('native-post-cta-viewer');
        $advertiser = $this->createUser('native-post-cta-owner');
        $post = $this->createPost($advertiser, 'CTA post content', now(), [
            'type' => PostType::TEXT,
        ]);
        $ad = $this->createAd('CTA post campaign', [], [
            'owner' => $advertiser,
            'source_type' => 'post',
            'source_post_id' => $post->id,
            'cta_type' => 'LEARN_MORE',
            'cta_text' => 'Learn More',
            'destination_type' => 'external_url',
            'target_url' => 'https://example.com/cta-post',
            'placement_flags' => ['feed'],
        ]);

        $response = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/ads/ad?placement=feed')
            ->assertOk()
            ->assertJsonPath('data.source_post.id', $post->id)
            ->assertJsonPath('data.cta_type', 'LEARN_MORE')
            ->assertJsonPath('data.target_url', null)
            ->assertJsonPath('data.cta_enabled', true);
        $deliveryId = $response->json('data.delivery_id');
        $this->assertSame(url("/api/ads/click/{$ad->id}?placement=feed&delivery_id={$deliveryId}"), $response->json('data.click_url'));

        $this->actingAs($viewer)
            ->withoutMiddleware()
            ->get("/api/ads/click/{$ad->id}?placement=feed&delivery_id={$deliveryId}")
            ->assertRedirect('https://example.com/cta-post');

        $this->assertDatabaseHas('ads', [
            'id' => $ad->id,
            'clicks_count' => 1,
        ]);
    }

    public function test_business_ad_form_allows_no_button_without_target_url(): void
    {
        $advertiser = $this->createUser('no-button-owner');
        $this->createWallet($advertiser, 50);
        $ad = $advertiser->advertising()->create(['status' => AdStatus::DRAFT]);
        $this->createAdMedia($ad);

        Livewire::actingAs($advertiser)
            ->test(AdUpsert::class, ['adData' => $ad, 'upsertType' => 'create'])
            ->set('formData.title', 'No button campaign')
            ->set('formData.content', 'A campaign without a call to action destination.')
            ->set('formData.cta_type', 'NO_BUTTON')
            ->set('formData.cta_text', 'Send Message')
            ->set('formData.target_url', '')
            ->set('formData.total_budget', 10)
            ->set('formData.price_per_view', 0.05)
            ->call('nextStep')->call('nextStep')->call('nextStep')->call('nextStep')->call('nextStep')
            ->call('requestConfirmation')->call('confirmSave')
            ->assertHasNoErrors()
            ->assertRedirect(route('business.ads.index'));

        $this->assertSame('NO_BUTTON', $ad->refresh()->cta_type);
        $this->assertNull($ad->target_url);
    }

    public function test_profile_destination_uses_profile_url_before_target_url(): void
    {
        $owner = $this->createUser('profile-destination-owner');
        $ad = $this->createAd('Profile campaign', [], [
            'owner' => $owner,
            'destination_type' => 'profile',
            'target_url' => 'https://fallback.example/profile',
        ]);

        $this->assertSame(
            $owner->profile_url,
            app(\App\Services\Ad\AdDestinationResolver::class)->resolve($ad)
        );
    }

    public function test_phone_and_whatsapp_destinations_use_advertiser_phone(): void
    {
        $owner = $this->createUser('phone-destination-owner');
        $owner->forceFill(['phone' => '+1 (555) 123-4567'])->save();

        $phoneAd = $this->createAd('Phone campaign', [], ['owner' => $owner, 'destination_type' => 'phone']);
        $whatsappAd = $this->createAd('WhatsApp campaign', [], ['owner' => $owner, 'destination_type' => 'whatsapp']);

        $resolver = app(\App\Services\Ad\AdDestinationResolver::class);

        $this->assertSame('tel:+15551234567', $resolver->resolve($phoneAd));
        $this->assertSame('https://wa.me/15551234567', $resolver->resolve($whatsappAd));
    }

    public function test_phone_destination_without_advertiser_phone_requires_target_url(): void
    {
        $advertiser = $this->createUser('missing-phone-owner');
        $this->createWallet($advertiser, 50);
        $ad = $advertiser->advertising()->create(['status' => AdStatus::DRAFT]);
        $this->createAdMedia($ad);

        Livewire::actingAs($advertiser)
            ->test(AdUpsert::class, ['adData' => $ad, 'upsertType' => 'create'])
            ->set('formData.title', 'Phone campaign')
            ->set('formData.content', 'A phone campaign with a fallback destination.')
            ->set('formData.cta_type', 'CALL_NOW')
            ->set('formData.cta_text', 'Call Now')
            ->set('formData.destination_type', 'phone')
            ->set('formData.target_url', '')
            ->set('formData.total_budget', 10)
            ->set('formData.price_per_view', 0.05)
            ->call('requestConfirmation')
            ->assertHasErrors(['formData.target_url']);
    }

    public function test_ad_event_endpoint_records_reels_watch_metrics(): void
    {
        $viewer = $this->createUser('ad-event-viewer');
        $ad = $this->createAd('Tracked reels campaign', [], ['placement_flags' => ['reels']]);

        $this->actingAs($viewer)
            ->withoutMiddleware()
            ->postJson("/api/ads/event/{$ad->id}?placement=reels", [
                'event_type' => 'completed_view',
                'watch_time_seconds' => 9.5,
                'completion_rate' => 1,
                'session_id' => 'reels-session',
            ])
            ->assertOk();

        $this->assertDatabaseHas('ad_events', [
            'ad_id' => $ad->id,
            'event_type' => 'completed_view',
            'placement' => 'reels',
            'watch_time_seconds' => 9.5,
        ]);
    }

    public function test_business_ad_form_submits_pending_campaign_without_allocating_budget(): void
    {
        $advertiser = $this->createUser('campaign-owner');
        $this->createWallet($advertiser, 50);
        $ad = $advertiser->advertising()->create([
            'status' => AdStatus::DRAFT,
        ]);

        $this->createAdMedia($ad);

        $this->actingAs($advertiser);

        Livewire::test(AdUpsert::class, [
            'adData' => $ad,
            'upsertType' => 'create',
        ])
            ->set('formData.title', 'AI creator campaign')
            ->set('formData.content', 'A practical offer for creators who want better AI tools, workflow templates, and faster publishing results.')
            ->set('formData.cta_text', 'Open now')
            ->set('formData.total_budget', 10)
            ->set('formData.price_per_view', 0.05)
            ->set('formData.target_topics', '#Tech, AI, laravel, tech')
            ->set('formData.target_url', 'https://example.com/ad')
            ->call('nextStep')->call('nextStep')->call('nextStep')->call('nextStep')->call('nextStep')
            ->call('requestConfirmation')->call('confirmSave')
            ->assertHasNoErrors()
            ->assertRedirect(route('business.ads.index'));

        $ad->refresh();
        $advertiser->wallet->refresh();

        $this->assertSame(AdStatus::PUBLISHED, $ad->status);
        $this->assertSame(AdApproval::PENDING, $ad->approval);
        $this->assertEquals(10.00, (float) $ad->total_budget);
        $this->assertEquals(0.05, (float) $ad->price_per_view);
        $this->assertSame(['tech', 'ai', 'laravel'], $ad->target_topics);
        $this->assertNull($ad->funding_metadata);
        $this->assertNull($ad->pause_reason);
        $this->assertEquals(50.00, $advertiser->wallet->balance->getAmount());

        $this->assertDatabaseMissing(Table::WALLET_TRANSACTIONS, [
            'wallet_id' => $advertiser->wallet->id,
            'amount' => 10,
            'transaction_type' => TransactionType::ADVERTISING->value,
            'direction' => TransactionDirection::OUTGOING->value,
            'status' => TransactionStatus::COMPLETED->value,
        ]);
    }

    public function test_business_ad_form_rejects_malformed_target_url(): void
    {
        $advertiser = $this->createUser('malformed-url-owner');
        $this->createWallet($advertiser, 50);
        $ad = $advertiser->advertising()->create([
            'status' => AdStatus::DRAFT,
        ]);

        $this->createAdMedia($ad);

        Livewire::actingAs($advertiser)
            ->test(AdUpsert::class, [
                'adData' => $ad,
                'upsertType' => 'create',
            ])
            ->set('formData.title', 'Malformed URL campaign')
            ->set('formData.content', 'A practical offer for users who want a clear destination URL.')
            ->set('formData.cta_text', 'Learn More')
            ->set('formData.total_budget', 10)
            ->set('formData.price_per_view', 0.05)
            ->set('formData.target_url', 'createhttp://127.0.0.1:8765')
            ->call('requestConfirmation')
            ->assertHasErrors(['formData.target_url']);

        $this->assertNull($ad->refresh()->target_url);
    }

    public function test_business_ad_form_persists_structured_campaign_fields(): void
    {
        $advertiser = $this->createUser('structured-campaign-owner');
        $this->createWallet($advertiser, 50);
        $ad = $advertiser->advertising()->create(['status' => AdStatus::DRAFT]);
        $this->createAdMedia($ad)->update(['type' => MediaType::VIDEO, 'mime' => 'video/mp4',
            'source_path' => "ads/creatives/{$ad->id}.mp4", 'extension' => 'mp4']);

        Livewire::actingAs($advertiser)
            ->test(AdUpsert::class, ['adData' => $ad, 'upsertType' => 'create'])
            ->set('formData.title', 'Structured campaign title')
            ->set('formData.media_type', 'video')
            ->set('formData.content', 'A practical offer for users who want a structured campaign destination.')
            ->set('formData.cta_text', 'Learn More')
            ->set('formData.cta_type', 'LEARN_MORE')
            ->set('formData.destination_type', 'external_url')
            ->set('formData.objective', 'offer')
            ->set('formData.placement_flags', ['feed', 'reels'])
            ->assertDontSee('Reels video (optional)')
            ->set('formData.frequency_cap', 2)
            ->set('formData.target_url', 'https://example.com/offer')
            ->set('formData.total_budget', 10)
            ->set('formData.price_per_view', 0.05)
            ->call('nextStep')
            ->call('nextStep')->call('nextStep')->call('nextStep')->call('nextStep')
            ->call('requestConfirmation')->call('confirmSave')
            ->assertHasNoErrors()
            ->assertRedirect(route('business.ads.index'));

        $ad->refresh();

        $this->assertSame('offer', $ad->objective);
        $this->assertSame(['feed', 'reels'], $ad->placement_flags);
        $this->assertSame('LEARN_MORE', $ad->cta_type);
        $this->assertSame('external_url', $ad->destination_type);
        $this->assertSame(2, $ad->frequency_cap);
    }

    public function test_business_ad_form_persists_date_schedule_category_and_multiple_detailed_targeting_chips(): void
    {
        $advertiser = $this->createUser('detailed-targeting-owner');
        $this->createWallet($advertiser, 50);
        $ad = $advertiser->advertising()->create(['status' => AdStatus::DRAFT]);
        $this->createAdMedia($ad);

        $startAt = now()->addHour()->format('Y-m-d\\TH:i');
        $endAt = now()->addDay()->format('Y-m-d\\TH:i');
        $topics = collect(range(1, 12))->map(fn(int $number) => "audience-keyword-{$number}")->all();

        $component = Livewire::actingAs($advertiser)
            ->test(AdUpsert::class, ['adData' => $ad, 'upsertType' => 'create'])
            ->set('formData.title', 'Detailed audience campaign')
            ->set('formData.content', 'A campaign with a scheduled date, a broad category, and multiple detailed audience keywords.')
            ->set('formData.cta_type', 'NO_BUTTON')
            ->set('formData.cta_text', 'No Button')
            ->set('formData.start_at', $startAt)
            ->set('formData.end_at', $endAt)
            ->set('formData.target_category', 'technology')
            ->set('formData.total_budget', 10)
            ->set('formData.price_per_view', 0.05);

        foreach($topics as $topic) {
            $component->call('addTargetTopic', $topic);
        }

        $component
            ->call('nextStep')->call('nextStep')->call('nextStep')->call('nextStep')->call('nextStep')
            ->call('requestConfirmation')->call('confirmSave')
            ->assertHasNoErrors()
            ->assertRedirect(route('business.ads.index'));

        $ad->refresh();

        $this->assertSame('technology', $ad->target_category);
        $this->assertSame($topics, $ad->target_topics);
        $this->assertSame($startAt, $ad->start_at->format('Y-m-d\\TH:i'));
        $this->assertSame($endAt, $ad->end_at->format('Y-m-d\\TH:i'));
    }

    public function test_business_ad_form_can_boost_existing_post_without_creative_fields(): void
    {
        $advertiser = $this->createUser('boost-post-owner');
        $this->createWallet($advertiser, 0);
        $post = $this->createPost($advertiser, 'Boost this post for a seasonal sale #offers', now(), [
            'title' => 'Seasonal sale post',
            'type' => PostType::IMAGE,
        ]);
        $image = $this->createImageMedia($post);
        \Illuminate\Support\Facades\Storage::fake($image->disk)->put($image->source_path, 'boosted image');
        $ad = $advertiser->advertising()->create([
            'status' => AdStatus::DRAFT,
        ]);

        $this->actingAs($advertiser);

        Livewire::test(AdUpsert::class, [
            'adData' => $ad,
            'upsertType' => 'create',
        ])
            ->call('setSourceType', 'post')
            ->set('formData.source_post_id', $post->id)
            ->set('formData.cta_type', 'LEARN_MORE')
            ->set('formData.cta_text', 'Shop Now')
            ->set('formData.target_url', $post->url)
            ->set('formData.total_budget', 10)
            ->set('formData.price_per_view', 0.05)
            ->set('formData.target_topics', '#sale')
            ->call('nextStep')->call('nextStep')->call('nextStep')->call('nextStep')->call('nextStep')
            ->call('requestConfirmation')->call('confirmSave')
            ->assertHasNoErrors()
            ->assertRedirect(route('business.ads.index'));

        $ad->refresh();

        $this->assertSame('post', $ad->source_type);
        $this->assertSame($post->id, $ad->source_post_id);
        $this->assertSame('Seasonal sale post', $ad->title);
        $this->assertSame('image', $ad->type);
        $this->assertSame('LEARN_MORE', $ad->cta_type);
        $this->assertSame('Shop Now', $ad->cta_text);
        $this->assertSame($post->url, $ad->target_url);
        $this->assertTrue($ad->reviewed_post_snapshot);
        $this->assertCount(1, $ad->campaignMedia());
    }

    public function test_boost_post_picker_fetches_recent_posts_on_demand(): void
    {
        $advertiser = $this->createUser('boost-search-owner');
        $this->actingAs($advertiser);

        $recentPost = $this->createPost($advertiser, 'Latest active boostable post', now(), [
            'title' => 'Latest campaign',
            'type' => PostType::IMAGE,
        ]);
        $this->createImageMedia($recentPost);

        $ad = $advertiser->advertising()->create([
            'status' => AdStatus::DRAFT,
        ]);

        Livewire::test(AdUpsert::class, [
            'adData' => $ad,
            'upsertType' => 'create',
        ])
            ->call('setSourceType', 'post')
            ->assertDontSee('Latest campaign')
            ->call('browseBoostPosts')
            ->assertReturned(fn ($result) => array_column($result['posts'], 'id') === [$recentPost->id]
                && ! $result['hasMore'])
            ->assertDontSee('Latest campaign');
    }

    public function test_boost_post_search_matches_title_content_and_hashtag_topics(): void
    {
        $advertiser = $this->createUser('boost-topic-owner');
        $this->actingAs($advertiser);

        $titlePost = $this->createPost($advertiser, 'Summer launch teaser', now()->subMinute(), [
            'title' => 'Summer sale announcement',
            'type' => PostType::TEXT,
        ]);
        $contentPost = $this->createPost($advertiser, 'This content mentions the weekend special offer', now()->subMinutes(2), [
            'title' => 'Weekend content',
            'type' => PostType::TEXT,
        ]);
        $topicPost = $this->createPost($advertiser, 'Marketing update #launchweek', now()->subMinutes(3), [
            'title' => 'Launch week teaser',
            'type' => PostType::GIF,
        ]);

        $ad = $advertiser->advertising()->create([
            'status' => AdStatus::DRAFT,
        ]);

        Livewire::test(AdUpsert::class, [
            'adData' => $ad,
            'upsertType' => 'create',
        ])
            ->call('setSourceType', 'post')
            ->call('browseBoostPosts', 'sale announcement')
            ->assertReturned(fn ($result) => array_column($result['posts'], 'id') === [$titlePost->id])
            ->call('browseBoostPosts', 'special offer')
            ->assertReturned(fn ($result) => array_column($result['posts'], 'id') === [$contentPost->id])
            ->call('browseBoostPosts', '#launchweek')
            ->assertReturned(fn ($result) => array_column($result['posts'], 'id') === [$topicPost->id])
            ->call('browseBoostPosts', 'no-matches')
            ->assertReturned(['posts' => [], 'hasMore' => false]);
    }

    public function test_boost_post_picker_browses_older_posts_and_loads_more(): void
    {
        $advertiser = $this->createUser('boost-picker-history-owner');
        $this->actingAs($advertiser);

        $posts = [];
        foreach(range(1, 14) as $index) {
            $posts[$index] = $this->createPost($advertiser, "Older post {$index} content", now()->subMinutes($index), [
                'title' => "Older post {$index}",
                'type' => PostType::TEXT,
            ]);
        }

        $ad = $advertiser->advertising()->create(['status' => AdStatus::DRAFT]);

        Livewire::test(AdUpsert::class, [
            'adData' => $ad,
            'upsertType' => 'create',
        ])
            ->call('setSourceType', 'post')
            ->assertDontSee('Older post 1')
            ->assertDontSee('Older post 14')
            ->assertSee('All active posts')
            ->call('browseBoostPosts', '', 'recent', 1)
            ->assertReturned(fn ($result) => array_column($result['posts'], 'id') === array_map(fn ($post) => $post->id, array_slice($posts, 0, 12))
                && $result['hasMore'])
            ->call('browseBoostPosts', '', 'recent', 2)
            ->assertReturned(fn ($result) => array_column($result['posts'], 'id') === [$posts[13]->id, $posts[14]->id]
                && ! $result['hasMore'])
            ->call('chooseBoostPost', $posts[14]->id)
            ->assertReturned(true)
            ->assertSet('formData.source_post_id', $posts[14]->id);
    }

    public function test_boost_post_picker_searches_old_posts_and_sorts_by_views(): void
    {
        $advertiser = $this->createUser('boost-picker-reach-owner');
        $this->actingAs($advertiser);

        $lowReachPost = $this->createPost($advertiser, 'Evergreen low reach content', now()->subHour(), [
            'title' => 'Evergreen low reach',
            'type' => PostType::TEXT,
            'views_count' => 2,
            'comments_count' => 1,
        ]);
        $highReachPost = $this->createPost($advertiser, 'Evergreen high reach content', now()->subHours(2), [
            'title' => 'Evergreen high reach',
            'type' => PostType::TEXT,
            'views_count' => 5000,
            'comments_count' => 120,
            'shares_count' => 80,
        ]);
        $ad = $advertiser->advertising()->create(['status' => AdStatus::DRAFT]);

        Livewire::test(AdUpsert::class, [
            'adData' => $ad,
            'upsertType' => 'create',
        ])
            ->call('setSourceType', 'post')
            ->call('browseBoostPosts', 'evergreen', 'views')
            ->assertReturned(fn ($result) => array_column($result['posts'], 'id') === [$highReachPost->id, $lowReachPost->id]
                && array_column($result['posts'], 'views') === ['5,000 views', '2 views'])
            ->call('chooseBoostPost', $highReachPost->id)
            ->assertSet('formData.source_post_id', $highReachPost->id);
    }

    public function test_boost_post_search_ignores_other_users_and_inactive_or_unsupported_posts(): void
    {
        $advertiser = $this->createUser('boost-filter-owner');
        $otherUser = $this->createUser('boost-filter-other');
        $this->actingAs($advertiser);

        $validPost = $this->createPost($advertiser, 'Matching post #summer', now(), [
            'title' => 'Matching post',
            'type' => PostType::VIDEO,
        ]);
        $this->createVideoMedia($validPost, 12);

        $otherPost = $this->createPost($otherUser, 'Other user matching post #summer', now(), [
            'title' => 'Other user matching post',
            'type' => PostType::TEXT,
        ]);

        $draftPost = $this->createPost($advertiser, 'Draft post #summer', now(), [
            'title' => 'Draft matching post',
            'type' => PostType::TEXT,
            'status' => PostStatus::DRAFT,
        ]);

        $unsupportedPost = $this->createPost($advertiser, 'Unsupported post #summer', now(), [
            'title' => 'Unsupported matching post',
            'type' => PostType::AUDIO,
        ]);

        $ad = $advertiser->advertising()->create([
            'status' => AdStatus::DRAFT,
        ]);

        Livewire::test(AdUpsert::class, [
            'adData' => $ad,
            'upsertType' => 'create',
        ])
            ->call('setSourceType', 'post')
            ->call('browseBoostPosts', 'summer')
            ->assertReturned(fn ($result) => array_column($result['posts'], 'id') === [$validPost->id]);
    }

    public function test_boost_post_picker_keeps_selection_until_a_valid_replacement_or_removal(): void
    {
        $advertiser = $this->createUser('boost-select-owner');
        $this->actingAs($advertiser);

        $post = $this->createPost($advertiser, 'Selected finance update #offers', now(), [
            'title' => 'Finance update',
            'type' => PostType::IMAGE,
        ]);
        $this->createImageMedia($post);
        $replacement = $this->createPost($advertiser, 'Replacement offer', now(), ['type' => PostType::TEXT]);
        $unavailable = $this->createPost($advertiser, 'Unavailable offer', now(), [
            'type' => PostType::TEXT,
            'status' => PostStatus::DRAFT,
        ]);

        $ad = $advertiser->advertising()->create([
            'status' => AdStatus::DRAFT,
        ]);

        Livewire::test(AdUpsert::class, [
            'adData' => $ad,
            'upsertType' => 'create',
        ])
            ->call('setSourceType', 'post')
            ->call('chooseBoostPost', $post->id)
            ->assertSet('formData.source_post_id', $post->id)
            ->assertDontSee('See all previews')
            ->assertDontSee('Full-screen Reels')
            ->assertSet('formData.cta_type', 'NO_BUTTON')
            ->assertSet('formData.cta_text', 'No Button')
            ->assertSet('formData.target_url', null)
            ->call('browseBoostPosts', 'no-matches')
            ->assertReturned(['posts' => [], 'hasMore' => false])
            ->call('chooseBoostPost', $unavailable->id)
            ->assertReturned(false)
            ->assertSet('formData.source_post_id', $post->id)
            ->assertSee('Selected post')
            ->call('chooseBoostPost', $replacement->id)
            ->assertReturned(true)
            ->assertSet('formData.source_post_id', $replacement->id)
            ->assertSee('Replacement offer')
            ->call('clearBoostPostSelection')
            ->assertSet('formData.source_post_id', null)
            ->assertSee('Select post');
    }

    public function test_boost_post_submit_rejects_invalid_source_post_id(): void
    {
        $advertiser = $this->createUser('boost-invalid-owner');
        $otherUser = $this->createUser('boost-invalid-other');
        $this->actingAs($advertiser);

        $foreignPost = $this->createPost($otherUser, 'Foreign post', now(), [
            'title' => 'Foreign title',
            'type' => PostType::TEXT,
        ]);

        $ad = $advertiser->advertising()->create([
            'status' => AdStatus::DRAFT,
        ]);

        Livewire::test(AdUpsert::class, [
            'adData' => $ad,
            'upsertType' => 'create',
        ])
            ->call('setSourceType', 'post')
            ->set('formData.source_post_id', $foreignPost->id)
            ->set('formData.cta_text', 'Learn More')
            ->set('formData.target_url', $foreignPost->url)
            ->set('formData.total_budget', 10)
            ->set('formData.price_per_view', 0.05)
            ->call('requestConfirmation')
            ->assertHasErrors(['formData.source_post_id']);
    }

    public function test_boost_post_picker_only_allows_current_users_active_supported_posts(): void
    {
        $advertiser = $this->createUser('boost-picker-owner');
        $otherUser = $this->createUser('boost-picker-other');
        $ownPost = $this->createPost($advertiser, 'Own active boostable post', now(), [
            'type' => PostType::TEXT,
        ]);
        $otherPost = $this->createPost($otherUser, 'Other user post should not appear', now(), [
            'type' => PostType::TEXT,
        ]);
        $draftPost = $this->createPost($advertiser, 'Draft post should not appear', now(), [
            'type' => PostType::TEXT,
            'status' => PostStatus::DRAFT,
        ]);
        $ad = $advertiser->advertising()->create([
            'status' => AdStatus::DRAFT,
        ]);

        $this->actingAs($advertiser);

        Livewire::test(AdUpsert::class, [
            'adData' => $ad,
            'upsertType' => 'create',
        ])
            ->call('setSourceType', 'post')
            ->call('browseBoostPosts')
            ->assertReturned(fn ($result) => array_column($result['posts'], 'id') === [$ownPost->id])
            ->call('chooseBoostPost', $otherPost->id)
            ->assertReturned(false)
            ->set('formData.source_post_id', $otherPost->id)
            ->set('formData.cta_text', 'Learn More')
            ->set('formData.target_url', $otherPost->url)
            ->set('formData.total_budget', 10)
            ->set('formData.price_per_view', 0.05)
            ->call('requestConfirmation')
            ->assertHasErrors(['formData.source_post_id']);
    }

    public function test_post_sourced_ad_is_not_served_when_source_post_is_unavailable(): void
    {
        $viewer = $this->createUser('unavailable-source-viewer');
        $advertiser = $this->createUser('unavailable-source-owner');
        $post = $this->createPost($advertiser, 'Deleted source post', now(), [
            'status' => PostStatus::DELETED,
            'type' => PostType::TEXT,
        ]);
        $this->createAd('Unavailable post ad', ['tech'], [
            'owner' => $advertiser,
            'source_type' => 'post',
            'source_post_id' => $post->id,
        ]);

        $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/ads/ad')
            ->assertOk()
            ->assertJsonPath('data', null);
    }

    public function test_ad_api_returns_post_video_media_payload(): void
    {
        $viewer = $this->createUser('post-video-ad-viewer');
        $advertiser = $this->createUser('post-video-ad-owner');
        $post = $this->createPost($advertiser, 'Watch the product demo video', now(), [
            'title' => 'Product demo',
            'type' => PostType::VIDEO,
        ]);
        $this->createVideoMedia($post, 12);
        $ad = $this->createAd('Video boost ad', ['tech'], [
            'owner' => $advertiser,
            'source_type' => 'post',
            'source_post_id' => $post->id,
            'title' => 'Product demo',
            'content' => $post->content,
            'type' => 'video',
        ]);

        $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/ads/ad')
            ->assertOk()
            ->assertJsonPath('data.id', $ad->id)
            ->assertJsonPath('data.source_type', 'post')
            ->assertJsonPath('data.source_post_id', $post->id)
            ->assertJsonPath('data.media_type', 'video')
            ->assertJsonPath('data.title', 'Product demo');
    }

    public function test_admin_approval_pauses_campaign_when_ad_funds_are_unavailable(): void
    {
        $advertiser = $this->createUser('approval-zero-owner');
        $this->createWallet($advertiser, 0);
        $ad = $this->createAd('Needs funding', ['tech'], [
            'owner' => $advertiser,
            'approval' => AdApproval::PENDING,
            'total_budget' => 25,
            'funding_metadata' => null,
        ]);
        $this->createAdMedia($ad);

        $this->withoutMiddleware()
            ->post(route('admin.ads.approve', $ad->id))
            ->assertRedirect();

        $ad->refresh();

        $this->assertSame(AdApproval::APPROVED, $ad->approval);
        $this->assertSame(AdStatus::PAUSED, $ad->status);
        $this->assertSame('insufficient_funds', $ad->pause_reason);
        $this->assertNull($ad->funding_metadata);
        $this->assertEquals(0.00, $advertiser->wallet->refresh()->balance->getAmount());
    }

    public function test_user_can_resume_unfunded_paused_campaign_after_deposit(): void
    {
        $advertiser = $this->createUser('resume-funded-owner');
        $this->createWallet($advertiser, 0);
        $ad = $this->createAd('Resume funding', ['tech'], [
            'owner' => $advertiser,
            'status' => AdStatus::PAUSED,
            'approval' => AdApproval::APPROVED,
            'total_budget' => 30,
            'pause_reason' => 'insufficient_funds',
            'funding_metadata' => null,
        ]);
        $this->createAdMedia($ad);

        $advertiser->wallet()->update(['balance' => 30]);

        $this->actingAs($advertiser)
            ->withoutMiddleware()
            ->post(route('business.ads.publish', $ad->id))
            ->assertRedirect(route('business.ads.show', $ad->id));

        $ad->refresh();

        $this->assertSame(AdStatus::PUBLISHED, $ad->status);
        $this->assertNull($ad->pause_reason);
        $this->assertEquals(0.00, (float) data_get($ad->funding_metadata, 'reward_amount'));
        $this->assertEquals(30.00, (float) data_get($ad->funding_metadata, 'cash_amount'));
        $this->assertEquals(0.00, $advertiser->wallet->refresh()->balance->getAmount());
    }

    public function test_admin_approval_allocates_reward_credit_before_cash(): void
    {
        config([
            'wallet.ads_reward.enabled' => true,
            'wallet.ads_reward.monthly_amount' => 300,
        ]);

        $advertiser = $this->createUser('approval-reward-owner');
        $advertiser->update([
            'verified' => true,
            'verified_at' => now(),
        ]);
        $this->createWallet($advertiser, 550);
        app(\App\Services\Ad\AdRewardService::class)->grantCurrentMonth($advertiser->refresh());
        $ad = $this->createAd('Reward mixed funding', ['tech'], [
            'owner' => $advertiser,
            'approval' => AdApproval::PENDING,
            'total_budget' => 400,
            'funding_metadata' => null,
        ]);
        $this->createAdMedia($ad);

        $this->withoutMiddleware()
            ->post(route('admin.ads.approve', $ad->id))
            ->assertRedirect();

        $ad->refresh();

        $this->assertSame(AdApproval::APPROVED, $ad->approval);
        $this->assertSame(AdStatus::PUBLISHED, $ad->status);
        $this->assertNull($ad->pause_reason);
        $this->assertEquals(300.00, (float) data_get($ad->funding_metadata, 'reward_amount'));
        $this->assertEquals(100.00, (float) data_get($ad->funding_metadata, 'cash_amount'));
        $this->assertEquals(450.00, $advertiser->wallet->refresh()->balance->getAmount());
        $this->assertDatabaseHas(Table::AD_REWARD_ACCOUNTS, [
            'user_id' => $advertiser->id,
            'available_amount' => 0,
        ]);
    }

    public function test_paused_campaign_is_not_served_by_ads_api(): void
    {
        $viewer = $this->createUser('paused-ad-viewer');

        $this->createAd('Paused campaign', ['tech'], [
            'status' => AdStatus::PAUSED,
            'approval' => AdApproval::APPROVED,
            'pause_reason' => 'insufficient_funds',
            'funding_metadata' => null,
        ]);

        $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/ads/ad')
            ->assertOk()
            ->assertJsonPath('data', null);
    }

    public function test_ad_delivery_charges_bid_without_overspending_and_completes(): void
    {
        $ad = $this->createAd('Capped tech campaign', ['tech'], [
            'total_budget' => 0.05,
            'price_per_view' => 0.03,
        ]);

        (new AdShowAction($ad))->execute();

        $ad->refresh();

        $this->assertEquals(0.03, (float) $ad->spent_budget);
        $this->assertSame(AdStatus::PUBLISHED, $ad->status);
        $this->assertSame(1, $ad->views_count);

        $ad->forceFill([
            'last_charge_at' => now()->subMinutes(config('ads.charge_interval') + 1),
        ])->save();

        (new AdShowAction($ad->refresh()))->execute();

        $ad->refresh();

        $this->assertEquals(0.05, (float) $ad->spent_budget);
        $this->assertSame(AdStatus::COMPLETED, $ad->status);
        $this->assertSame(2, $ad->views_count);
    }

    public function test_ad_clicks_are_tracked_and_redirect_to_target_url(): void
    {
        $viewer = $this->createUser('ad-click-viewer');
        $ad = $this->createAd('Tracked click campaign', ['tech']);

        $this->actingAs($viewer)
            ->get("/api/ads/click/{$ad->id}")
            ->assertRedirect('https://example.com');

        $this->assertDatabaseHas(Table::ADS, [
            'id' => $ad->id,
            'clicks_count' => 1,
        ]);

        $this->assertDatabaseHas(Table::AD_IMPRESSIONS, [
            'ad_id' => $ad->id,
            'fingerprint' => "user:{$viewer->id}",
            'clicks_count' => 1,
        ]);
    }

    public function test_whatsapp_cta_uses_internal_click_tracking_and_prefilled_message(): void
    {
        $viewer = $this->createUser('whatsapp-cta-viewer');
        $advertiser = $this->createUser('whatsapp-cta-owner');
        $advertiser->update(['phone' => '+8801700000000']);
        $ad = $this->createAd('WhatsApp campaign', [], [
            'owner' => $advertiser,
            'cta_type' => 'WHATSAPP_MESSAGE',
            'cta_text' => 'Chat on WhatsApp',
            'destination_type' => 'whatsapp',
            'cta_message' => 'Hello, I want to learn more.',
            'target_url' => null,
            'placement_flags' => ['feed'],
        ]);
        $this->createAdMedia($ad);

        $response = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/ads/ad?placement=feed')
            ->assertOk()
            ->assertJsonPath('data.target_url', null)
            ->assertJsonPath('data.cta_enabled', true)
            ->assertJsonPath('data.cta_text', 'Chat on WhatsApp')
            ->assertJsonPath('data.cta_icon', 'whatsapp');
        $deliveryId = $response->json('data.delivery_id');
        $this->assertSame(url("/api/ads/click/{$ad->id}?placement=feed&delivery_id={$deliveryId}"), $response->json('data.click_url'));

        $this->actingAs($viewer)
            ->get("/api/ads/click/{$ad->id}?placement=feed&delivery_id={$deliveryId}")
            ->assertRedirect('https://wa.me/8801700000000?text=Hello%2C%20I%20want%20to%20learn%20more.');
    }

    public function test_standalone_ad_engagements_persist_and_toggle(): void
    {
        $owner = $this->createUser('engagement-owner');
        $viewer = $this->createUser('engagement-viewer');
        $ad = $this->createAd('Engagement campaign', [], ['owner' => $owner]);

        $this->actingAs($viewer)
            ->postJson("/api/ads/engage/{$ad->id}", ['type' => 'like'])
            ->assertOk()
            ->assertJsonPath('data.active', true)
            ->assertJsonPath('data.counts.likes', 1);

        $this->actingAs($viewer)
            ->postJson("/api/ads/engage/{$ad->id}", ['type' => 'comment', 'content' => 'Looks useful'])
            ->assertOk()
            ->assertJsonPath('data.counts.comments', 1);

        $this->actingAs($viewer)
            ->postJson("/api/ads/engage/{$ad->id}", ['type' => 'save'])
            ->assertOk()
            ->assertJsonPath('data.active', true)
            ->assertJsonPath('data.counts.saves', 1);

        $this->actingAs($viewer)
            ->postJson("/api/ads/engage/{$ad->id}", ['type' => 'share'])
            ->assertOk()->assertJsonPath('data.active', true);

        $this->actingAs($viewer)
            ->getJson("/api/ads/engagements/{$ad->id}")
            ->assertOk()
            ->assertJsonPath('data.viewer.liked', true)
            ->assertJsonPath('data.viewer.saved', true)
            ->assertJsonCount(1, 'data.comments');

        $this->actingAs($viewer)
            ->postJson("/api/ads/engage/{$ad->id}", ['type' => 'like'])
            ->assertOk()
            ->assertJsonPath('data.active', false)
            ->assertJsonPath('data.counts.likes', 0);

        $this->assertSame(1, $ad->events()->where('event_type', 'like')->count());
        $this->assertSame(1, $ad->events()->where('event_type', 'comment')->count());
        $this->assertSame(1, $ad->events()->where('event_type', 'save')->count());
        $this->assertSame(1, $ad->events()->where('event_type', 'share')->count());
    }

    public function test_ad_resource_preserves_legacy_cta_and_click_placement(): void
    {
        $viewer = $this->createUser('ad-resource-viewer');
        $ad = $this->createAd('Legacy resource campaign', [], [
            'cta_type' => null,
            'cta_text' => 'Visit website',
            'target_url' => 'https://example.com/legacy',
            'placement_flags' => ['feed'],
        ]);
        $this->createAdMedia($ad);

        $response = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/ads/ad?placement=feed')
            ->assertOk()
            ->assertJsonPath('data.cta_type', 'VISIT_WEBSITE');
        $deliveryId = $response->json('data.delivery_id');
        $this->assertSame(url("/api/ads/click/{$ad->id}?placement=feed&delivery_id={$deliveryId}"), $response->json('data.click_url'));
    }

    public function test_unused_ad_budget_is_refunded_when_campaign_is_deleted(): void
    {
        $advertiser = $this->createUser('refund-campaign-owner');
        $this->createWallet($advertiser, 0);
        $ad = $this->createAd('Refundable campaign', ['tech'], [
            'owner' => $advertiser,
            'total_budget' => 10,
            'spent_budget' => 3,
        ]);

        (new DeleteAdAction($ad))->execute();

        $advertiser->wallet->refresh();

        $this->assertDatabaseMissing(Table::ADS, [
            'id' => $ad->id,
        ]);

        $this->assertEquals(7.00, $advertiser->wallet->balance->getAmount());

        $this->assertDatabaseHas(Table::WALLET_TRANSACTIONS, [
            'wallet_id' => $advertiser->wallet->id,
            'amount' => 7,
            'transaction_type' => TransactionType::REFUND->value,
            'direction' => TransactionDirection::INCOMING->value,
            'status' => TransactionStatus::COMPLETED->value,
        ]);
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

    private function createVideoMedia(Post $post, int $durationSeconds): Media
    {
        return $post->media()->create([
            'source_path' => "posts/videos/{$post->id}.mp4",
            'thumbnail_path' => "posts/video_thumbnails/{$post->id}.jpg",
            'type' => MediaType::VIDEO,
            'status' => MediaStatus::PROCESSED,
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
                'is_portrait' => false,
            ],
        ]);
    }

    private function createImageMedia(Post $post): Media
    {
        return $post->media()->create([
            'source_path' => "posts/images/{$post->id}.jpg",
            'type' => MediaType::IMAGE,
            'status' => MediaStatus::PROCESSED,
            'disk' => 'public',
            'extension' => 'jpg',
            'visibility' => MediaVisibility::VISIBLE,
            'mime' => 'image/jpeg',
            'size' => '100',
            'metadata' => [],
        ]);
    }

    private function createAd(string $title, array $targetTopics, array $overrides = []): Ad
    {
        $owner = $overrides['owner'] ?? $this->createUser(strtolower(str_replace(' ', '-', $title)) . '-owner');
        unset($overrides['owner']);

        return Ad::query()->create(array_merge([
            'user_id' => $owner->id,
            'title' => $title,
            'content' => "{$title} content for testing targeted delivery.",
            'cta_text' => 'Open',
            'status' => AdStatus::PUBLISHED,
            'type' => 'image',
            'total_budget' => 100,
            'spent_budget' => 0,
            'price_per_view' => 0.01,
            'target_url' => 'https://example.com',
            'target_topics' => $targetTopics,
            'approval' => AdApproval::APPROVED,
            'views_count' => 0,
            'clicks_count' => 0,
        ], $overrides));
    }

    private function createWallet(User $user, float $balance): void
    {
        $user->wallet()->create([
            'wallet_number' => 'ZLR-TEST-' . strtoupper($user->username),
            'balance' => $balance,
            'currency' => config('app.default_currency') ?: 'USD',
        ]);
    }

    private function createAdMedia(Ad $ad): Media
    {
        return $ad->media()->create([
            'source_path' => "ads/creatives/{$ad->id}.jpg",
            'type' => MediaType::IMAGE,
            'status' => MediaStatus::PROCESSED,
            'disk' => 'public',
            'extension' => 'jpg',
            'mime' => 'image/jpeg',
            'size' => '100',
            'metadata' => [],
        ]);
    }
}
