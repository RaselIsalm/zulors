<?php

namespace Tests\Feature;

use App\Enums\Ad\AdApproval;
use App\Enums\Ad\AdStatus;
use App\Enums\User\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AdBuilderFixtures;
use Tests\TestCase;

class AdminCampaignManagerTest extends TestCase
{
    use RefreshDatabase;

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
