<?php

namespace Tests\Feature;

use App\Enums\Ad\AdApproval;
use App\Enums\Ad\AdStatus;
use App\Services\Ad\AdDeliveryService;
use App\Services\Ad\BangladeshAdBudget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\AdBuilderFixtures;
use Tests\TestCase;

class BangladeshAdBudgetTest extends TestCase
{
    use RefreshDatabase;

    public function test_schedule_waits_for_funds_and_keeps_deadline_on_late_activation(): void
    {
        config(['ads.bangladesh.delivery_enabled' => true]);
        $this->travelTo(Carbon::parse('2030-12-31 23:00:00', 'Asia/Dhaka'));
        $owner = AdBuilderFixtures::createUser('scheduled-advertiser');
        $wallet = $owner->wallet()->create(['wallet_number' => 'DH-SCHEDULE', 'balance' => 0, 'currency' => 'USD']);
        $budget = app(BangladeshAdBudget::class);
        $deadline = now()->addHours(2)->startOfHour();
        $ad = $owner->advertising()->create([
            'status' => AdStatus::PUBLISHED, 'approval' => AdApproval::PENDING,
            'country_code' => 'BD', 'billing_policy_version' => BangladeshAdBudget::VERSION,
            'price_per_view' => '0.01', 'daily_budget' => 5, 'total_budget' => 5, 'duration_days' => 1,
            'start_at' => now()->addMinutes(30), 'end_at' => $deadline,
        ]);

        $this->assertSame('in_review', $budget->scheduleStatus($ad));
        $budget->activate($ad, approve: true);
        $this->assertSame('insufficient_funds', $budget->scheduleStatus($ad->refresh()));
        $this->travel(1)->hour();
        $wallet->update(['balance' => 10]);
        $budget->activate($ad, approve: false);
        $budget->activate($ad, approve: true);
        $this->assertSame('running', $budget->scheduleStatus($ad->refresh()));
        $this->assertTrue($ad->end_at->eq($deadline));
        $this->assertEquals(5, $wallet->refresh()->balance->getAmount());

        $this->travelTo($deadline->copy()->subSecond());
        $this->assertTrue($budget->charge($ad));
        $this->travelTo($deadline);
        $this->assertFalse($budget->charge($ad));
        $budget->completeExpired();
        $budget->completeExpired();
        $this->assertSame('ended', $budget->scheduleStatus($ad->refresh()));
        $this->assertEquals(9.99, $wallet->refresh()->balance->getAmount());

        $expired = $ad->replicate(['funding_metadata', 'spent_budget', 'views_count']);
        $expired->status = AdStatus::PUBLISHED;
        $expired->approval = AdApproval::PENDING;
        $expired->save();
        $budget->activate($expired, approve: true);
        $this->assertNull($expired->fresh()->funding_metadata);
        $this->assertEquals(9.99, $wallet->refresh()->balance->getAmount());
    }

    public function test_automatic_window_is_based_on_the_funded_dhaka_day(): void
    {
        config(['ads.bangladesh.delivery_enabled' => true]);
        $this->travelTo(Carbon::parse('2030-12-31 23:59:00', 'Asia/Dhaka'));
        $owner = AdBuilderFixtures::createUser('automatic-advertiser');
        $wallet = $owner->wallet()->create(['wallet_number' => 'DH-AUTO', 'balance' => 0, 'currency' => 'USD']);
        $ad = $owner->advertising()->create([
            'status' => AdStatus::PUBLISHED, 'approval' => AdApproval::PENDING,
            'country_code' => 'BD', 'billing_policy_version' => BangladeshAdBudget::VERSION,
            'price_per_view' => '0.01', 'daily_budget' => 5, 'duration_days' => 2, 'total_budget' => 10,
        ]);
        $budget = app(BangladeshAdBudget::class);
        $budget->activate($ad, approve: true);
        $this->assertNull($ad->refresh()->start_at);
        $this->travel(2)->minutes();
        $wallet->update(['balance' => 10]);
        $budget->activate($ad, approve: false);
        $this->assertSame('2031-01-01 00:01', $ad->refresh()->start_at->setTimezone('Asia/Dhaka')->format('Y-m-d H:i'));
        $this->assertSame('2031-01-03 00:00', $ad->end_at->setTimezone('Asia/Dhaka')->format('Y-m-d H:i'));
    }

    public function test_charge_requires_trusted_country_and_obeys_daily_cap_and_delivery_idempotency(): void
    {
        config(['ads.bangladesh.delivery_enabled' => true]);
        $this->travelTo(Carbon::parse('2026-12-05 23:00:00', 'Asia/Dhaka'));
        $advertiser = AdBuilderFixtures::createUser('bd-advertiser');
        $ad = $advertiser->advertising()->create([
            'status' => AdStatus::PUBLISHED,
            'approval' => AdApproval::APPROVED,
            'country_code' => 'BD',
            'billing_policy_version' => BangladeshAdBudget::VERSION,
            'price_per_view' => '0.01',
            'daily_budget' => '0.01',
            'total_budget' => '0.02',
            'funding_metadata' => ['total_amount' => '0.02'],
            'placement_flags' => ['feed'],
            'start_at' => now()->subHour(),
            'end_at' => now()->addDays(2),
        ]);
        $ad->media()->create([
            'source_path' => 'ads/poster.jpg', 'type' => 'image', 'status' => 'processed',
            'disk' => 'public', 'mime' => 'image/jpeg', 'extension' => 'jpg', 'size' => 10,
        ]);
        $request = Request::create('/?placement=feed', 'POST', ['visible_ratio' => .5, 'visible_seconds' => 1],
            [], [], ['HTTP_CF_IPCOUNTRY' => 'BD']);
        $deliveries = app(AdDeliveryService::class);
        $first = $deliveries->create($ad, $request);
        $second = $deliveries->create($ad, $request);
        $this->travel(2)->seconds();

        try {
            $deliveries->markViewable($first, $request);
            $this->fail('An untrusted country header was accepted.');
        } catch (HttpException $error) {
            $this->assertSame(404, $error->getStatusCode());
        }
        $request->server->set('ZULORS_TRUSTED_COUNTRY', 'BD');
        $deliveries->markViewable($first, $request);
        $deliveries->markViewable($first, $request);

        try {
            $deliveries->markViewable($second, $request);
            $this->fail('The daily cap was exceeded.');
        } catch (HttpException $error) {
            $this->assertSame(409, $error->getStatusCode());
        }
        $this->assertSame(0.01, (float) $ad->fresh()->spent_budget);
        $this->assertDatabaseHas('ad_daily_spend', ['ad_id' => $ad->id, 'day' => '2026-12-05', 'spent_cents' => 1]);

        $this->travel(1)->hour();
        $next = $deliveries->create($ad, $request);
        $this->travel(2)->seconds();
        $deliveries->markViewable($next, $request);
        $this->assertSame(0.02, (float) $ad->fresh()->spent_budget);
        $this->assertSame(AdStatus::COMPLETED, $ad->fresh()->status);
        $this->assertDatabaseHas('ad_daily_spend', ['ad_id' => $ad->id, 'day' => '2026-12-06', 'spent_cents' => 1]);
        $this->assertSame(2, $ad->events()->where('event_type', 'billable_impression')->count());
    }
}
