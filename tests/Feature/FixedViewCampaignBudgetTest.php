<?php

namespace Tests\Feature;

use App\Enums\Ad\AdApproval;
use App\Enums\Ad\AdStatus;
use App\Enums\Ad\CampaignStatus;
use App\Enums\Payment\PaymentStatus;
use App\Enums\Payment\PaymentType;
use App\Enums\Wallet\TransactionType;
use App\Jobs\Ad\NotifyCampaignFundsAvailable;
use App\Livewire\Business\Ads\Upsert;
use App\Models\Ad;
use App\Models\Product;
use App\Notifications\Business\CampaignReviewDecision;
use App\Services\Ad\AdInterestCatalog;
use App\Services\Ad\AdDeliveryService;
use App\Services\Ad\AdBuilderPersistence;
use App\Services\Ad\AdRewardService;
use App\Services\Ad\CampaignDrafts;
use App\Services\Ad\CampaignLifecycle;
use App\Services\Ad\FixedViewCampaignBudget;
use App\Services\Ad\TargetedAdService;
use App\Services\Payment\Handlers\DepositPaymentHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\AdBuilderFixtures;
use Tests\TestCase;

class FixedViewCampaignBudgetTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_fixed_view_campaign_defaults_budgets_and_allows_a_one_dollar_total_cap(): void
    {
        config(['ads.campaign_fixed_view_builder' => true]);
        $owner = AdBuilderFixtures::createUser('fixed-budget-defaults-owner');

        $component = Livewire::actingAs($owner)->test(Upsert::class, ['manual' => true, 'upsertType' => 'create']);
        $component->assertSet('formData.total_budget', 10)
            ->assertSet('formData.daily_budget', 4);

        $component->set('formData.total_budget', '1.00')->set('formData.daily_budget', '4.00');
        $rules = $component->instance()->getRules();
        $this->assertContains('min:4', $rules['formData.daily_budget']);
        $this->assertNotContains('lte:formData.total_budget', $rules['formData.daily_budget']);

        $budgetValidator = Validator::make(
            ['formData' => ['total_budget' => '1.00', 'daily_budget' => '4.00']],
            [
                'formData.total_budget' => $rules['formData.total_budget'],
                'formData.daily_budget' => $rules['formData.daily_budget'],
            ],
        );

        $this->assertTrue($budgetValidator->passes(), $budgetValidator->errors()->toJson());
    }

    public function test_reserve_charge_daily_reset_complete_and_refund_remainder(): void
    {
        config(['ads.campaign_fixed_view_enabled' => true]);
        $this->travelTo(Carbon::parse('2030-12-31 23:00:00', 'Asia/Dhaka'));
        $ad = $this->campaign();
        $wallet = $ad->user->wallet()->create(['wallet_number' => 'FIXED-SPEND', 'balance' => 0, 'currency' => 'USD']);
        $funds = app(AdRewardService::class);
        $funds->activate($ad, approve: true);
        $this->assertSame('insufficient_funds', $ad->refresh()->pause_reason);
        $this->assertNull($ad->funding_metadata);

        $wallet->update(['balance' => '0.05']);
        $this->assertSame(CampaignStatus::NEEDS_ATTENTION, $ad->refresh()->campaign_status);
        $lifecycle = app(CampaignLifecycle::class);
        $this->assertSame(CampaignStatus::ACTIVE, $lifecycle->control($ad->id, 'resume', $ad->user_id));
        $this->assertSame(CampaignStatus::ACTIVE, $lifecycle->control($ad->id, 'resume', $ad->user_id));
        $this->assertEquals(0, $wallet->refresh()->balance->getAmount());
        $this->assertEquals(0.05, $ad->refresh()->funding_metadata['total_amount']);

        $deliveries = app(AdDeliveryService::class);
        $request = $this->request();
        $winner = app(TargetedAdService::class)->selectForRequest($request);
        $this->assertSame($ad->id, $winner?->id);
        $first = $deliveries->attach($winner, $request);
        $this->assertNotNull($first);
        $second = $deliveries->create($ad, $request);
        $this->assertRejected(fn () => $deliveries->markViewable($first, $request), 422);
        $this->travel(2)->seconds();
        $this->assertEquals(2, $deliveries->markViewable($first, $request)->charged_cents);
        $this->assertEquals(2, $deliveries->markViewable($first, $request)->charged_cents);
        $first = $first->refresh();
        $first->update(['charged_cents' => 1]);
        $this->artisan('ads:audit-fixed-view-spend')->assertFailed();
        $first->update(['charged_cents' => 2]);
        $this->assertRejected(fn () => $deliveries->markViewable($second, $request), 409);
        $this->assertNull(app(TargetedAdService::class)->selectForRequest($request));
        $ad = $ad->fresh();
        $this->assertSame('daily_limit_reached', app(FixedViewCampaignBudget::class)->status($ad)['reason']);
        $this->assertEquals(0.02, $ad->spent_budget);

        $this->travel(1)->hour();
        $newDay = $deliveries->create($ad, $request);
        $this->travel(2)->seconds();
        $deliveries->markViewable($newDay, $request);
        $ad = $ad->fresh();
        $this->assertSame(CampaignStatus::COMPLETED, $ad->campaign_status);
        $this->assertEquals(0.04, $ad->spent_budget);
        $lifecycle->reconcile();
        $lifecycle->reconcile();
        $this->assertEquals(0.01, $wallet->refresh()->balance->getAmount());
        $this->assertDatabaseCount('ad_events', 4);
        $this->artisan('ads:audit-fixed-view-spend')->assertSuccessful();
    }

    public function test_funds_blocked_campaign_hides_resume_until_wallet_can_cover_the_budget(): void
    {
        config(['ads.campaign_fixed_view_enabled' => true]);
        $ad = $this->campaign();
        $owner = $ad->user;
        $wallet = $owner->wallet()->create(['wallet_number' => 'FIXED-RESUME-UI', 'balance' => 0, 'currency' => 'USD']);
        app(AdRewardService::class)->activate($ad, approve: true);
        $this->assertSame(CampaignStatus::NEEDS_ATTENTION, $ad->refresh()->campaign_status);

        $this->actingAs($owner)->get(route('business.ads.show', $ad))
            ->assertOk()->assertSee('Additional funds needed')
            ->assertDontSeeHtml('x-on:click="publishAd"');
        $this->post(route('business.ads.publish', $ad))->assertRedirect()
            ->assertSessionHas('campaign-action', 'Add enough ad funds to cover the remaining campaign budget before resuming.');
        $this->assertSame(CampaignStatus::NEEDS_ATTENTION, $ad->refresh()->campaign_status);
        $this->assertEquals(0, $wallet->refresh()->balance->getAmount());

        $wallet->update(['balance' => '0.05']);
        $this->get(route('business.ads.show', $ad))->assertOk()->assertSeeHtml('x-on:click="publishAd"');
        $this->post(route('business.ads.publish', $ad))->assertRedirect()
            ->assertSessionHas('campaign-action', 'Campaign resumed.');
        $this->assertSame(CampaignStatus::ACTIVE, $ad->refresh()->campaign_status);
        $this->assertEquals(0, $wallet->refresh()->balance->getAmount());
    }

    public function test_pause_invalidates_deliveries_and_resume_does_not_allocate_twice(): void
    {
        config(['ads.campaign_fixed_view_enabled' => true]);
        $ad = $this->campaign();
        $wallet = $ad->user->wallet()->create(['wallet_number' => 'FIXED-PAUSE', 'balance' => 1, 'currency' => 'USD']);
        app(AdRewardService::class)->activate($ad, approve: true);
        $deliveries = app(AdDeliveryService::class);
        $request = $this->request();
        $beforePause = $deliveries->create($ad->refresh(), $request);
        $this->travel(2)->seconds();
        $lifecycle = app(CampaignLifecycle::class);

        $lifecycle->control($ad->id, 'pause');
        $this->assertNull($deliveries->attach($ad->fresh(), $request));
        $this->assertRejected(fn () => $lifecycle->control($ad->id, 'resume', $ad->user_id), 403);
        $this->assertRejected(fn () => $deliveries->markViewable($beforePause, $request), 404);
        $lifecycle->control($ad->id, 'resume');
        $this->assertRejected(fn () => $deliveries->markViewable($beforePause, $request), 409);
        $this->assertEquals(0.95, $wallet->refresh()->balance->getAmount());
        $this->assertEquals(0, $ad->fresh()->spent_budget);
    }

    public function test_event_receipt_prevents_double_watch_time_and_topic_matching_handles_bangla(): void
    {
        $ad = $this->campaign();
        $request = $this->request();
        $delivery = app(AdDeliveryService::class)->create($ad, $request);
        $request->merge([
            'event_id' => (string) Str::uuid(),
            'delivery_id' => $delivery->delivery_id,
            'event_type' => 'video_watch',
            'watch_time_seconds' => 3,
        ]);
        $events = app(TargetedAdService::class);
        $first = $events->recordEvent($ad, $request);
        $this->assertSame($first->id, $events->recordEvent($ad, $request)->id);
        $this->assertEquals(3, $delivery->fresh()->watch_time_seconds);
        $request->merge(['event_type' => 'billable_impression']);
        $this->assertRejected(fn () => $events->recordEvent($ad, $request), 422);
        $this->assertSame(['web hosting'], AdInterestCatalog::matchText('সস্তা ওয়েব হোস্টিং প্যাকেজ'));
        $this->assertSame(['web hosting'], AdInterestCatalog::matchText('Best cPanel hosting options'));
        $this->assertSame([], AdInterestCatalog::matchText('musicology'));
    }

    public function test_duplicate_topup_credits_once_and_requires_manual_resume(): void
    {
        Notification::fake();
        config(['ads.campaign_fixed_view_enabled' => true]);
        $ad = $this->campaign();
        $owner = $ad->user;
        $wallet = $owner->wallet()->create(['wallet_number' => 'FIXED-DEPOSIT', 'balance' => 0, 'currency' => 'USD']);
        $funds = app(AdRewardService::class);
        $funds->activate($ad, approve: true);
        $payment = $owner->payments()->create([
            'payment_uuid' => (string) Str::uuid(), 'reference_id' => 'fixed-view-topup',
            'payment_method' => 'stripe', 'payment_type' => PaymentType::DEPOSIT,
            'status' => PaymentStatus::PENDING, 'amount' => 1, 'currency' => 'USD',
        ]);
        $handler = new DepositPaymentHandler($payment);
        $handler->handleSuccess();
        $handler->handleSuccess();
        $this->assertEquals(1, $wallet->refresh()->balance->getAmount());
        $this->assertSame(1, $wallet->transactions()->count());
        $this->assertSame(1, $wallet->transactions()->where('transaction_type', TransactionType::DEPOSIT)->count());
        $this->assertSame(CampaignStatus::NEEDS_ATTENTION, $ad->refresh()->campaign_status);

        $job = new NotifyCampaignFundsAvailable($payment->id);
        $lifecycle = app(CampaignLifecycle::class);
        $job->handle();
        $job->handle();
        Notification::assertSentToTimes($owner, CampaignReviewDecision::class, 1);
        $this->assertSame(CampaignStatus::NEEDS_ATTENTION, $ad->refresh()->campaign_status);
        $this->assertNull($ad->funding_metadata);
        $this->assertSame(CampaignStatus::ACTIVE, $lifecycle->control($ad->id, 'resume', $owner->id));
        $ad->refresh();
        $this->assertEquals(0.05, data_get($ad->funding_metadata, 'total_amount'));
        $this->assertEquals(0.95, $wallet->refresh()->balance->getAmount());
    }

    public function test_new_builder_uses_hybrid_billing_and_hides_unit_rates(): void
    {
        config(['ads.campaign_fixed_view_builder' => true, 'ads.campaign_product_ads' => true,
            'ads.price_per_view' => 0.07, 'ads.price_per_click' => 0.05]);
        $owner = AdBuilderFixtures::createUser('fixed-builder-owner');
        $product = Product::create(['user_id' => $owner->id, 'status' => 'active', 'approval' => 'approved',
            'stock_quantity' => 2, 'title' => 'Local listing', 'currency' => 'USD']);
        $product->media()->create(['type' => 'image', 'status' => 'processed', 'disk' => 'public', 'source_path' => 'item.jpg']);

        $newCampaign = Livewire::actingAs($owner)->test(Upsert::class, ['manual' => true, 'upsertType' => 'create'])
            ->call('chooseProduct', $product->id)
            ->set('formData.total_budget', '20.00')->set('formData.daily_budget', '5.00')
            ->call('prepareReview')->assertHasNoErrors()
            ->assertSee('Each qualified view is charged')
            ->assertDontSee('Billing mode')
            ->assertDontSee('Rate per viewable impression')
            ->assertDontSee('Rate per qualified ad button click')
            ->call('confirmSave')->assertHasNoErrors();
        $this->assertArrayNotHasKey('price_per_view', $newCampaign->instance()->formData);
        $this->assertArrayNotHasKey('billing_mode', $newCampaign->instance()->formData);

        $ad = $owner->advertising()->sole();
        $this->assertSame(FixedViewCampaignBudget::HYBRID_VERSION, $ad->billing_policy_version);
        $this->assertEquals(.07, $ad->price_per_view);
        $this->assertEquals(.05, $ad->price_per_click);
        $this->assertEquals(5, $ad->daily_budget);
        $this->assertSame('UTC', $ad->delivery_schedule['zone']);

        $legacy = $ad->replicate(['creation_token', 'builder_payload']);
        $legacy->fill(['billing_policy_version' => null, 'price_per_view' => 0.03])->save();
        $copy = app(CampaignDrafts::class)->duplicate($owner->id, $legacy->id, (string) Str::uuid());
        Livewire::actingAs($owner)->test(Upsert::class, ['adData' => $copy, 'manual' => true, 'upsertType' => 'create'])
            ->call('prepareReview', app(AdBuilderPersistence::class)->version($copy->fresh()))->assertHasNoErrors()
            ->call('confirmSave')->assertHasNoErrors();

        $this->assertNull($legacy->fresh()->billing_policy_version);
        $this->assertSame(FixedViewCampaignBudget::HYBRID_VERSION, $copy->fresh()->billing_policy_version);
        $this->assertEquals(.07, $copy->fresh()->price_per_view);

        $clickCopy = app(CampaignDrafts::class)->duplicate($owner->id, $ad->id, (string) Str::uuid());
        Livewire::actingAs($owner)->test(Upsert::class, ['adData' => $clickCopy, 'manual' => true, 'upsertType' => 'create'])
            ->call('prepareReview', app(AdBuilderPersistence::class)->version($clickCopy->fresh()))->assertHasNoErrors()
            ->assertDontSee('Rate per qualified ad button click')
            ->call('confirmSave')->assertHasNoErrors();
        $this->assertSame(FixedViewCampaignBudget::HYBRID_VERSION, $clickCopy->fresh()->billing_policy_version);
        $this->assertEquals(.05, $clickCopy->fresh()->price_per_click);
        $this->assertEquals(.07, $clickCopy->fresh()->price_per_view);
    }

    public function test_hybrid_campaign_charges_view_and_then_additional_cta_click_once(): void
    {
        config(['ads.campaign_fixed_view_enabled' => true]);
        $ad = $this->hybridCampaign(total: '.08', daily: '.08');
        $wallet = $ad->user->wallet()->create(['wallet_number' => 'HYBRID-SPEND', 'balance' => '.08', 'currency' => 'USD']);
        app(AdRewardService::class)->activate($ad, approve: true);

        $viewer = AdBuilderFixtures::createUser('hybrid-billing-viewer');
        $this->actingAs($viewer);
        $deliveries = app(AdDeliveryService::class);
        $request = $this->request();
        $request->setUserResolver(fn () => $viewer);
        $viewOnly = $deliveries->create($ad->fresh(), $request);
        $clicked = $deliveries->create($ad->fresh(), $request);

        $this->travel(2)->seconds();
        $this->assertSame(1, $deliveries->markViewable($viewOnly, $request)->charged_cents);
        $this->assertSame(1, $deliveries->markViewable($clicked, $request)->charged_cents);
        $this->assertEquals(.02, $ad->fresh()->spent_budget);

        $clickUrl = '/api/ads/click/'.$ad->id.'?placement=feed&delivery_id='.$clicked->delivery_id;
        $this->get($clickUrl)->assertRedirect('https://example.test/ad');
        $this->get($clickUrl)->assertRedirect('https://example.test/ad');
        $click = $ad->events()->where('event_type', 'cta_click')->sole();
        $this->assertSame(5, $click->charged_cents);
        $this->assertEquals(.07, $ad->fresh()->spent_budget);
        $this->assertSame(7, (int) DB::table('ad_daily_spend')->where('ad_id', $ad->id)->sum('spent_cents'));
        $this->assertSame(1, (int) $viewOnly->fresh()->charged_cents);
        $this->assertSame(1, (int) $clicked->fresh()->charged_cents);
        $this->assertSame(5, (int) $click->fresh()->charged_cents);
        $this->assertEquals(0, $wallet->refresh()->balance->getAmount());
        $this->assertSame(2, $ad->events()->where('event_type', 'billable_impression')->count());
        $this->assertSame(1, $ad->events()->where('event_type', 'cta_click')->where('charged_cents', '>', 0)->count());
        $this->assertSame(1, (int) $ad->fresh()->clicks_count);
        $this->artisan('ads:audit-fixed-view-spend')->assertSuccessful();
    }

    public function test_hybrid_campaign_with_no_button_charges_only_qualified_view(): void
    {
        config(['ads.campaign_fixed_view_enabled' => true]);
        $ad = $this->hybridCampaign(total: '.01', daily: '.01', cta: false);
        $ad->user->wallet()->create(['wallet_number' => 'HYBRID-NO-CTA', 'balance' => '.01', 'currency' => 'USD']);
        app(AdRewardService::class)->activate($ad, approve: true);

        $request = $this->request();
        $delivery = app(AdDeliveryService::class)->create($ad->fresh(), $request);
        $this->travel(2)->seconds();
        app(AdDeliveryService::class)->markViewable($delivery, $request);

        $this->assertEquals(.01, $ad->fresh()->spent_budget);
        $this->assertSame(1, (int) $delivery->fresh()->charged_cents);
        $this->assertSame(0, $ad->events()->where('event_type', 'cta_click')->where('charged_cents', '>', 0)->count());
        $this->artisan('ads:audit-fixed-view-spend')->assertSuccessful();
    }

    public function test_hybrid_click_is_not_charged_when_it_would_exceed_total_or_daily_cap(): void
    {
        config(['ads.campaign_fixed_view_enabled' => true]);
        $ad = $this->hybridCampaign(total: '.05', daily: '.05');
        $ad->user->wallet()->create(['wallet_number' => 'HYBRID-CAP', 'balance' => '.05', 'currency' => 'USD']);
        app(AdRewardService::class)->activate($ad, approve: true);

        $request = $this->request();
        $delivery = app(AdDeliveryService::class)->create($ad->fresh(), $request);
        $this->travel(2)->seconds();
        app(AdDeliveryService::class)->markViewable($delivery, $request);
        $request->merge(['delivery_id' => $delivery->delivery_id]);
        $click = app(TargetedAdService::class)->recordCtaClick($ad->fresh(), $request);

        $this->assertSame(0, $click->charged_cents);
        $this->assertEquals(.01, $ad->fresh()->spent_budget);
        $this->assertLessThanOrEqual(5, (int) DB::table('ad_daily_spend')->where('ad_id', $ad->id)->value('spent_cents'));
        $this->artisan('ads:audit-fixed-view-spend')->assertSuccessful();
    }

    public function test_click_campaign_only_charges_once_per_qualified_delivery_and_reconciles(): void
    {
        config(['ads.campaign_fixed_view_enabled' => true]);
        $this->travelTo(Carbon::parse('2030-12-31 23:00:00', 'Asia/Dhaka'));
        $ad = $this->campaign();
        $ad->update([
            'billing_policy_version' => FixedViewCampaignBudget::CLICK_VERSION,
            'price_per_view' => 0, 'price_per_click' => '.05', 'daily_budget' => '.05', 'total_budget' => '.12',
            'cta_type' => 'VISIT_WEBSITE', 'target_url' => 'https://example.test/ad',
        ]);
        $wallet = $ad->user->wallet()->create(['wallet_number' => 'CLICK-SPEND', 'balance' => .12, 'currency' => 'USD']);
        $funds = app(AdRewardService::class);
        $funds->activate($ad, approve: true);
        $ad->refresh();
        $deliveries = app(AdDeliveryService::class);
        $events = app(TargetedAdService::class);
        $request = $this->request();
        $first = $deliveries->create($ad, $request);
        $second = $deliveries->create($ad, $request);
        $unseen = $deliveries->create($ad, $request);

        $request->merge(['delivery_id' => $unseen->delivery_id]);
        $this->assertSame(0, $events->recordCtaClick($ad, $request)->charged_cents);
        $this->travel(2)->seconds();
        $this->assertSame(0, $deliveries->markViewable($first, $request)->charged_cents);
        $this->assertSame(0, $deliveries->markViewable($second, $request)->charged_cents);
        $this->assertEquals(0, $ad->fresh()->spent_budget);

        $request->merge(['delivery_id' => $first->delivery_id, 'event_type' => 'like']);
        $this->assertSame(0, $events->recordEvent($ad, $request)->charged_cents);
        $request->merge(['event_type' => 'cta_click']);
        $this->assertRejected(fn () => $events->recordEvent($ad, $request), 422);
        $click = $events->recordCtaClick($ad, $request);
        $this->assertSame(5, $click->charged_cents);
        $this->assertSame($ad->funding_metadata['allocation_id'], $click->billing_allocation_id);
        $this->assertSame($click->id, $events->recordCtaClick($ad, $request)->id);
        $request->merge(['delivery_id' => $second->delivery_id]);
        $this->assertSame(0, $events->recordCtaClick($ad, $request)->charged_cents);
        $this->assertSame(['reserved' => 7, 'spent' => 5, 'refunded' => 0], $funds->getFixedCampaignTotals($ad->user));

        $this->travel(1)->hour();
        $newViewerRequest = $this->request();
        // The rolling per-viewer cap still applies after the daily spend resets.
        $newViewerRequest->headers->set('X-Client-Session', 'new-viewer');
        $newDay = $deliveries->create($ad->fresh(), $newViewerRequest);
        $this->travel(2)->seconds();
        $deliveries->markViewable($newDay, $newViewerRequest);
        $newViewerRequest->merge(['delivery_id' => $newDay->delivery_id]);
        $this->assertSame(5, $events->recordCtaClick($ad, $newViewerRequest)->charged_cents);
        $this->assertSame(CampaignStatus::COMPLETED, $ad->fresh()->campaign_status);
        $this->assertEquals(.02, $wallet->refresh()->balance->getAmount());
        $this->assertSame(['reserved' => 0, 'spent' => 10, 'refunded' => 2], $funds->getFixedCampaignTotals($ad->user));
        $this->assertSame(0, $ad->events()->where('event_type', 'billable_impression')->count());
        $this->artisan('ads:audit-fixed-view-spend')->assertSuccessful();
    }

    public function test_website_cta_ignores_prefetch_and_charges_a_real_navigation_once(): void
    {
        config(['ads.campaign_fixed_view_enabled' => true]);
        $ad = $this->campaign();
        $ad->update([
            'billing_policy_version' => FixedViewCampaignBudget::CLICK_VERSION,
            'price_per_view' => 0, 'price_per_click' => '.05', 'daily_budget' => 4, 'total_budget' => 1,
            'cta_type' => 'VISIT_WEBSITE', 'target_url' => 'https://example.test/ad',
        ]);
        $ad->user->wallet()->create(['wallet_number' => 'CLICK-WEBSITE', 'balance' => 1, 'currency' => 'USD']);
        app(AdRewardService::class)->activate($ad, approve: true);
        $this->actingAs(AdBuilderFixtures::createUser('click-website-viewer'))->withoutMiddleware();
        $delivery = $this->getJson('/api/ads/ad?placement=feed')->assertOk()->json('data');
        $this->travel(2)->seconds();
        $this->postJson('/api/ads/deliveries/'.$delivery['delivery_id'].'/viewable', [
            'visible_ratio' => .6, 'visible_seconds' => 1,
        ])->assertOk()->assertJsonPath('data.billable', false);

        $this->get($delivery['click_url'], ['Sec-Purpose' => 'prefetch'])->assertRedirect('https://example.test/ad');
        $this->assertEquals(0, $ad->fresh()->spent_budget);
        $this->get($delivery['click_url'])->assertRedirect('https://example.test/ad');
        $this->get($delivery['click_url'])->assertRedirect('https://example.test/ad');
        $this->assertEquals(.05, $ad->fresh()->spent_budget);
        $this->assertSame(1, (int) $ad->fresh()->clicks_count);
    }

    public function test_campaign_can_run_on_a_partial_deposit_pause_and_resume_without_changing_its_limit(): void
    {
        config([
            'ads.campaign_fixed_view_enabled' => true,
            'ads.campaign_partial_funding' => true,
            'payment.providers.stripe.status' => true,
            'payment.providers.stripe.credentials.secret_key' => 'sk_test_placeholder',
            'payment.providers.stripe.currency' => 'USD',
            'wallet.enabled' => true,
        ]);
        Notification::fake();
        $ad = $this->campaign();
        $ad->update(['total_budget' => '10.00', 'daily_budget' => '4.00', 'price_per_view' => '0.51']);
        $owner = $ad->user;
        $wallet = $owner->wallet()->create(['wallet_number' => 'PARTIAL-FUNDS', 'balance' => 0, 'currency' => 'USD']);
        app(AdRewardService::class)->activate($ad, approve: true);

        $this->actingAs($owner)->get(route('business.ads.index'))->assertOk()->assertSee('Resume');
        $this->get(route('business.ads.show', $ad))->assertOk()->assertSeeHtml('x-on:click="publishAd"')
            ->assertSee('Additional funds needed')->assertSee('$0.51')->assertSee('campaign_id='.$ad->id);
        $this->post(route('business.ads.publish', $ad))->assertRedirect()
            ->assertSessionHas('campaign-action', 'Your campaign is paused because there are not enough funds. Add funds, then select Resume.');

        $checkout = app(\App\Services\Payment\StripeCheckoutPayment::class);
        $deposit = function (string $reference) use ($owner, $ad, $checkout) {
            $payment = $owner->payments()->create([
                'payment_uuid' => (string) Str::uuid(), 'reference_id' => $reference, 'payment_method' => 'stripe',
                'payment_type' => PaymentType::DEPOSIT, 'status' => PaymentStatus::PENDING, 'amount' => 1,
                'currency' => 'USD', 'metadata' => ['campaign_id' => $ad->id],
            ]);
            $stripeSession = \Stripe\Checkout\Session::constructFrom([
                'id' => $reference, 'payment_status' => 'paid', 'amount_total' => 100, 'currency' => 'usd',
            ]);
            $checkout->confirm($stripeSession);
            $checkout->confirm($stripeSession);
            return $payment;
        };

        $payment = $deposit('cs_test_first_campaign_topup');
        $this->assertEquals(1, $wallet->refresh()->balance->getAmount());
        $this->assertSame(CampaignStatus::NEEDS_ATTENTION, $ad->refresh()->campaign_status);
        $this->get(route('business.ads.show', ['adId' => $ad->id, 'deposit' => $payment->payment_uuid]))
            ->assertOk()->assertSee('Funds added. Resume your campaign.');
        $this->post(route('business.ads.publish', $ad))->assertRedirect()->assertSessionHas('campaign-action', 'Campaign resumed.');
        $this->assertEquals(0, $wallet->refresh()->balance->getAmount());

        $deliveries = app(AdDeliveryService::class);
        $request = $this->request();
        $delivery = $deliveries->create($ad->refresh(), $request);
        $firstAllocationId = $ad->funding_metadata['allocation_id'];
        $this->travel(2)->seconds();
        $this->assertEquals(51, $deliveries->markViewable($delivery, $request)->charged_cents);
        $this->assertEquals(51, $deliveries->markViewable($delivery, $request)->charged_cents);
        $this->assertSame(CampaignStatus::NEEDS_ATTENTION, $ad->fresh()->campaign_status);
        $this->assertEquals(.49, $wallet->refresh()->balance->getAmount());
        $this->assertDatabaseHas('ad_funding_allocations', [
            'id' => $firstAllocationId, 'spent_cents' => 51, 'cash_refunded_cents' => 49, 'is_open' => null,
        ]);
        $this->assertDatabaseHas('ad_events', [
            'ad_id' => $ad->id, 'event_type' => 'billable_impression', 'billing_allocation_id' => $firstAllocationId,
        ]);

        $ad = $ad->fresh();
        $deposit('cs_test_second_campaign_topup');
        $this->assertSame(CampaignStatus::NEEDS_ATTENTION, $ad->refresh()->campaign_status);
        $this->post(route('business.ads.publish', $ad))->assertRedirect()->assertSessionHas('campaign-action', 'Campaign resumed.');
        $this->assertSame(149, FixedViewCampaignBudget::reserved($ad->refresh()));
        $this->assertEquals(10, $ad->total_budget);
        $this->assertEquals(.51, $ad->spent_budget);
        $this->assertSame(2, $wallet->transactions()->where('transaction_type', TransactionType::DEPOSIT)->count());
        $this->artisan('ads:audit-fixed-view-spend')->assertSuccessful();
    }

    public function test_campaign_deposit_accepts_one_dollar_without_lowering_the_regular_wallet_minimum(): void
    {
        config([
            'ads.campaign_fixed_view_enabled' => true,
            'ads.campaign_partial_funding' => true,
            'wallet.enabled' => true,
            'wallet.deposit.min_amount' => 10,
            'wallet.deposit.max_amount' => 1000000,
            'wallet.deposit.campaign_min_amount' => 1,
            'payment.providers.stripe' => [
                'status' => true, 'driver' => 'stripe', 'name' => 'Stripe', 'currency' => 'USD',
                'credentials' => ['secret_key' => 'sk_test_placeholder'],
                'redirect_route' => 'callback.stripe.success', 'cancel_route' => 'callback.stripe.cancel',
            ],
        ]);
        $ad = $this->campaign();
        $owner = $ad->user;
        $owner->wallet()->create(['wallet_number' => 'CAMPAIGN-CHECKOUT', 'balance' => 0, 'currency' => 'USD']);
        app(AdRewardService::class)->activate($ad, approve: true);
        $gateway = \Mockery::mock(\App\Services\Payment\PaymentIntentService::class);
        $gateway->shouldReceive('initiate')->once()
            ->withArgs(fn ($intent) => (float) $intent->amount === 1.0 && $intent->currency === 'USD'
                && str_contains($intent->cancelUrl, 'campaign='.$ad->id)
                && str_contains($intent->cancelUrl, 'signature='))
            ->andReturn(new \App\Services\Payment\DTO\PaymentIntentResult(
                'cs_test_campaign_deposit', true, 'https://checkout.example.test/session',
            ));
        $this->app->bind(\App\Services\Payment\PaymentIntentService::class, fn () => $gateway);

        $deposit = ['amount' => 1, 'provider' => 'stripe'];
        $this->actingAs($owner)->postJson('/api/wallet/deposit', $deposit)->assertUnprocessable();
        $this->postJson('/api/wallet/deposit', ['amount' => 0.99] + $deposit + ['campaign_id' => $ad->id])->assertUnprocessable();
        $this->postJson('/api/wallet/deposit', $deposit + ['campaign_id' => $ad->id])->assertOk()
            ->assertJsonPath('data.checkout_url', 'https://checkout.example.test/session');

        $payment = $owner->payments()->sole();
        $this->assertSame($ad->id, $payment->metadata['campaign_id']);
        $this->assertSame(PaymentStatus::PENDING, $payment->status);
        $this->assertEquals(0, $owner->wallet->balance->getAmount());

        $other = AdBuilderFixtures::createUser('campaign-topup-non-owner');
        $this->actingAs($other)->postJson('/api/wallet/deposit', $deposit + ['campaign_id' => $ad->id])->assertNotFound();
    }

    public function test_hybrid_funding_keeps_view_delivery_when_only_a_click_is_unaffordable(): void
    {
        config(['ads.campaign_fixed_view_enabled' => true, 'ads.campaign_partial_funding' => true]);
        $ad = $this->hybridCampaign(total: '10', daily: '4');
        $wallet = $ad->user->wallet()->create(['wallet_number' => 'HYBRID-PARTIAL', 'balance' => '.02', 'currency' => 'USD']);
        app(AdRewardService::class)->activate($ad, approve: true);
        $deliveries = app(AdDeliveryService::class);
        $request = $this->request();
        $first = $deliveries->create($ad->refresh(), $request);
        $second = $deliveries->create($ad, $request);
        $this->travel(2)->seconds();

        $this->assertSame(1, (int) $deliveries->markViewable($first, $request)->charged_cents);
        $request->merge(['delivery_id' => $first->delivery_id]);
        $this->assertSame(0, app(TargetedAdService::class)->recordCtaClick($ad, $request)->charged_cents);
        $this->assertSame(CampaignStatus::ACTIVE, $ad->fresh()->campaign_status);
        $this->assertSame(1, (int) $deliveries->markViewable($second, $request)->charged_cents);
        $this->assertSame(CampaignStatus::NEEDS_ATTENTION, $ad->fresh()->campaign_status);
        $this->assertEquals(0, $wallet->refresh()->balance->getAmount());
        $this->artisan('ads:audit-fixed-view-spend')->assertSuccessful();
    }

    public function test_stripe_campaign_return_waits_for_payment_and_cancel_preserves_the_campaign(): void
    {
        $ad = $this->campaign();
        $owner = $ad->user;
        $wallet = $owner->wallet()->create(['wallet_number' => 'STRIPE-PENDING', 'balance' => 0, 'currency' => 'USD']);
        $payment = $owner->payments()->create([
            'payment_uuid' => (string) Str::uuid(), 'reference_id' => 'cs_test_pending_campaign_topup',
            'payment_method' => 'stripe', 'payment_type' => PaymentType::DEPOSIT, 'status' => PaymentStatus::PENDING,
            'amount' => 1, 'currency' => 'USD', 'metadata' => ['campaign_id' => $ad->id],
        ]);
        $session = \Stripe\Checkout\Session::constructFrom([
            'id' => $payment->reference_id, 'status' => 'complete', 'payment_status' => 'unpaid',
            'amount_total' => 100, 'currency' => 'usd',
        ]);
        $this->partialMock(\App\Services\Payment\StripeCheckoutPayment::class)
            ->shouldReceive('retrieve')->once()->with($payment->reference_id)->andReturn($session);

        $this->actingAs($owner)->get(route('callback.stripe.success', ['session_id' => $payment->reference_id]))
            ->assertRedirect(route('business.ads.show', ['adId' => $ad->id, 'deposit' => $payment->payment_uuid]));
        $this->assertSame(PaymentStatus::PENDING, $payment->refresh()->status);
        $this->assertEquals(0, $wallet->refresh()->balance->getAmount());

        config(['payment.providers.stripe.webhook.secret' => 'whsec_test_campaign']);
        $webhook = function ($type, array $sessionData) {
            $payload = json_encode([
                'id' => 'evt_'.hash('sha256', $type.'|'.$sessionData['id']),
                'type' => $type,
                'data' => ['object' => ['object' => 'checkout.session'] + $sessionData],
            ]);
            $timestamp = time();
            $signature = hash_hmac('sha256', $timestamp.'.'.$payload, 'whsec_test_campaign');

            return $this->call('POST', '/payment/stripe/webhook', [], [], [], [
                'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$signature}", 'CONTENT_TYPE' => 'application/json',
            ], $payload);
        };
        $webhook('checkout.session.completed', $session->toArray())->assertNoContent();
        $this->assertSame(PaymentStatus::PENDING, $payment->refresh()->status);
        $webhook('checkout.session.async_payment_failed', $session->toArray())->assertNoContent();
        $this->assertSame(PaymentStatus::FAILED, $payment->refresh()->status);
        $this->assertEquals(0, $wallet->refresh()->balance->getAmount());

        $cancel = \Illuminate\Support\Facades\URL::signedRoute('callback.stripe.cancel', ['campaign' => $ad->id]);
        $this->get($cancel)->assertRedirect(route('business.ads.show', $ad));
    }

    private function campaign(): Ad
    {
        $owner = AdBuilderFixtures::createUser('fixed-view-owner');
        $ad = $owner->advertising()->create([
            'status' => AdStatus::PUBLISHED, 'approval' => AdApproval::PENDING,
            'source_type' => 'creative', 'objective' => 'awareness', 'type' => 'image',
            'billing_policy_version' => FixedViewCampaignBudget::VERSION,
            'price_per_view' => '0.02', 'daily_budget' => '0.02', 'total_budget' => '0.05',
            'placement_flags' => ['feed'], 'delivery_schedule' => ['zone' => 'Asia/Dhaka'],
        ]);
        $ad->media()->create([
            'source_path' => 'ads/poster.jpg', 'type' => 'image', 'status' => 'processed',
            'disk' => 'public', 'mime' => 'image/jpeg', 'extension' => 'jpg', 'size' => 10,
        ]);

        return $ad;
    }

    private function hybridCampaign(string $total, string $daily, bool $cta = true): Ad
    {
        $ad = $this->campaign();
        $ad->update([
            'billing_policy_version' => FixedViewCampaignBudget::HYBRID_VERSION,
            'price_per_view' => '.01', 'price_per_click' => '.05',
            'daily_budget' => $daily, 'total_budget' => $total,
            'cta_type' => $cta ? 'VISIT_WEBSITE' : 'NO_BUTTON',
            'destination_type' => $cta ? 'external_url' : null,
            'target_url' => $cta ? 'https://example.test/ad' : null,
        ]);

        return $ad;
    }

    private function request(): Request
    {
        return Request::create('/?placement=feed', 'POST', ['visible_ratio' => .5, 'visible_seconds' => 1]);
    }

    private function assertRejected(callable $action, int $status): void
    {
        try {
            $action();
            $this->fail('Expected the request to be rejected.');
        } catch (HttpException $error) {
            $this->assertSame($status, $error->getStatusCode());
        }
    }
}
