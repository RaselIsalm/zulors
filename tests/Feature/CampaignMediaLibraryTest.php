<?php

namespace Tests\Feature;

use App\Enums\Ad\AdStatus;
use App\Models\Ad;
use App\Models\CampaignMediaBatch;
use App\Models\MediaPublication;
use App\Services\Ad\AdDeliveryService;
use App\Services\Ad\CampaignCreativeList;
use App\Services\Ad\CampaignCreativeAnalytics;
use App\Services\Ad\CampaignDeliverySchedule;
use App\Services\Media\Cloudflare\R2DirectUploadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Support\AdBuilderFixtures;
use Tests\TestCase;

final class CampaignMediaLibraryTest extends TestCase
{
    use RefreshDatabase;

    public function test_batch_registers_one_thousand_files_in_pages_and_is_idempotent_and_private(): void
    {
        config(['ads.campaign_media_library' => true]);
        $this->mock(R2DirectUploadService::class)->shouldReceive('isConfigured')->andReturnTrue();
        $owner = AdBuilderFixtures::createUser('library-owner');
        $other = AdBuilderFixtures::createUser('library-other');
        $root = route('business.ads.media-library');
        $token = (string) Str::uuid();
        $path = $root.'/batches/'.$token;
        $this->actingAs($owner)->postJson($root.'/batches', ['id' => $token])->assertOk();

        $files = [];
        for ($i = 0; $i < 25; $i++) $files[] = $this->descriptor($i);
        $registered = $this->postJson($path.'/files', ['files' => $files])->assertOk()->assertJsonCount(25, 'items');
        $first = $registered->json('items.0.id');
        $this->postJson($path.'/files', ['files' => $files])->assertOk()->assertJsonPath('items.0.id', $first);
        for ($page = 1; $page < 40; $page++) {
            $next = array_map($this->descriptor(...), range($page * 25, $page * 25 + 24));
            $this->postJson($path.'/files', ['files' => $next])->assertOk()->assertJsonCount(25, 'items');
        }
        $this->postJson($path.'/files', ['files' => [$this->descriptor(1000)]])->assertUnprocessable();
        $status = $this->getJson($path)->assertOk()->assertJsonPath('counts.queued', 1000)->assertJsonCount(25, 'items');
        $this->getJson($path.'?cursor='.urlencode($status->json('next_cursor')))->assertOk()->assertJsonCount(25, 'items');

        $this->actingAs($other)->getJson($path)->assertNotFound();
        $this->postJson($path.'/files/'.$first.'/resume')->assertNotFound();
        $this->actingAs($owner)->patchJson($path, ['state' => 'paused'])->assertOk();
        $this->postJson($path.'/files/'.$first.'/resume')->assertConflict();
        $this->patchJson($path, ['state' => 'cancelled'])->assertOk();
        $this->patchJson($path, ['state' => 'open'])->assertConflict();
        $this->assertDatabaseHas('media_publications', ['id' => $first, 'status' => 'cancelled']);
        $this->assertDatabaseCount('ads', 0);
    }

    public function test_library_asset_can_be_saved_and_submitted_without_transferring_ownership(): void
    {
        config(['ads.campaign_media_library' => true, 'ads.campaign_creative_delivery' => true]);
        $this->mock(R2DirectUploadService::class)->shouldReceive('isConfigured')->andReturnTrue();
        $owner = AdBuilderFixtures::createUser('library-advertiser');
        $this->actingAs($owner);
        $token = (string) Str::uuid();
        $root = route('business.ads.media-library');
        $this->postJson($root.'/batches', ['id' => $token])->assertOk();
        $path = $root.'/batches/'.$token;
        $registered = $this->postJson($path.'/files', ['files' => [$this->descriptor(1)]])->assertOk()->json('items.0.id');
        $batch = CampaignMediaBatch::where('token', $token)->firstOrFail();
        $media = $batch->media()->createQuietly([
            'type' => 'video', 'status' => 'processed', 'disk' => 'public', 'source_path' => 'library/example.mp4',
            'metadata' => ['dimensions' => ['width' => 720, 'height' => 1280]],
        ]);
        MediaPublication::whereKey($registered)->update(['status' => 'published',
            'published_at' => now(), 'campaign_library_media_id' => $media->id]);
        $this->patchJson($path, ['state' => 'cancelled'])->assertOk();
        $this->getJson($root)->assertOk()->assertJsonPath('items.0.asset.id', $media->id);

        $manifest = ['reels_id' => null, 'items' => [[
            'id' => Str::uuid()->toString(), 'library_id' => $registered, 'reels_only' => false, 'placements' => ['feed'],
        ]]];
        $list = app(CampaignCreativeList::class);
        $ad = Ad::create(['user_id' => $owner->id, 'status' => AdStatus::DRAFT]);
        $list->save($ad, '', $manifest, [], draft: true);
        $this->assertSame($registered, $ad->fresh()->creative_manifest['items'][0]['library_id']);
        $list->save($ad, '', $manifest, ['source_type' => 'creative', 'placement_flags' => ['feed']], draft: false);
        $ad = $ad->fresh();
        $this->assertTrue($ad->rotatesPlacementCreative('feed'));
        $this->assertSame($media->source_path, $ad->placementMedia('feed')->sole()->source_path);
        $this->assertNotSame($media->id, $ad->placementMedia('feed')->sole()->id);
        $this->assertDatabaseHas('media_publications', ['id' => $registered, 'status' => 'published',
            'campaign_library_media_id' => $media->id]);

        $viewer = AdBuilderFixtures::createUser('library-viewer');
        $request = Request::create('/api/ads?placement=feed');
        $request->setUserResolver(fn () => $viewer);
        $delivery = app(AdDeliveryService::class)->create($ad, $request);
        $this->assertSame($ad->placementMedia('feed')->sole()->id, $delivery->creative_asset_id);
        $this->assertSame($ad->approvedCreativeVersion(), $delivery->approved_creative_version);
        $this->assertSame($delivery->creative_asset_id, $ad->getRelation('deliveryAsset')->id);

        $delivery->update(['viewable_at' => now(), 'watch_time_seconds' => 3.2, 'cta_clicked_at' => now()]);
        $metrics = app(CampaignCreativeAnalytics::class)->forCampaign($ad, null)->sole();
        $this->assertSame('feed', $metrics->placement);
        $this->assertSame(1, (int) $metrics->viewable);
        $this->assertSame(1, (int) $metrics->clicks);
        $this->assertEquals(3.2, $metrics->watch_seconds);
    }

    public function test_delivery_window_uses_the_campaign_zone_and_excludes_the_end_boundary(): void
    {
        $ad = new Ad(['delivery_schedule' => ['days' => [1], 'from' => '08:00', 'until' => '10:00', 'zone' => 'Asia/Dhaka']]);
        $this->assertTrue(CampaignDeliverySchedule::allows($ad, Carbon::parse('2026-12-07 02:00:00 UTC')));
        $this->assertFalse(CampaignDeliverySchedule::allows($ad, Carbon::parse('2026-12-07 04:00:00 UTC')));
        $this->assertFalse(CampaignDeliverySchedule::allows($ad, Carbon::parse('2026-12-06 02:00:00 UTC')));
    }

    private function descriptor(int $index): array
    {
        return ['client_uid' => Str::uuid()->toString(), 'name' => "video-{$index}.mp4",
            'mime' => 'video/mp4', 'type' => 'video', 'size' => 1024 * 1024];
    }
}
