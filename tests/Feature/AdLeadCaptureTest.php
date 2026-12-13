<?php

namespace Tests\Feature;

use App\Enums\Ad\AdApproval;
use App\Enums\Ad\AdStatus;
use App\Enums\Media\MediaStatus;
use App\Enums\Media\MediaType;
use App\Models\Ad;
use App\Models\AdDelivery;
use App\Models\AdEvent;
use App\Models\AdLead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Tests\Support\AdBuilderFixtures;
use Tests\TestCase;

class AdLeadCaptureTest extends TestCase
{
    use RefreshDatabase;

    public function test_lead_call_to_action_records_one_click_and_passes_its_delivery_to_the_form(): void
    {
        [, $ad] = $this->leadCampaign('lead-click-owner');
        $viewer = AdBuilderFixtures::createUser('lead-click-viewer');
        $delivery = $this->delivery($ad, 'user:'.$viewer->id);
        $ad->media()->create([
            'source_path' => "ads/creatives/{$ad->id}.jpg",
            'type' => MediaType::IMAGE,
            'status' => MediaStatus::PROCESSED,
            'disk' => 'public',
            'extension' => 'jpg',
            'mime' => 'image/jpeg',
            'size' => '100',
            'metadata' => [],
        ]);
        $url = "/api/ads/click/{$ad->id}?placement=feed&delivery_id={$delivery->delivery_id}";
        $formUrl = route('ads.leads.form', ['adId' => $ad->id, 'delivery_id' => $delivery->delivery_id]);

        $this->actingAs($viewer)->withoutMiddleware()->get($url)->assertRedirect($formUrl);
        $this->actingAs($viewer)->withoutMiddleware()->get($url)->assertRedirect($formUrl);

        $this->assertSame(1, AdEvent::query()->where('delivery_id', $delivery->delivery_id)->where('event_type', 'cta_click')->count());
        $this->assertSame(1, (int) $ad->fresh()->clicks_count);
        $this->assertNotNull($delivery->fresh()->cta_clicked_at);
    }

    public function test_lead_form_collects_consent_once_and_records_a_non_billable_campaign_result(): void
    {
        [$owner, $ad, $delivery] = $this->leadCampaign('lead-capture-owner');
        $formUrl = route('ads.leads.form', ['adId' => $ad->id, 'delivery_id' => $delivery->delivery_id]);

        $this->postJson("/api/ads/event/{$ad->id}", ['event_type' => 'lead'])->assertUnprocessable();
        $this->assertSame(0, AdEvent::query()->where('event_type', 'lead')->count());
        $this->get($formUrl)->assertOk()->assertSee('Name')->assertSee('Email')->assertSee('Privacy policy');
        $this->post(route('ads.leads.submit', $ad), [
            'delivery_id' => $delivery->delivery_id,
            'name' => 'Alex Example',
            'email' => 'ALEX@example.com',
            'phone' => '+1 555 0100',
            'consent' => '1',
        ])->assertRedirect($formUrl)->assertSessionHas('lead-submitted', true);

        $lead = AdLead::query()->firstOrFail();
        $this->assertSame('Alex Example', $lead->name);
        $this->assertSame('alex@example.com', $lead->email);
        $this->assertSame('+1 555 0100', $lead->phone);
        $this->assertNotSame('alex@example.com', DB::table('ad_leads')->value('email'));
        $this->assertSame(1, AdEvent::query()->where('event_type', 'lead')->count());
        $this->assertNotNull($delivery->fresh()->converted_at);
        $this->assertSame(0, $ad->events()->where('event_type', 'billable_impression')->count());

        $secondDelivery = $this->delivery($ad, $delivery->viewer_key);
        $this->post(route('ads.leads.submit', $ad), [
            'delivery_id' => $secondDelivery->delivery_id,
            'name' => 'Duplicate Example',
            'email' => 'duplicate@example.com',
            'consent' => '1',
        ])->assertRedirect(route('ads.leads.form', ['adId' => $ad->id, 'delivery_id' => $secondDelivery->delivery_id]));

        $this->assertSame(1, AdLead::query()->count());
        $this->assertSame(1, AdEvent::query()->where('event_type', 'lead')->count());
    }

    public function test_only_campaign_owner_can_view_export_or_delete_lead_details(): void
    {
        [$owner, $ad, $delivery] = $this->leadCampaign('lead-capture-private-owner');
        $this->post(route('ads.leads.submit', $ad), [
            'delivery_id' => $delivery->delivery_id,
            'name' => 'Private Example',
            'email' => 'private@example.com',
            'consent' => '1',
        ])->assertRedirect();

        $other = AdBuilderFixtures::createUser('lead-capture-other-owner');
        $this->actingAs($other)->get(route('business.ads.leads', $ad))->assertNotFound();

        $this->actingAs($owner)->get(route('business.ads.leads', $ad))
            ->assertOk()->assertSee('Private Example')->assertSee('private@example.com')->assertSee('Export CSV');
        $csv = $this->get(route('business.ads.leads', ['adId' => $ad->id, 'format' => 'csv']))
            ->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8')->assertStreamed();
        $this->assertStringContainsString('private@example.com', $csv->streamedContent());

        $this->post(route('business.ads.leads.delete', $ad))->assertRedirect(route('business.ads.leads', $ad));
        $this->assertSame(0, AdLead::query()->where('ad_id', $ad->id)->count());
        $this->assertSame(1, AdEvent::query()->where('event_type', 'lead')->count());
    }

    private function leadCampaign(string $username): array
    {
        $owner = AdBuilderFixtures::createUser($username);
        $ad = $owner->advertising()->create([
            'campaign_name' => 'Contact request campaign',
            'status' => AdStatus::PUBLISHED,
            'approval' => AdApproval::APPROVED,
            'approved_at' => now(),
            'objective' => 'lead',
            'source_type' => 'creative',
            'type' => 'image',
            'title' => 'Request a quote',
            'content' => 'Tell us how to reach you.',
            'cta_type' => 'SIGN_UP',
            'cta_text' => 'Sign Up',
            'destination_type' => 'lead_form',
            'total_budget' => 10,
            'placement_flags' => ['feed'],
        ]);
        $delivery = $this->delivery($ad, str_repeat('a', 64));

        return [$owner, $ad, $delivery];
    }

    private function delivery(Ad $ad, string $viewerKey): AdDelivery
    {
        return AdDelivery::query()->create([
            'delivery_id' => (string) Str::uuid(),
            'ad_id' => $ad->id,
            'viewer_key' => $viewerKey,
            'placement' => 'feed',
            'served_at' => now(),
        ]);
    }
}
