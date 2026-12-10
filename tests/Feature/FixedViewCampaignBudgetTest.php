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

    public function test_duplicate_topup_credits_once_and_auto_resumes_fully_funded_campaign(): void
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
        $this->assertEquals(0.95, $wallet->refresh()->balance->getAmount());
        $this->assertSame(2, $wallet->transactions()->count());
        $this->assertSame(1, $wallet->transactions()->where('transaction_type', TransactionType::DEPOSIT)->count());
        $this->assertSame(CampaignStatus::ACTIVE, $ad->refresh()->campaign_status);

        $job = new NotifyCampaignFundsAvailable($payment->id);
        $lifecycle = app(CampaignLifecycle::class);
        $job->handle($funds, $lifecycle);
        $job->handle($funds, $lifecycle);
        Notification::assertSentToTimes($owner, CampaignReviewDecision::class, 1);
        $this->assertSame(CampaignStatus::ACTIVE, $ad->refresh()->campaign_status);
        $this->assertEquals(0.05, data_get($ad->funding_metadata, 'total_amount'));
        $this->assertEquals(0.95, $wallet->refresh()->balance->getAmount());
    }

    public function test_new_builder_snapshots_server_rate_while_legacy_duplicate_gets_new_policy(): void
    {
        config(['ads.campaign_fixed_view_builder' => true, 'ads.campaign_product_ads' => true, 'ads.price_per_view' => 0.07]);
        $owner = AdBuilderFixtures::createUser('fixed-builder-owner');
        $product = Product::create(['user_id' => $owner->id, 'status' => 'active', 'approval' => 'approved',
            'stock_quantity' => 2, 'title' => 'Local listing', 'currency' => 'USD']);
        $product->media()->create(['type' => 'image', 'status' => 'processed', 'disk' => 'public', 'source_path' => 'item.jpg']);

        Livewire::actingAs($owner)->test(Upsert::class, ['manual' => true, 'upsertType' => 'create'])
            ->call('chooseProduct', $product->id)
            ->set('formData.total_budget', '20.00')->set('formData.daily_budget', '5.00')
            ->set('formData.price_per_view', '0.01')
            ->call('prepareReview')->assertHasNoErrors()
            ->assertSee('Rate per viewable impression')
            ->call('confirmSave')->assertHasNoErrors();

        $ad = $owner->advertising()->sole();
        $this->assertSame(FixedViewCampaignBudget::VERSION, $ad->billing_policy_version);
        $this->assertEquals(.07, $ad->price_per_view);
        $this->assertEquals(5, $ad->daily_budget);
        $this->assertSame('UTC', $ad->delivery_schedule['zone']);

        $legacy = $ad->replicate(['creation_token', 'builder_payload']);
        $legacy->fill(['billing_policy_version' => null, 'price_per_view' => 0.03])->save();
        $copy = app(CampaignDrafts::class)->duplicate($owner->id, $legacy->id, (string) Str::uuid());
        Livewire::actingAs($owner)->test(Upsert::class, ['adData' => $copy, 'manual' => true, 'upsertType' => 'create'])
            ->call('prepareReview', app(AdBuilderPersistence::class)->version($copy->fresh()))->assertHasNoErrors()
            ->call('confirmSave')->assertHasNoErrors();

        $this->assertNull($legacy->fresh()->billing_policy_version);
        $this->assertSame(FixedViewCampaignBudget::VERSION, $copy->fresh()->billing_policy_version);
        $this->assertEquals(.07, $copy->fresh()->price_per_view);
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
