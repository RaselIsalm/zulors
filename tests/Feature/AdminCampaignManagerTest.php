<?php

namespace Tests\Feature;

use App\Enums\Ad\AdApproval;
use App\Enums\Ad\AdStatus;
use App\Enums\Ad\CampaignStatus;
use App\Enums\User\UserRole;
use App\Models\Ad;
use App\Models\User;
use App\Services\Ad\FixedViewCampaignBudget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AdBuilderFixtures;
use Tests\TestCase;

class AdminCampaignManagerTest extends TestCase
{
    use RefreshDatabase;

    public function test_bulk_approval_only_decides_selected_campaigns_and_reports_delivery_status(): void
    {
        $admin = AdBuilderFixtures::createUser('bulk-admin');
        $admin->update(['role' => UserRole::ADMIN]);
        $owner = AdBuilderFixtures::createUser('bulk-owner');
        $wallet = $owner->wallet()->create(['wallet_number' => 'BULKOWNER', 'balance' => 20, 'currency' => 'USD']);
        $unfundedOwner = AdBuilderFixtures::createUser('bulk-unfunded');
        $active = $this->pendingCampaign($owner);
        $scheduled = $this->pendingCampaign($owner, ['start_at' => now()->addDay()]);
        $unselected = $this->pendingCampaign($owner);
        $unfunded = $this->pendingCampaign($unfundedOwner);
        $unavailable = $this->pendingCampaign($owner, creative: false);
        $stale = $this->pendingCampaign($owner);
        $items = array_map($this->reviewItem(...), [$active, $scheduled, $unfunded, $unavailable, $stale]);
        $stale->recordCampaignActivity('submitted');

        $this->actingAs($admin)->post(route('admin.ads.bulk-approve'), ['items' => $items, 'search' => 'Bulk'])
            ->assertRedirect(route('admin.ads.index', ['type' => 'in_review', 'search' => 'Bulk']))
            ->assertSessionHas('campaignBulkResults.active', 1)
            ->assertSessionHas('campaignBulkResults.scheduled', 1)
            ->assertSessionHas('campaignBulkResults.waiting', 1)
            ->assertSessionHas('campaignBulkResults.items.0.kind', 'skipped')
            ->assertSessionHas('campaignBulkResults.items.1.id', $stale->id);

        $this->assertSame(CampaignStatus::ACTIVE, $active->fresh()->campaign_status);
        $this->assertSame(CampaignStatus::SCHEDULED, $scheduled->fresh()->campaign_status);
        $this->assertEquals($admin->id, $active->fresh()->approved_by);
        $this->assertSame(AdApproval::APPROVED, $unfunded->fresh()->approval);
        $this->assertSame('insufficient_funds', $unfunded->fresh()->pause_reason);
        foreach ([$unselected, $unavailable, $stale] as $ad) {
            $this->assertSame(CampaignStatus::IN_REVIEW, $ad->fresh()->campaign_status);
        }
        $this->assertEquals(0, $wallet->fresh()->balance->getAmount());
        $this->assertSame(2, $owner->notifications()->count());
        $this->assertSame(1, $unfundedOwner->notifications()->count());

        $other = AdBuilderFixtures::createUser('bulk-second-admin');
        $other->update(['role' => UserRole::ADMIN]);
        $this->actingAs($other)->post(route('admin.ads.bulk-approve'), ['items' => $items])
            ->assertSessionHas('campaignBulkResults.active', 0)
            ->assertSessionHas('campaignBulkResults.items.0.kind', 'skipped');
        $this->assertEquals($admin->id, $active->fresh()->approved_by);
        $this->assertSame(2, $owner->notifications()->count());
        $this->assertSame(1, $unfundedOwner->notifications()->count());
    }

    public function test_bulk_approval_requires_admin_and_valid_items_before_making_changes(): void
    {
        $owner = AdBuilderFixtures::createUser('bulk-validation-owner');
        $admin = AdBuilderFixtures::createUser('bulk-validation-admin');
        $admin->update(['role' => UserRole::ADMIN]);
        $ad = $this->pendingCampaign($owner);
        $item = $this->reviewItem($ad);
        $url = route('admin.ads.bulk-approve');

        $this->actingAs($owner)->postJson($url, ['items' => [$item]])->assertRedirect(route('admin.auth.login'));
        $this->actingAs($admin)->postJson($url, ['items' => []])->assertUnprocessable();
        $this->postJson($url, ['items' => [$item, $item]])->assertUnprocessable();
        $this->postJson($url, ['items' => array_fill(0, 11, $item)])->assertUnprocessable();
        $this->postJson($url, ['items' => [array_replace($item, ['version' => 'invalid'])]])->assertUnprocessable();
        $this->assertSame(CampaignStatus::IN_REVIEW, $ad->fresh()->campaign_status);
    }

    private function pendingCampaign(User $owner, array $attributes = [], bool $creative = true): Ad
    {
        $ad = $owner->advertising()->create($attributes + [
            'campaign_name' => 'Bulk approval fixture', 'source_type' => 'creative',
            'status' => AdStatus::PUBLISHED, 'approval' => AdApproval::PENDING,
            'total_budget' => 10, 'daily_budget' => 4, 'price_per_view' => .01, 'price_per_click' => .05,
            'billing_policy_version' => FixedViewCampaignBudget::HYBRID_VERSION,
            'placement_flags' => ['feed'],
        ]);
        if ($creative) {
            $ad->media()->create(['type' => 'image', 'status' => 'processed', 'disk' => 'public', 'source_path' => 'bulk.jpg']);
        }

        return $ad;
    }

    private function reviewItem(Ad $ad): array
    {
        return ['id' => $ad->id, 'version' => $ad->reviewSubmissionVersion()];
    }

    public function test_admin_campaign_detail_shows_headline_and_full_multiline_copy(): void
    {
        $owner = AdBuilderFixtures::createUser('admin-copy-owner');
        $admin = AdBuilderFixtures::createUser('admin-copy-reviewer');
        $admin->update(['role' => UserRole::ADMIN]);
        $campaign = $owner->advertising()->create([
            'campaign_name' => 'Campaign with readable copy',
            'title' => 'A clear headline for review',
            'content' => "First caption line.\nSecond caption line.",
            'status' => AdStatus::PUBLISHED,
            'approval' => AdApproval::PENDING,
        ]);

        $this->actingAs($admin)->get(route('admin.ads.show', $campaign))
            ->assertOk()
            ->assertSee('Campaign creative')
            ->assertSee('rounded-2xl border border-bord-pr bg-bg-pr p-4 text-lab-pr md:grid-cols-2 md:p-5', false)
            ->assertSee('bg-bg-sc p-4', false)
            ->assertSee('text-sm font-medium text-lab-sc', false)
            ->assertSee('font-semibold leading-snug text-lab-pr', false)
            ->assertSee('Headline')
            ->assertSee('A clear headline for review')
            ->assertSee('Content')
            ->assertSee('First caption line.')
            ->assertSee('Second caption line.')
            ->assertSee('Approve Ad')
            ->assertSee('Request changes')
            ->assertSee('Reject Ad')
            ->assertSee('x-on:click="close(); approveAd()"', false)
            ->assertSee('x-on:click="close(); requestChangesAd()"', false)
            ->assertSee('x-on:click="close(); rejectAd()"', false)
            ->assertSee('id="approve-campaign-form-'.$campaign->id.'"', false);
    }

    public function test_admin_status_tabs_only_show_campaigns_in_the_selected_lifecycle_state(): void
    {
        $owner = AdBuilderFixtures::createUser('admin-campaign-owner');
        $admin = AdBuilderFixtures::createUser('admin-campaign-reviewer');
        $admin->update(['role' => UserRole::ADMIN]);
        $this->actingAs($admin);

        $campaigns = [
            'draft' => ['name' => 'Filter case draft', 'attributes' => ['status' => AdStatus::DRAFT]],
            'in_review' => ['name' => 'Filter case review', 'attributes' => [
                'status' => AdStatus::PUBLISHED, 'approval' => AdApproval::PENDING,
            ]],
            'active' => ['name' => 'Filter case active', 'attributes' => [
                'status' => AdStatus::PUBLISHED, 'approval' => AdApproval::APPROVED,
                'start_at' => now()->subMinute(), 'end_at' => now()->addDay(),
            ]],
            'scheduled' => ['name' => 'Filter case scheduled', 'attributes' => [
                'status' => AdStatus::PUBLISHED, 'approval' => AdApproval::APPROVED,
                'start_at' => now()->addDay(), 'end_at' => now()->addDays(2),
            ]],
            'paused' => ['name' => 'Filter case paused', 'attributes' => [
                'status' => AdStatus::PAUSED, 'approval' => AdApproval::APPROVED, 'pause_reason' => 'admin_pause',
            ]],
            'needs_attention' => ['name' => 'Filter case attention', 'attributes' => [
                'status' => AdStatus::PAUSED, 'approval' => AdApproval::REJECTED, 'rejection_reason' => 'Review required',
            ]],
            'completed' => ['name' => 'Filter case completed', 'attributes' => [
                'status' => AdStatus::COMPLETED, 'approval' => AdApproval::APPROVED,
            ]],
            'archived' => ['name' => 'Filter case archived', 'attributes' => [
                'status' => AdStatus::PAUSED, 'approval' => AdApproval::APPROVED, 'archived_at' => now(),
            ]],
        ];

        foreach ($campaigns as $campaign) {
            $owner->advertising()->create(array_merge([
                'campaign_name' => $campaign['name'],
                'total_budget' => 20,
            ], $campaign['attributes']));
        }

        foreach ($campaigns as $type => $campaign) {
            $response = $this->get(route('admin.ads.index', ['type' => $type]));
            $response->assertOk()->assertSee($campaign['name']);

            foreach ($campaigns as $otherType => $otherCampaign) {
                if ($otherType !== $type) {
                    $response->assertDontSee($otherCampaign['name']);
                }
            }
        }

        $allCampaigns = $this->get(route('admin.ads.index'));
        $allCampaigns->assertOk();
        foreach ($campaigns as $campaign) {
            $allCampaigns->assertSee($campaign['name']);
        }
    }
}
