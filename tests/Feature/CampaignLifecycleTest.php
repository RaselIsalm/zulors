<?php

namespace Tests\Feature;

use App\Enums\Ad\AdApproval;
use App\Enums\Ad\AdStatus;
use App\Livewire\Business\Ads\Upsert;
use App\Models\Ad;
use App\Models\AdDelivery;
use App\Models\AdEvent;
use App\Models\Product;
use App\Services\Ad\AdDestinationResolver;
use App\Services\Ad\AdDeliveryService;
use App\Services\Ad\CampaignExperiments;
use App\Services\Ad\TargetedAdService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AdBuilderFixtures;
use Tests\TestCase;

class CampaignLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_draft_search_delete_restore_and_owner_boundary(): void
    {
        $owner = AdBuilderFixtures::createUser('campaign-lifecycle-owner');
        $other = AdBuilderFixtures::createUser('campaign-lifecycle-other');
        $draft = $owner->advertising()->create(['status' => AdStatus::DRAFT, 'campaign_name' => 'Lifecycle draft']);
        $foreign = $other->advertising()->create(['status' => AdStatus::DRAFT]);
        $this->actingAs($owner);

        $this->get(route('business.ads.index', ['q' => '#'.$draft->id]))->assertOk()->assertSee('Lifecycle draft');
        $generated = $owner->advertising()->create(['status' => AdStatus::DRAFT, 'objective' => 'awareness']);
        $this->get(route('business.ads.index', ['q' => $generated->campaign_label]))
            ->assertOk()->assertSee('#'.$generated->id)->assertDontSee('Lifecycle draft');
        $this->postJson(route('business.ads.destroy', $foreign))->assertNotFound();
        $this->postJson(route('business.ads.destroy', $draft))->assertOk();
        $this->get(route('business.ads.edit', $draft))->assertNotFound();
        $this->get(route('business.ads.index', ['type' => 'draft']))->assertOk()->assertDontSee('Lifecycle draft');
        $this->get(route('business.ads.index', ['type' => 'deleted']))->assertOk()->assertSee('Lifecycle draft');
        $this->postJson(route('business.ads.drafts.restore', $draft))->assertOk();
        $this->assertNull($draft->fresh()->draft_deleted_at);
    }

    public function test_archiving_stops_delivery_and_restores_as_paused(): void
    {
        $owner = AdBuilderFixtures::createUser('campaign-archive-owner');
        $ad = $owner->advertising()->create([
            'status' => AdStatus::PUBLISHED, 'approval' => AdApproval::APPROVED, 'campaign_name' => 'Archive campaign',
            'total_budget' => 20, 'placement_flags' => ['feed'],
        ]);
        $this->actingAs($owner)->postJson(route('business.ads.archive', $ad))->assertOk();
        $this->assertFalse(Ad::published()->whereKey($ad)->exists());
        $this->get(route('business.ads.index', ['type' => 'archived']))->assertOk()->assertSee('Archive campaign');
        $this->get(route('business.ads.show', $ad))->assertOk()->assertSee('Archived');
        $this->postJson(route('business.ads.archive.restore', $ad))->assertOk();
        $this->assertNull($ad->fresh()->archived_at);
        $this->assertSame(AdStatus::PAUSED, $ad->fresh()->status);
    }

    public function test_product_campaign_cannot_serve_after_stock_runs_out(): void
    {
        config(['ads.campaign_product_ads' => true]);
        $owner = AdBuilderFixtures::createUser('campaign-product-owner');
        $product = Product::create(['user_id' => $owner->id, 'status' => 'active', 'approval' => 'approved',
            'stock_quantity' => 2, 'title' => 'Local listing', 'currency' => 'USD']);
        $media = $product->media()->create(['type' => 'image', 'status' => 'processed', 'disk' => 'public', 'source_path' => 'product.jpg']);
        $ad = $owner->advertising()->create([
            'status' => AdStatus::PUBLISHED, 'approval' => AdApproval::APPROVED, 'total_budget' => 20,
            'promoted_product_id' => $product->id, 'promoted_media_id' => $media->id, 'placement_flags' => ['feed'],
        ]);

        $this->assertTrue($ad->isSourceAvailableForPlacement('feed'));
        $this->assertFalse($ad->isSourceAvailableForPlacement('reels'));
        $this->assertSame($product->url, app(AdDestinationResolver::class)->resolve($ad));
        $draftBuilder = Livewire::actingAs($owner)->test(Upsert::class, ['manual' => true, 'upsertType' => 'create'])
            ->call('chooseProduct', $product->id)->assertSet('formData.product_id', $product->id);
        $draftBuilder->set('formData.total_budget', '20.00')->set('formData.price_per_view', '0.05')
            ->call('prepareReview')->assertHasNoErrors()->assertSet('confirming', true)
            ->call('confirmSave')->assertHasNoErrors();
        $this->assertSame(2, $owner->advertising()->where('promoted_product_id', $product->id)->count());
        $product->update(['stock_quantity' => 0]);
        $this->assertFalse($ad->fresh()->isSourceAvailable());
        $this->assertNull(app(AdDestinationResolver::class)->resolve($ad->fresh()));
        $product->update(['stock_quantity' => 10]);
        $this->assertSame(AdStatus::PAUSED, $ad->fresh()->status);
    }

    public function test_stories_eligibility_and_ranking_v2_respect_frequency_caps(): void
    {
        config(['ads.campaign_story_ads' => true, 'ads.campaign_ranking_v2' => true,
            'ads.campaign_ranking_v2_percent' => 100,
            'ads.personalization.ranking_enabled' => true, 'ads.personalization.holdout_percent' => 0]);
        $owner = AdBuilderFixtures::createUser('campaign-story-owner');
        $viewer = AdBuilderFixtures::createUser('campaign-story-viewer');
        $ad = $owner->advertising()->create([
            'status' => AdStatus::PUBLISHED, 'approval' => AdApproval::APPROVED, 'type' => 'image',
            'total_budget' => 20, 'placement_flags' => ['stories'], 'objective' => 'awareness',
        ]);
        $ad->media()->create(['type' => 'image', 'status' => 'processed', 'disk' => 'public', 'source_path' => 'story.jpg',
            'metadata' => ['dimensions' => ['width' => 900, 'height' => 1600]]]);
        $request = Request::create('/api/ads/ad', 'GET', ['placement' => 'stories']);
        $request->setUserResolver(fn () => $viewer);
        $ranking = app(TargetedAdService::class);
        $this->assertSame($ad->id, $ranking->selectForRequest($request)?->id);
        $late = app(AdDeliveryService::class)->create($ad, $request);
        for ($index = 0; $index < 2; $index++) {
            AdDelivery::query()->create([
                'delivery_id' => Str::uuid(), 'ad_id' => $ad->id, 'user_id' => $viewer->id,
                'viewer_key' => $ranking->fingerprint($request, $viewer), 'placement' => 'feed',
                'served_at' => now()->subMinutes(2), 'viewable_at' => now()->subMinute(),
            ]);
        }
        $this->assertNull($ranking->selectForRequest($request));
        $this->actingAs($viewer)->withoutMiddleware()->postJson('/api/ads/deliveries/'.$late->delivery_id.'/viewable', [
            'visible_ratio' => 0.6, 'visible_seconds' => 2,
        ])->assertConflict();
        $this->assertNull($late->fresh()->viewable_at);
        config(['ads.campaign_story_ads' => false]);
        $this->getJson('/api/ads/ad?placement=stories')->assertOk()->assertJsonPath('data', null);
    }

    public function test_marketplace_landing_visit_is_verified_and_counted_once(): void
    {
        config(['ads.campaign_product_ads' => true]);
        $owner = AdBuilderFixtures::createUser('campaign-market-owner');
        $viewer = AdBuilderFixtures::createUser('campaign-market-viewer');
        $product = Product::create(['user_id' => $owner->id, 'status' => 'active', 'approval' => 'approved',
            'stock_quantity' => 2, 'title' => 'Attributed listing', 'currency' => 'USD']);
        $ad = $owner->advertising()->create(['promoted_product_id' => $product->id]);
        $delivery = AdDelivery::query()->create([
            'delivery_id' => (string) Str::uuid(), 'ad_id' => $ad->id, 'user_id' => $viewer->id,
            'viewer_key' => str_repeat('a', 64), 'placement' => 'feed',
            'served_at' => now()->subMinutes(2), 'cta_clicked_at' => now()->subMinute(),
        ]);
        $url = "/api/marketplace/products/{$product->hash_id}?ad_delivery={$delivery->delivery_id}";
        $this->actingAs($owner, 'sanctum')->getJson($url)->assertOk();
        $this->assertSame(0, AdEvent::where('event_type', 'landing_visit')->count());
        $this->actingAs($viewer, 'sanctum')->getJson($url)->assertOk();
        $this->getJson($url)->assertOk();
        $this->assertSame(1, AdEvent::where('event_type', 'landing_visit')->count());
    }

    public function test_engagement_retries_keep_the_requested_state(): void
    {
        $owner = AdBuilderFixtures::createUser('campaign-engagement-owner');
        $viewer = AdBuilderFixtures::createUser('campaign-engagement-viewer');
        $ad = $owner->advertising()->create(['status' => AdStatus::PUBLISHED, 'approval' => AdApproval::APPROVED]);
        $url = "/api/ads/engage/{$ad->id}";
        $this->actingAs($viewer, 'sanctum');
        for ($index = 0; $index < 2; $index++) {
            $this->postJson($url, ['type' => 'like', 'active' => true])->assertOk()
                ->assertJsonPath('data.active', true)->assertJsonPath('data.counts.likes', 1);
        }
        $this->assertSame(1, $ad->events()->where('event_type', 'like')->count());
        for ($index = 0; $index < 2; $index++) {
            $this->postJson($url, ['type' => 'like', 'active' => false])->assertOk()
                ->assertJsonPath('data.active', false)->assertJsonPath('data.counts.likes', 0);
        }
    }

    public function test_advanced_campaign_experiments_keep_stable_arms_and_require_review(): void
    {
        config(['ads.campaign_advanced' => true]);
        $owner = AdBuilderFixtures::createUser('campaign-experiment-owner');
        $outsider = AdBuilderFixtures::createUser('campaign-experiment-other');
        $ad = $owner->advertising()->create([
            'status' => AdStatus::PUBLISHED, 'approval' => AdApproval::APPROVED,
            'total_budget' => 30, 'placement_flags' => ['feed'], 'source_type' => 'creative',
        ]);
        $this->actingAs($outsider)->get(route('business.ads.advanced', $ad))->assertNotFound();
        $this->actingAs($owner)->get(route('business.ads.advanced', $ad))->assertOk();
        $set = $ad->adSets()->where('is_default', true)->firstOrFail();
        $this->post(route('business.ads.advanced.variant.store', [$ad, $set]), [
            'headline' => 'Variant headline', 'caption' => 'Variant text',
        ])->assertRedirect();
        $variant = $set->variants()->firstOrFail();
        $experiments = app(CampaignExperiments::class);
        $this->postJson(route('business.ads.advanced.experiment', [$ad, $variant]), ['action' => 'start'])->assertConflict();
        $variant->update(['state' => 'approved']);
        $this->post(route('business.ads.advanced.experiment', [$ad, $variant]), ['action' => 'start'])->assertRedirect();
        $request = Request::create('/api/ads/ad', 'GET', ['placement' => 'feed']);
        $first = $experiments->assignment($ad, 'feed', 'viewer-key', $request);
        $this->assertSame($variant->id, $first['campaign_variant_id']);
        $this->assertContains($first['experiment_arm'], ['A', 'B']);
        $this->assertSame($first, $experiments->assignment($ad, 'feed', 'viewer-key', $request));
        $targeting = app(TargetedAdService::class);
        for ($index = 0; $index < 100; $index++) {
            $request->headers->set('X-Client-Session', 'experiment-browser-'.$index);
            $assignment = $experiments->assignment($ad, 'feed', $targeting->fingerprint($request, null), $request);
            if ($assignment['experiment_arm'] === 'B') break;
        }
        $delivery = app(AdDeliveryService::class)->attach($ad, $request);
        $this->assertSame('B', $delivery->experiment_arm);
        $this->assertSame($delivery->delivery_id, $ad->delivery_id);
        $this->assertSame('Variant headline', $ad->getRelation('deliveryVariant')->headline);
        $this->assertNull($experiments->result([]));
        $this->post(route('business.ads.advanced.experiment', [$ad, $variant]), ['action' => 'stop'])->assertRedirect();
        $this->assertNull($experiments->assignment($ad, 'feed', 'viewer-key', $request)['campaign_variant_id']);
    }
}
