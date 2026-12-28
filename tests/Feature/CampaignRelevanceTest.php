<?php

namespace Tests\Feature;

use App\Enums\Ad\AdApproval;
use App\Enums\Ad\AdStatus;
use App\Models\Ad;
use App\Models\AdDelivery;
use App\Models\Block;
use App\Models\Post;
use App\Models\User;
use App\Services\Ad\AdDeliveryService;
use App\Services\Ad\AdRewardService;
use App\Services\Ad\AdRelevanceSignals;
use App\Services\Ad\BangladeshAdBudget;
use App\Services\Ad\CampaignRelevanceRanker;
use App\Services\Ad\FixedViewCampaignBudget;
use App\Services\Ad\TargetedAdService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Support\AdBuilderFixtures;
use Tests\TestCase;

class CampaignRelevanceTest extends TestCase
{
    public function test_feed_policy_legacy_selection_respects_cross_placement_served_cooldown(): void
    {
        config(['feed.enabled' => true, 'feed.ad_selection_budget_ms' => 5000, 'ads.campaign_relevance_mode' => 'off']);
        $viewer = $this->viewer();
        $ad = $this->campaign('Policy cooldown campaign');
        $selector = app(TargetedAdService::class);
        $request = $this->slot($viewer, 'feed');
        $winner = $selector->selectForRequest($request);
        $this->assertSame($ad->id, $winner?->id);
        $this->assertNotNull(app(AdDeliveryService::class)->attach($winner, $request));
        $this->assertNull($selector->selectForRequest($this->slot($viewer, 'reels')));
        $this->assertNull(app(AdDeliveryService::class)->attach($winner, $this->slot($viewer, 'reels')));
        $this->travel(31)->minutes();
        $this->assertSame($ad->id, $selector->selectForRequest($this->slot($viewer, 'reels'))?->id);
    }

    public function test_feed_policy_deadline_drops_the_ad_without_creating_delivery(): void
    {
        config(['feed.enabled' => true, 'feed.ad_selection_budget_ms' => 0]);
        $viewer = $this->viewer();
        $this->campaign('Policy deadline campaign');
        $this->assertNull(app(TargetedAdService::class)->selectForRequest($this->slot($viewer, 'feed')));
        $this->assertDatabaseCount('ad_deliveries', 0);
    }
    use RefreshDatabase;

    public function test_committed_public_search_uses_topics_and_reset_rejects_old_activity(): void
    {
        config(['ads.campaign_relevance_signals' => true]);
        $viewer = $this->viewer();
        $this->actingAs($viewer)->withoutMiddleware();
        $this->postJson('/api/explore/posts', ['filter' => ['query' => 'ফ্যাশন', 'page' => 2]])->assertOk();
        $this->postJson('/api/explore/search-intent', ['query' => '@fashion'])->assertNoContent();
        $this->postJson('/api/explore/search-intent', ['query' => 'hosting চিকিৎসা'])->assertNoContent();
        $this->assertDatabaseCount('ad_relevance_signals', 0);
        $this->postJson('/api/explore/search-intent', ['query' => 'সস্তা cPanel hosting'])->assertNoContent();
        $this->postJson('/api/explore/search-intent', ['query' => 'ওয়েব হোস্টিং'])->assertNoContent();
        $this->assertDatabaseCount('ad_relevance_signals', 1);
        $this->assertDatabaseHas('ad_relevance_signals', ['topic' => 'web hosting', 'weight' => 8, 'action' => 'search']);

        $post = Post::withoutEvents(fn () => Post::create([
            'user_id' => AdBuilderFixtures::createUser('relevance-post-author')->id,
            'status' => 'active', 'type' => 'text', 'content' => 'web hosting',
        ]));
        $signals = app(AdRelevanceSignals::class);
        $signals->post($viewer, $post, 'view');
        $signals->post($viewer, $post, 'view', meaningfulWatch: true);
        $signals->post($viewer, $post, 'reaction');
        $signals->post($viewer, $post, 'reaction', undo: true);
        $this->assertDatabaseMissing('ad_relevance_signals', ['action' => 'reaction']);
        $this->assertDatabaseHas('ad_relevance_signals', ['action' => 'view', 'weight' => 2]);

        $this->travel(1)->day();
        $this->assertEqualsWithDelta(4, $signals->profile($viewer)['search']['web hosting'], 0.01);
        $old = now();
        $this->travel(1)->seconds();
        $this->deleteJson('/api/settings/ad-interests')->assertOk();
        $signals->post($viewer, $post, 'share', at: $old);
        $this->assertDatabaseCount('ad_relevance_signals', 0);
        $this->patchJson('/api/settings/ad-personalization', ['personalized_ads' => false])->assertOk();
        $this->postJson('/api/explore/search-intent', ['query' => 'website hosting'])->assertNoContent();
        $this->assertSame(['search' => [], 'interest' => []], $signals->profile($viewer));
    }

    public function test_pilot_search_changes_winner_and_enforces_audience_and_cross_placement_cooldown(): void
    {
        config([
            'ads.campaign_relevance_signals' => true,
            'ads.campaign_relevance_mode' => 'pilot',
        ]);
        $viewer = $this->viewer();
        config(['ads.campaign_ranking_pilot_users' => [$viewer->id]]);
        $fashion = $this->campaign('Fashion sale');
        $hosting = $this->campaign('Web hosting sale', ['country' => 'BD']);
        $selector = app(TargetedAdService::class);
        $this->assertSame($fashion->id, $selector->selectForRequest($this->slot($viewer, 'feed'))->id);
        app(AdRelevanceSignals::class)->search($viewer, 'cpanel hosting');
        $this->assertSame($fashion->id, $selector->selectForRequest($this->slot($viewer, 'feed', 'US'))->id);

        $feed = $this->slot($viewer, 'feed', 'BD');
        $winner = $selector->selectForRequest($feed);
        $this->assertSame($hosting->id, $winner->id);
        $this->assertSame(CampaignRelevanceRanker::VERSION, $winner->selection_model_version);
        $delivery = app(AdDeliveryService::class)->attach($winner, $feed);
        $this->assertNotNull($delivery);
        $this->assertSame($fashion->id, $selector->selectForRequest($this->slot($viewer, 'reels', 'BD'))->id);
        $this->assertNull(app(AdDeliveryService::class)->attach($winner, $this->slot($viewer, 'reels', 'BD')));

        DB::table('ad_viewer_suppressions')->insert(['ad_id' => $hosting->id, 'user_id' => $viewer->id]);
        AdDelivery::whereKey($delivery->id)->delete();
        $this->assertSame($fashion->id, $selector->selectForRequest($this->slot($viewer, 'feed', 'BD'))->id);
        Block::create(['blocker_id' => $fashion->user_id, 'blocked_id' => $viewer->id]);
        $this->assertNull($selector->selectForRequest($this->slot($viewer, 'feed', 'BD')));
    }

    public function test_shadow_keeps_delivery_and_pilot_qualified_view_can_only_charge_once(): void
    {
        $this->travelTo(now()->startOfDay()->addHours(12));
        $viewer = $this->viewer();
        config([
            'ads.campaign_relevance_mode' => 'shadow',
            'ads.campaign_relevance_signals' => true,
            'ads.campaign_delivery_diagnostics' => true,
            'ads.campaign_ranking_pilot_users' => [$viewer->id],
            'ads.campaign_fixed_view_enabled' => true,
        ]);
        $ad = $this->campaign('Web hosting');
        $ad->user->wallet()->create(['wallet_number' => 'RELEVANCE-BILLING', 'balance' => 10, 'currency' => 'USD']);
        $ad->update([
            'approval' => AdApproval::PENDING,
            'billing_policy_version' => FixedViewCampaignBudget::VERSION,
            'daily_budget' => 4,
        ]);
        app(AdRewardService::class)->activate($ad, approve: true);
        $selector = app(TargetedAdService::class);
        $request = $this->slot($viewer, 'feed', 'BD');
        $this->assertNotSame(CampaignRelevanceRanker::VERSION, $selector->selectForRequest($request)->selection_model_version);
        $this->assertDatabaseCount('ad_deliveries', 0);

        config(['ads.campaign_relevance_mode' => 'pilot']);
        $winner = $selector->selectForRequest($request);
        $this->assertSame(CampaignRelevanceRanker::VERSION, $winner->selection_model_version);
        $service = app(AdDeliveryService::class);
        $delivery = $service->attach($winner, $request);
        $this->assertSame('pilot', $delivery->relevance_arm);
        $this->assertEquals(0, $ad->refresh()->spent_budget);

        $this->travel(2)->seconds();
        $request->merge(['visible_seconds' => 1.2, 'visible_ratio' => .75]);
        $this->assertEquals(1, $service->markViewable($delivery, $request)->charged_cents);
        $this->assertEquals(1, $service->markViewable($delivery, $request)->charged_cents);
        $this->assertEquals(.01, $ad->refresh()->spent_budget);
        $this->assertDatabaseCount('ad_charge_receipts', 1);
        $this->artisan('ads:audit-fixed-view-spend')->assertSuccessful();
        $this->artisan('ads:report-relevance')->assertSuccessful();
    }

    public function test_pilot_delivers_a_funded_bangladesh_campaign_in_sidebar(): void
    {
        $viewer = $this->viewer();
        config([
            'ads.campaign_relevance_mode' => 'pilot',
            'ads.campaign_ranking_pilot_users' => [$viewer->id],
            'ads.bangladesh.delivery_enabled' => true,
        ]);
        $ad = $this->campaign('Bangladesh business', ['country' => 'BD']);
        $ad->user->wallet()->create(['wallet_number' => 'RELEVANCE-BD', 'balance' => 10, 'currency' => 'USD']);
        $ad->update([
            'approval' => AdApproval::PENDING, 'billing_policy_version' => BangladeshAdBudget::VERSION,
            'country_code' => 'BD', 'placement_flags' => ['sidebar'], 'daily_budget' => 10, 'duration_days' => 1,
        ]);
        app(BangladeshAdBudget::class)->activate($ad, approve: true);

        $selector = app(TargetedAdService::class);
        $this->assertNull($selector->selectForRequest($this->slot($viewer, 'sidebar', 'US')));
        $request = $this->slot($viewer, 'sidebar', 'BD');
        $winner = $selector->selectForRequest($request);
        $this->assertSame($ad->id, $winner?->id);
        $this->assertNotNull(app(AdDeliveryService::class)->attach($winner, $request));
    }

    private function viewer(): User
    {
        for ($index = 0; $index < 100; $index++) {
            $viewer = AdBuilderFixtures::createUser('relevance-viewer-'.$index);
            if (CampaignRelevanceRanker::bucket('ad-relevance:'.$viewer->id) >= 10) continue;
            $viewer->update(['birth_year' => 1990, 'birth_month' => 1, 'birth_day' => 1]);
            $viewer->adPreference()->create(['personalized_ads' => true, 'consented_at' => now()->subDay()]);
            $at = now()->startOfMinute();
            while (collect(['feed', 'reels'])->contains(fn ($placement) =>
                CampaignRelevanceRanker::bucket('user:'.$viewer->id.'|'.$placement.'|'.$at->format('Y-m-d-H-i')) < 10)) {
                $at->addMinute();
            }
            $this->travelTo($at);
            return $viewer;
        }
        $this->fail('Could not create a viewer in the relevance pilot.');
    }

    private function campaign(string $title, array $audience = []): Ad
    {
        $owner = AdBuilderFixtures::createUser(str_replace(' ', '-', strtolower($title)));
        $ad = $owner->advertising()->create([
            'title' => $title, 'content' => $title, 'type' => 'image', 'source_type' => 'creative',
            'status' => AdStatus::PUBLISHED, 'approval' => AdApproval::APPROVED,
            'total_budget' => 10, 'price_per_view' => 0.01, 'objective' => 'awareness',
            'placement_flags' => ['feed', 'reels'], 'campaign_audience' => $audience,
        ]);
        $ad->media()->create([
            'source_path' => 'ads/photo.jpg', 'type' => 'image', 'status' => 'processed',
            'disk' => 'public', 'mime' => 'image/jpeg', 'extension' => 'jpg', 'size' => 10,
        ]);
        return $ad;
    }

    private function slot(User $viewer, string $placement, ?string $country = null): Request
    {
        $request = Request::create('/api/ads/ad', 'GET', ['placement' => $placement]);
        $request->setUserResolver(fn () => $viewer);
        if ($country) $request->server->set('ZULORS_TRUSTED_COUNTRY', $country);
        return $request;
    }
}
