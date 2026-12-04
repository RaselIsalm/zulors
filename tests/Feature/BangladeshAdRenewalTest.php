<?php

namespace Tests\Feature;

use App\Constants\Notifications;
use App\Enums\Ad\AdApproval;
use App\Enums\Ad\AdStatus;
use App\Models\Ad;
use App\Models\User;
use App\Services\Ad\BangladeshAdBudget;
use App\Services\Ad\BangladeshAdRenewal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\AdBuilderFixtures;
use Tests\TestCase;

class BangladeshAdRenewalTest extends TestCase
{
    use RefreshDatabase;

    private BangladeshAdBudget $budget;
    private BangladeshAdRenewal $renewal;

    protected function setUp(): void
    {
        parent::setUp();
        config(['ads.bangladesh.renewal_enabled' => true, 'ads.bangladesh.delivery_enabled' => true]);
        $this->travelTo(Carbon::parse('2031-01-01 10:00', 'Asia/Dhaka'));
        $this->budget = app(BangladeshAdBudget::class);
        $this->renewal = app(BangladeshAdRenewal::class);
    }

    private function advertiser(int $cash): User
    {
        $user = AdBuilderFixtures::createUser('renewal-advertiser');
        $user->wallet()->create(['wallet_number' => 'BD-RENEW-TEST', 'balance' => $cash, 'currency' => 'USD']);
        return $user;
    }

    private function campaign(User $owner, bool $renew = true): Ad
    {
        $ad = $owner->advertising()->create([
            'status' => AdStatus::PUBLISHED, 'approval' => AdApproval::PENDING, 'title' => 'Dhaka campaign',
            'country_code' => 'BD', 'billing_policy_version' => BangladeshAdBudget::VERSION,
            'price_per_view' => '0.01', 'daily_budget' => 5, 'duration_days' => 2, 'total_budget' => 10,
            'placement_flags' => ['feed'], 'renew_once' => $renew,
        ]);
        $ad->media()->create([
            'source_path' => 'ads/campaign.jpg', 'type' => 'image', 'status' => 'processed',
            'disk' => 'public', 'mime' => 'image/jpeg', 'extension' => 'jpg', 'size' => 15,
        ]);
        $this->budget->activate($ad, approve: true);
        return $ad->fresh();
    }

    public function test_prepared_renewal_sets_contiguous_window_once_and_refunds_each_period_once(): void
    {
        $owner = $this->advertiser(20);
        $ad = $this->campaign($owner);
        $firstEnd = $ad->end_at->copy();
        $this->travelTo($firstEnd->copy()->subMinutes(5));
        $this->renewal->runDue();
        $this->renewal->runDue();
        $ad->refresh();

        $this->assertSame('reserved', $ad->renewal_outcome);
        $this->assertTrue($ad->renewal_at->eq($firstEnd));
        $this->assertSame('2031-01-05 00:00', $ad->end_at->copy()->setTimezone('Asia/Dhaka')->format('Y-m-d H:i'));
        $this->assertSame(2, (int) $ad->duration_days);
        $this->assertEquals(20, $ad->total_budget);
        $this->assertEquals(0, $owner->wallet->refresh()->balance->getAmount());
        $this->assertTrue($this->budget->charge($ad));

        $this->travelTo($firstEnd);
        $this->budget->completeExpired();
        $this->assertSame(AdStatus::PUBLISHED, $ad->refresh()->status);
        $this->assertTrue($this->budget->charge($ad));
        $this->assertDatabaseHas('ad_daily_spend', ['ad_id' => $ad->id, 'day' => '2031-01-02', 'spent_cents' => 1]);
        $this->assertDatabaseHas('ad_daily_spend', ['ad_id' => $ad->id, 'day' => '2031-01-03', 'spent_cents' => 1]);

        $this->travelTo($ad->end_at->copy());
        $this->budget->completeExpired();
        $this->renewal->runDue();
        $this->budget->completeExpired();
        $this->assertSame(AdStatus::COMPLETED, $ad->refresh()->status);
        $this->assertEquals(19.98, $owner->wallet->refresh()->balance->getAmount());
        $this->assertEquals(19.98, $ad->funding_metadata['refunded_amount']);
    }

    public function test_two_campaigns_can_only_reserve_the_remaining_funds_once(): void
    {
        $owner = $this->advertiser(30);
        $first = $this->campaign($owner);
        $second = $this->campaign($owner);

        $this->travelTo($first->end_at->copy()->subMinutes(3));
        $this->renewal->runDue();
        $this->assertSame(['reserved', 'insufficient_funds'], [$first->fresh()->renewal_outcome, $second->fresh()->renewal_outcome]);
        $this->assertEquals(0, $owner->wallet->refresh()->balance->getAmount());
        $owner->wallet->update(['balance' => 10]);
        $this->renewal->runDue();
        $this->assertSame('insufficient_funds', $second->fresh()->renewal_outcome);
        $this->assertEquals(10, $owner->wallet->refresh()->balance->getAmount());
    }

    public function test_paused_campaign_is_not_funded_even_with_available_cash(): void
    {
        $owner = $this->advertiser(20);
        $ad = $this->campaign($owner);
        $ad->update(['status' => AdStatus::PAUSED]);
        $this->travelTo($ad->end_at->copy()->subMinute());

        $this->renewal->runDue();
        $this->assertSame('not_eligible', $ad->fresh()->renewal_outcome);
        $this->assertEquals(10, $owner->wallet->refresh()->balance->getAmount());
        $this->assertNull($ad->fresh()->renewal_at);
    }

    public function test_warning_is_sent_once_and_paused_disabled_and_missed_campaigns_do_not_renew(): void
    {
        $owner = $this->advertiser(40);
        $paused = $this->campaign($owner);
        $disabled = $this->campaign($owner);
        $missed = $this->campaign($owner);
        $default = $this->campaign($owner, renew: false);
        $deadline = $missed->end_at->copy();

        $this->travelTo($deadline->copy()->subHour());
        $this->renewal->runDue();
        $this->renewal->runDue();
        $this->assertSame(3, $owner->notifications()->where('type', Notifications::AD_RENEWAL_FUNDS_LOW)->count());
        $this->renewal->disable($disabled);
        $paused->update(['status' => AdStatus::PAUSED]);

        $this->travelTo($deadline->copy()->subMinute());
        $this->assertTrue($missed->fresh()->renew_once);
        config(['ads.bangladesh.renewal_enabled' => false]);
        $this->renewal->runDue();
        config(['ads.bangladesh.renewal_enabled' => true]);
        $this->travelTo($deadline);
        $this->renewal->runDue();
        $this->budget->completeExpired();

        $this->assertSame('disabled', $disabled->fresh()->renewal_outcome);
        $this->assertSame('missed', $missed->fresh()->renewal_outcome);
        $this->assertSame(AdStatus::COMPLETED, $paused->fresh()->status);
        $this->assertNull($default->fresh()->renewal_outcome);
        $this->assertEquals(40, $owner->wallet->refresh()->balance->getAmount());
    }
}
