<?php

namespace Tests\Feature;

use App\Enums\Ad\AdApproval;
use App\Enums\Ad\AdStatus;
use App\Enums\Ad\CampaignStatus;
use App\Enums\User\UserRole;
use App\Livewire\Business\Ads\Upsert;
use App\Models\Ad;
use App\Models\AdDelivery;
use App\Models\AdEvent;
use App\Models\Product;
use App\Services\Ad\AdDestinationResolver;
use App\Services\Ad\AdDeliveryService;
use App\Services\Ad\CampaignExperiments;
use App\Services\Ad\CampaignLifecycle;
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

    public function test_admin_queue_and_advertiser_tabs_follow_one_status_and_allocate_once(): void
    {
        $owner = AdBuilderFixtures::createUser('status-advertiser');
        $admin = AdBuilderFixtures::createUser('status-admin');
        $admin->update(['role' => UserRole::ADMIN, 'theme' => 'light']);
        $wallet = $owner->wallet()->create(['wallet_number' => 'STATUS-QA', 'balance' => 25, 'currency' => 'USD']);
        $campaign = $owner->advertising()->create([
            'campaign_name' => 'Lifecycle review example', 'status' => AdStatus::PUBLISHED, 'approval' => AdApproval::PENDING,
            'source_type' => 'creative', 'total_budget' => 10, 'start_at' => now()->addHour(), 'placement_flags' => ['feed'],
        ]);
        $campaign->media()->create(['type' => 'image', 'status' => 'processed', 'disk' => 'public', 'source_path' => 'qa.jpg']);

        $this->actingAs($owner)->get(route('business.ads.index', ['type' => 'in_review']))
            ->assertOk()->assertSee('Lifecycle review example');
        $this->get(route('business.ads.edit', $campaign))->assertRedirect(route('business.ads.show', $campaign));
        $this->actingAs($admin)->getJson(route('admin.ads.pending'))->assertJsonPath('count', 1);
        $this->get(route('admin.ads.index', ['type' => 'in_review', 'search' => '#'.$campaign->id]))
            ->assertOk()->assertSee('data-theme="light"', false)
            ->assertSee('data-campaign-pending-count', false)
            ->assertSee('Lifecycle review example')
            ->assertSee('bg-bg-pr text-lab-pr', false)
            ->assertSee('text-lab-sc', false)
            ->assertSee('text-brand-900 underline', false);
        $admin->update(['theme' => 'dark']);
        $this->get(route('admin.ads.index', ['type' => 'in_review', 'search' => '#'.$campaign->id]))
            ->assertOk()->assertSee('data-theme="dark"', false)
            ->assertSee('data-campaign-pending-count', false)
            ->assertSee('Lifecycle review example')
            ->assertSee('bg-bg-pr text-lab-pr', false)
            ->assertSee('text-lab-sc', false)
            ->assertSee('text-brand-900 underline', false);
        $this->get(route('admin.ads.show', $campaign))->assertOk()->assertSee('Request changes');
        $this->post(route('admin.ads.approve', $campaign))->assertRedirect();
        $this->postJson(route('admin.ads.approve', $campaign))->assertConflict();
        $this->getJson(route('admin.ads.pending'))->assertJsonPath('count', 0);
        $this->assertSame(CampaignStatus::SCHEDULED, $campaign->refresh()->campaign_status);
        $this->assertEquals($admin->id, $campaign->approved_by);
        $this->assertEquals(15, $wallet->refresh()->balance->getAmount());
        $this->assertSame(1, $owner->notifications()->count());

        $this->travel(2)->hours();
        app(CampaignLifecycle::class)->reconcile();
        $this->actingAs($owner)->get(route('business.ads.index', ['type' => 'active']))
            ->assertOk()->assertSee('Lifecycle review example');
        $oldVersion = $campaign->refresh()->approvedCreativeVersion();
        $this->actingAs($admin)->post(route('admin.ads.control', $campaign), ['action' => 'pause'])->assertRedirect();
        $this->actingAs($owner)->postJson(route('business.ads.publish', $campaign))->assertForbidden();
        $this->actingAs($admin)->post(route('admin.ads.control', $campaign), ['action' => 'resume'])->assertRedirect();
        $this->assertSame(CampaignStatus::ACTIVE, $campaign->refresh()->campaign_status);
        $this->assertNotSame($oldVersion, $campaign->approvedCreativeVersion());

        $this->actingAs($owner)->postJson(route('business.ads.archive', $campaign))->assertOk();
        $this->postJson(route('business.ads.archive', $campaign))->assertOk();
        $this->assertEquals(25, $wallet->refresh()->balance->getAmount());
        $this->postJson(route('business.ads.archive.restore', $campaign))->assertOk();
        $this->post(route('business.ads.publish', $campaign))->assertRedirect();
        $this->assertSame(CampaignStatus::ACTIVE, $campaign->refresh()->campaign_status);
        $this->assertEquals(15, $wallet->refresh()->balance->getAmount());
    }

    public function test_approved_campaign_edit_route_renders_the_revision_editor_and_starts_a_working_copy(): void
    {
        $owner = AdBuilderFixtures::createUser('campaign-revision-editor');
        $campaign = $owner->advertising()->create([
            'campaign_name' => 'Editable approved campaign',
            'status' => AdStatus::PUBLISHED,
            'approval' => AdApproval::APPROVED,
            'total_budget' => 10,
        ]);
        $this->actingAs($owner);

        $this->get(route('business.ads.edit', $campaign))
            ->assertOk()->assertSee('Edit campaign')
            ->assertSeeHtml('data-business-refresh-region')
            ->assertDontSeeHtml('data-business-editor-shell');

        $fragment = $this->get(route('business.ads.edit', $campaign), ['X-Business-Shell' => '1'])
            ->assertOk()->assertSee('Edit campaign')
            ->assertSeeHtml('data-business-editor-shell')
            ->assertSeeHtml('data-business-refresh-region');
        $this->assertContains('X-Business-Shell', $fragment->baseResponse->getVary());

        $startRevision = $this->post(route('business.ads.revisions.start', $campaign));
        $draft = Ad::query()->where('user_id', $owner->id)->where('status', AdStatus::DRAFT)->firstOrFail();
        $startRevision->assertRedirect(route('business.ads.edit', $draft));
        $this->get(route('business.ads.edit', $draft))->assertOk()->assertSeeHtml('data-ad-builder');
    }

    public function test_campaign_review_actions_record_the_selected_decision_and_reject_stale_submissions(): void
    {
        $owner = AdBuilderFixtures::createUser('campaign-decision-owner');
        $admin = AdBuilderFixtures::createUser('campaign-decision-admin');
        $admin->update(['role' => UserRole::ADMIN]);
        $this->actingAs($admin);

        $changesCampaign = $owner->advertising()->create([
            'campaign_name' => 'Campaign needing a revision',
            'status' => AdStatus::PUBLISHED,
            'approval' => AdApproval::PENDING,
            'total_budget' => 20,
        ]);
        $changesVersion = $changesCampaign->reviewSubmissionVersion();
        $reason = 'Please correct the destination before approval.';

        $this->post(route('admin.ads.reject', $changesCampaign), [
            'decision' => 'changes_requested',
            'reason' => $reason,
            'version' => $changesVersion,
        ])->assertRedirect()->assertSessionHas('flashMessage', fn (array $flash) =>
            $flash['content'] === __('admin/flash.ad.changes_requested_success'));

        $this->assertSame(AdApproval::REJECTED, $changesCampaign->fresh()->approval);
        $this->assertSame(CampaignStatus::NEEDS_ATTENTION, $changesCampaign->fresh()->campaign_status);
        $this->assertSame($reason, $changesCampaign->fresh()->rejection_reason);
        $this->assertDatabaseHas('ad_campaign_activity', [
            'ad_id' => $changesCampaign->id,
            'action' => 'changes_requested',
            'reason' => $reason,
        ]);
        $this->assertSame(1, $owner->notifications()->count());

        $rejectedCampaign = $owner->advertising()->create([
            'campaign_name' => 'Rejected campaign',
            'status' => AdStatus::PUBLISHED,
            'approval' => AdApproval::PENDING,
            'total_budget' => 20,
        ]);
        $rejectedVersion = $rejectedCampaign->reviewSubmissionVersion();
        $this->post(route('admin.ads.reject', $rejectedCampaign), [
            'decision' => 'rejected',
            'reason' => 'This campaign violates the ad policy.',
            'version' => $rejectedVersion,
        ])->assertRedirect()->assertSessionHas('flashMessage', fn (array $flash) =>
            $flash['content'] === __('admin/flash.ad.reject_success'));

        $this->assertDatabaseHas('ad_campaign_activity', [
            'ad_id' => $rejectedCampaign->id,
            'action' => 'rejected',
            'reason' => 'This campaign violates the ad policy.',
        ]);
        $this->assertSame(2, $owner->notifications()->count());

        $staleCampaign = $owner->advertising()->create([
            'campaign_name' => 'Stale review submission',
            'status' => AdStatus::PUBLISHED,
            'approval' => AdApproval::PENDING,
            'total_budget' => 20,
        ]);
        $this->postJson(route('admin.ads.reject', $staleCampaign), [
            'decision' => 'rejected',
            'reason' => 'A stale review must not be applied.',
            'version' => str_repeat('0', 64),
        ])->assertConflict();
        $this->assertSame(AdApproval::PENDING, $staleCampaign->fresh()->approval);
    }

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

    public function test_campaign_filter_counts_follow_status_search_and_visibility_rules(): void
    {
        $owner = AdBuilderFixtures::createUser('campaign-count-owner');
        $other = AdBuilderFixtures::createUser('campaign-count-other');
        $createCampaign = fn ($name, array $attributes = []) => $owner->advertising()->create(array_merge([
            'campaign_name' => $name,
            'status' => AdStatus::PUBLISHED,
            'approval' => AdApproval::APPROVED,
            'total_budget' => 20,
        ], $attributes));

        $createCampaign('Target active');
        $createCampaign('Review example', ['approval' => AdApproval::PENDING]);
        $createCampaign('Scheduled example', ['start_at' => now()->addDay()]);
        $createCampaign('Target paused', ['status' => AdStatus::PAUSED, 'pause_reason' => 'admin_pause']);
        $createCampaign('Completed example', ['status' => AdStatus::COMPLETED]);
        $createCampaign('Attention example', ['approval' => AdApproval::REJECTED]);
        $createCampaign('Archived example', ['archived_at' => now()]);
        $owner->advertising()->create(['campaign_name' => 'Saved draft', 'status' => AdStatus::DRAFT]);
        $owner->advertising()->create(['campaign_name' => 'Deleted draft', 'status' => AdStatus::DRAFT, 'draft_deleted_at' => now()]);
        $other->advertising()->create(['campaign_name' => 'Target foreign', 'status' => AdStatus::PUBLISHED, 'approval' => AdApproval::APPROVED]);

        $this->actingAs($owner)->get(route('business.ads.index'))
            ->assertOk()
            ->assertSee('data-campaign-count-for="all">8</span>', false)
            ->assertSee('data-campaign-count-for="active">1</span>', false)
            ->assertSee('data-campaign-count-for="draft">1</span>', false)
            ->assertSee('data-campaign-count-for="review">1</span>', false)
            ->assertSee('data-campaign-count-for="archived">1</span>', false)
            ->assertSee('data-campaign-count-for="scheduled">1</span>', false)
            ->assertSee('data-campaign-count-for="paused">1</span>', false)
            ->assertSee('data-campaign-count-for="completed">1</span>', false)
            ->assertSee('data-campaign-count-for="attention">1</span>', false)
            ->assertSee('data-campaign-count-for="deleted">1</span>', false);

        $this->get(route('business.ads.index', ['q' => 'Target']))
            ->assertOk()
            ->assertSee('data-campaign-count-for="all">2</span>', false)
            ->assertSee('data-campaign-count-for="active">1</span>', false)
            ->assertSee('data-campaign-count-for="paused">1</span>', false)
            ->assertSee('data-campaign-count-for="deleted">0</span>', false)
            ->assertDontSee('Target foreign');

        $this->get(route('business.ads.index', ['type' => 'paused', 'q' => 'No match']))
            ->assertOk()
            ->assertSee('data-campaign-count-for="paused">0</span>', false)
            ->assertSee('No paused campaigns found.')
            ->assertSee('Search: “No match”');
    }

    public function test_marketplace_placement_requires_a_live_listing_owned_by_the_advertiser(): void
    {
        config(['ads.campaign_marketplace_placement' => true]);
        $owner = AdBuilderFixtures::createUser('listing-advertiser');
        $viewer = AdBuilderFixtures::createUser('listing-viewer');
        $product = Product::create(['user_id' => $owner->id, 'status' => 'active', 'approval' => 'approved',
            'stock_quantity' => 2, 'title' => 'Marketplace pilot listing', 'currency' => 'USD']);
        $campaign = $owner->advertising()->create([
            'status' => AdStatus::PUBLISHED, 'approval' => AdApproval::APPROVED, 'total_budget' => 10,
            'source_type' => 'creative', 'type' => 'image', 'placement_flags' => ['marketplace'],
            'destination_type' => 'external_url', 'target_url' => $product->url, 'cta_type' => 'VISIT_WEBSITE',
        ]);
        $campaign->media()->create(['type' => 'image', 'status' => 'processed', 'disk' => 'public', 'source_path' => 'listing-qa.jpg']);
        $endpoint = '/api/ads/ad?placement=marketplace';

        $this->actingAs($viewer, 'sanctum')->getJson($endpoint)->assertOk()
            ->assertJsonPath('data.id', $campaign->id)->assertJsonPath('data.placement', 'marketplace');
        config(['ads.campaign_marketplace_placement' => false]);
        $this->getJson($endpoint)->assertOk()->assertJsonPath('data', null);
        config(['ads.campaign_marketplace_placement' => true]);
        $product->update(['stock_quantity' => 0]);
        $this->getJson($endpoint)->assertOk()->assertJsonPath('data', null);
    }

    public function test_archiving_stops_delivery_and_restores_as_paused(): void
    {
        $owner = AdBuilderFixtures::createUser('campaign-archive-owner');
        $ad = $owner->advertising()->create([
            'status' => AdStatus::PUBLISHED, 'approval' => AdApproval::APPROVED, 'campaign_name' => 'Archive campaign',
            'total_budget' => 20, 'placement_flags' => ['feed'],
        ]);
        $this->actingAs($owner)->get(route('business.ads.show', $ad))
            ->assertOk()->assertSeeHtml('x-on:click="deleteAd"')
            ->assertSee(str_replace('/', '\\/', route('business.ads.archive', $ad)), false);
        $this->postJson(route('business.ads.archive', $ad))->assertOk();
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

    public function test_selector_scans_later_campaign_pages_when_first_page_has_no_usable_creative(): void
    {
        $owner = AdBuilderFixtures::createUser('campaign-candidate-page-owner');
        $viewer = AdBuilderFixtures::createUser('campaign-candidate-page-viewer');

        for ($index = 0; $index < 200; $index++) {
            $owner->advertising()->create([
                'campaign_name' => 'Unusable creative '.$index,
                'status' => AdStatus::PUBLISHED,
                'approval' => AdApproval::APPROVED,
                'approved_at' => now(),
                'source_type' => 'creative',
                'type' => 'image',
                'total_budget' => 20,
                'placement_flags' => ['feed'],
            ]);
        }

        $deliverable = $owner->advertising()->create([
            'campaign_name' => 'Later deliverable campaign',
            'status' => AdStatus::PUBLISHED,
            'approval' => AdApproval::APPROVED,
            'source_type' => 'creative',
            'type' => 'image',
            'total_budget' => 20,
            'placement_flags' => ['feed'],
        ]);
        $deliverable->media()->create([
            'type' => 'image', 'status' => 'processed', 'disk' => 'public', 'source_path' => 'later-candidate.jpg',
        ]);

        $request = Request::create('/api/ads/ad', 'GET', ['placement' => 'feed']);
        $request->setUserResolver(fn () => $viewer);

        $this->assertSame($deliverable->id, app(TargetedAdService::class)->selectForRequest($request)?->id);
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
