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
