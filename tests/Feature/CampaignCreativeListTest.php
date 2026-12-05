<?php

namespace Tests\Feature;

use App\Enums\Ad\AdApproval;
use App\Enums\Ad\AdStatus;
use App\Enums\Media\MediaStatus;
use App\Enums\User\UserRole;
use App\Http\Resources\Ad\AdResource;
use App\Livewire\Business\Ads\Upsert;
use App\Models\MediaPublication;
use App\Services\Ad\AdBuilderPersistence;
use App\Services\Ad\CampaignCreativeList;
use App\Services\Media\Cloudflare\R2DirectUploadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\AdBuilderFixtures;
use Tests\TestCase;

class CampaignCreativeListTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_batch_can_register_above_quota_and_keeps_a_per_file_identity(): void
    {
        Queue::fake();
        config(['media.publications.per_user_limit' => 1, 'media.publications.video_limit' => 1]);
        $storage = $this->mock(R2DirectUploadService::class);
        $storage->shouldReceive('isConfigured')->andReturnTrue();
        $storage->shouldReceive('createScopedObjectUpload')->once()->andReturn([
            'disk' => 'local', 'path' => 'campaign-video.mp4', 'upload_type' => 'single',
        ]);
        $storage->shouldReceive('publicationUploadConcurrency')->andReturn(1);
        $owner = AdBuilderFixtures::createUser('campaign-batch');
        $this->actingAs($owner);
        $editor = (string) Str::uuid();
        $legacyEditor = (string) Str::uuid();
        $legacy = $this->start($legacyEditor, (string) Str::uuid(), 'video', false);
        MediaPublication::whereKey($legacy['id'])->update(['status' => 'ready']);

        $ids = [];
        for ($number = 0; $number < 12; $number++) {
            $client = (string) Str::uuid();
            $upload = $this->start($editor, $client, 'video');
            $this->assertSame('queued', $upload['status']);
            $this->assertSame($upload['id'], $this->start($editor, $client, 'video')['id']);
            $ids[] = $upload['id'];
        }
        $this->assertCount(12, array_unique($ids));
        MediaPublication::whereKey($ids[0])->update(['status' => 'processing']);
        $base = route('business.ads.creative.staging', $editor);
        $client = MediaPublication::findOrFail($ids[1])->client_uid;
        $this->postJson($base.'/resume?client_uid='.$client, ['id' => $ids[1]])
            ->assertStatus(429)->assertJsonPath('code', 'video_capacity_full');
        $this->assertDatabaseHas('media_publications', ['id' => $ids[1], 'status' => 'queued']);
        $this->postJson($base.'/remove', ['client_uid' => $client])->assertOk();
        $this->assertDatabaseHas('media_publications', ['id' => $ids[1], 'status' => 'cancelled']);
        $this->assertDatabaseHas('media_publications', ['id' => $ids[0], 'status' => 'processing']);
        MediaPublication::whereKey($ids[0])->update(['status' => 'ready']);
        $nextClient = MediaPublication::findOrFail($ids[2])->client_uid;
        $this->postJson($base.'/resume?client_uid='.$nextClient, ['id' => $ids[2]])
            ->assertOk()->assertJsonPath('status', 'uploading');
        $this->assertDatabaseHas('media_publications', ['id' => $ids[2], 'status' => 'uploading']);
    }

    public function test_draft_retains_pending_media_and_submission_keeps_order_reels_and_legacy_fields(): void
    {
        Queue::fake();
        Storage::fake('public');
        $this->mock(R2DirectUploadService::class)->shouldReceive('isConfigured')->andReturnTrue();
        $owner = AdBuilderFixtures::createUser('campaign-ordered');
        $owner->wallet()->create(['wallet_number' => 'TEST-CREATIVE-ORDER', 'currency' => 'USD', 'balance' => 50]);
        $ad = $owner->advertising()->create(['status' => AdStatus::DRAFT]);
        $component = Livewire::actingAs($owner)->test(Upsert::class, ['adData' => $ad, 'upsertType' => 'create', 'manual' => true]);
        $editor = $component->get('editorToken');
        $photo = $this->start($editor, (string) Str::uuid(), 'image')['id'];
        $clip = $this->start($editor, (string) Str::uuid(), 'video')['id'];
        $secondClip = $this->start($editor, (string) Str::uuid(), 'video')['id'];
        $reel = $this->start($editor, (string) Str::uuid(), 'video')['id'];
        $this->ready($photo, 'image', 'campaign-photo.png');
        $this->ready($reel, 'video', 'campaign-reel.mp4', 640, 360);
        $this->ready($secondClip, 'video', 'campaign-second-clip.mp4');
        $manifest = ['items' => [
            ['id' => 'photo', 'upload_id' => $photo, 'reels_only' => false],
            ['id' => 'clip', 'upload_id' => $clip, 'reels_only' => false],
            ['id' => 'second-clip', 'upload_id' => $secondClip, 'reels_only' => false],
            ['id' => 'reel', 'upload_id' => $reel, 'reels_only' => true],
        ], 'reels_id' => 'reel'];
        $form = array_replace($component->get('formData'), [
            'title' => 'Ordered assets', 'content' => 'A campaign with multiple creative files',
            'cta_type' => 'VISIT_WEBSITE', 'cta_text' => 'Visit', 'target_url' => 'example.com',
            'total_budget' => 20, 'price_per_view' => .05, 'placement_flags' => ['feed', 'reels', 'sidebar'],
            'media_presentation' => ['reels' => ['x' => 20, 'y' => 60, 'approved' => true, 'asset' => str_repeat('0', 64)]],
        ]);
        $component->call('saveManualDraft', 6, 5, $component->get('savedVersion'), (string) Str::uuid(), [
            'name' => 'Batch draft', 'form' => $form, 'topics' => [], 'upload' => null, 'creatives' => $manifest,
        ])->assertHasNoErrors();
        $ad->refresh();
        $this->assertSame($manifest, $ad->creative_manifest);
        $this->assertSame([$photo, $clip, $secondClip, $reel], $ad->creative_upload_ids);
        $this->getJson(route('business.ads.creative.status', $ad).'?id='.$clip)
            ->assertOk()->assertJsonPath('id', $clip)->assertJsonPath('status', 'queued');

        $version = app(AdBuilderPersistence::class)->version($ad);
        $component = Livewire::test(Upsert::class, ['adData' => $ad, 'upsertType' => 'create', 'manual' => true])
            ->assertSet('creativeList', $manifest)
            ->call('prepareReview', $version)->assertHasErrors('creative');
        $this->ready($clip, 'video', 'campaign-clip.mp4');
        $reordered = $manifest;
        $reordered['items'] = [$manifest['items'][2], $manifest['items'][0], $manifest['items'][1], $manifest['items'][3]];
        $component->set('creativeList', $reordered)->call('prepareReview', $version)->assertHasErrors('formData.media_presentation');
        $reelMedia = CampaignCreativeList::readyMedia(MediaPublication::with('items')->findOrFail($reel));
        $component->set('formData.media_presentation.reels.asset', CampaignCreativeList::framingKey($reelMedia))
            ->call('prepareReview', $version)
            ->assertHasNoErrors()->call('confirmSave')->assertHasNoErrors()->assertRedirect();

        $ad->refresh();
        $this->assertSame(AdStatus::PUBLISHED, $ad->status);
        $this->assertSame('https://example.com', $ad->target_url);
        $this->assertSame(['campaign-second-clip.mp4', 'campaign-photo.png', 'campaign-clip.mp4'], $ad->campaignMedia()->pluck('source_path')->all());
        $this->assertSame('campaign-reel.mp4', $ad->reelsMedia->source_path);
        $feed = (new AdResource($ad))->toArray(Request::create('/?placement=feed'));
        $reels = (new AdResource($ad))->toArray(Request::create('/?placement=reels'));
        $sidebar = (new AdResource($ad))->toArray(Request::create('/?placement=sidebar'));
        $this->assertSame('video', $feed['media_type']);
        $this->assertSame(['video', 'image', 'video'], array_column($feed['creative_items'], 'type'));
        $this->assertStringEndsWith('campaign-photo.png', $feed['compact_media_url']);
        $this->assertSame($feed['compact_media_url'], $sidebar['compact_media_url']);
        $this->assertStringEndsWith('campaign-reel.mp4', $reels['placement_creative']['video_url']);
        $this->assertSame(20, $reels['media_presentation']['reels']['x']);

        $admin = AdBuilderFixtures::createUser('campaign-ordered-admin');
        $admin->update(['role' => UserRole::ADMIN]);
        $this->actingAs($admin)->get(route('admin.ads.show', $ad))
            ->assertOk()->assertSee('campaign-second-clip.mp4')->assertSee('campaign-reel.mp4');
        $this->post(route('admin.ads.approve', $ad))->assertRedirect();
        $this->assertSame(AdApproval::APPROVED, $ad->refresh()->approval);

        $this->actingAs(AdBuilderFixtures::createUser('campaign-ordered-viewer'))->withoutMiddleware();
        $this->getJson('/api/ads/ad?placement=feed')->assertOk()
            ->assertJsonPath('data.id', $ad->id)
            ->assertJsonPath('data.creative_items.0.source_url', $feed['creative_items'][0]['source_url']);
        $this->getJson('/api/ads/ad?placement=reels')->assertOk()
            ->assertJsonPath('data.placement_creative.video_url', $reels['placement_creative']['video_url'])
            ->assertJsonPath('data.media_presentation.reels.x', 20);
        $this->getJson('/api/ads/ad?placement=sidebar')->assertOk()
            ->assertJsonPath('data.compact_media_url', $sidebar['compact_media_url']);
    }

    private function start(string $editor, string $client, string $type, bool $append = true): array
    {
        return $this->postJson(route('business.ads.creative.staging', $editor).'/start', [
            'client_uid' => $client, 'type' => $type, 'append' => $append,
            'name' => $type === 'video' ? 'creative.mp4' : 'creative.png',
            'mime' => $type === 'video' ? 'video/mp4' : 'image/png', 'size' => 120,
        ])->assertOk()->json();
    }

    public function test_vertical_campaign_video_is_selected_automatically_without_crop_approval(): void
    {
        Queue::fake();
        Storage::fake('public');
        $this->mock(R2DirectUploadService::class)->shouldReceive('isConfigured')->andReturnTrue();
        $owner = AdBuilderFixtures::createUser('campaign-vertical');
        $owner->wallet()->create(['wallet_number' => 'TEST-CREATIVE-VERTICAL', 'currency' => 'USD', 'balance' => 50]);
        $this->actingAs($owner);
        $ad = $owner->advertising()->create(['status' => AdStatus::DRAFT]);
        $component = Livewire::test(Upsert::class, ['adData' => $ad, 'upsertType' => 'create', 'manual' => true]);
        $editor = $component->get('editorToken');
        $photo = $this->start($editor, (string) Str::uuid(), 'image')['id'];
        $clip = $this->start($editor, (string) Str::uuid(), 'video')['id'];
        $unused = $this->start($editor, (string) Str::uuid(), 'video')['id'];
        $this->ready($photo, 'image', 'vertical-companion.png');
        $this->ready($clip, 'video', 'vertical-main.mp4');
        $component->set('creativeList', ['items' => [
            ['id' => 'photo', 'upload_id' => $photo, 'reels_only' => false],
            ['id' => 'clip', 'upload_id' => $clip, 'reels_only' => false],
            ['id' => 'unused', 'upload_id' => $unused, 'reels_only' => true],
        ], 'reels_id' => null])->set('formData', array_replace($component->get('formData'), [
            'title' => 'Vertical campaign', 'content' => 'An image and a vertical clip for our campaign.',
            'cta_type' => 'NO_BUTTON', 'total_budget' => 20, 'price_per_view' => .05, 'placement_flags' => ['feed', 'reels'],
        ]))->call('prepareReview', $component->get('savedVersion'))->assertHasNoErrors()
            ->call('confirmSave')->assertHasNoErrors()->assertRedirect();

        $ad->refresh();
        $this->assertSame('vertical-companion.png', $ad->displayMedia()->source_path);
        $this->assertSame('vertical-main.mp4', $ad->reelsMedia->source_path);
        $this->assertNull($ad->media_presentation);
    }

    public function test_vertical_video_post_is_reviewed_and_snapshotted_without_crop_approval(): void
    {
        Queue::fake();
        Storage::fake('public');
        $owner = AdBuilderFixtures::createUser('campaign-boost-vertical');
        $owner->wallet()->create(['wallet_number' => 'TEST-BOOST-VERTICAL', 'currency' => 'USD', 'balance' => 50]);
        $post = $owner->posts()->create(['status' => 'active', 'type' => 'video', 'title' => 'Original post', 'content' => 'Original caption']);
        Storage::disk('public')->put('boost-video.mp4', 'fixture video');
        $source = $post->media()->create([
            'type' => 'video', 'status' => MediaStatus::PROCESSED, 'disk' => 'public', 'source_path' => 'boost-video.mp4',
            'mime' => 'video/mp4', 'extension' => 'mp4', 'metadata' => ['display_dimensions' => ['width' => 360, 'height' => 640]],
        ]);
        $ad = $owner->advertising()->create(['status' => AdStatus::DRAFT]);
        $component = Livewire::actingAs($owner)->test(Upsert::class, ['adData' => $ad, 'upsertType' => 'create', 'manual' => true]);
        $component->set('creativeList', ['items' => [], 'reels_id' => null])
            ->set('formData', array_replace($component->get('formData'), [
                'source_type' => 'post', 'source_post_id' => $post->id,
                'cta_type' => 'NO_BUTTON', 'total_budget' => 20, 'price_per_view' => .05, 'placement_flags' => ['feed', 'reels'],
            ]));
        $version = $component->get('savedVersion');
        $component->call('prepareReview', $version)->assertHasNoErrors();
        $post->update(['content' => 'Edited before confirmation']);
        $component->call('confirmSave')->assertHasErrors('save');
        $this->assertSame(AdStatus::DRAFT, $ad->fresh()->status);
        $component->call('prepareReview', $version)->assertHasNoErrors()->call('confirmSave')->assertHasNoErrors()->assertRedirect();

        $ad->refresh();
        $this->assertTrue($ad->reviewed_post_snapshot);
        $this->assertEquals($post->id, $ad->source_post_id);
        $this->assertSame('Edited before confirmation', $ad->content);
        $this->assertNotSame($source->id, $ad->reels_media_id);
        $this->assertSame($ad->displayMedia()->id, $ad->reelsMedia->id);
        Storage::disk('public')->assertExists($source->source_path);
    }

    private function ready(string $id, string $type, string $path, int $width = 360, int $height = 640): void
    {
        $upload = MediaPublication::findOrFail($id);
        Storage::disk('public')->put($path, 'creative content');
        $upload->items()->firstOrFail()->update(['status' => 'processed', 'output' => [
            'type' => $type, 'status' => MediaStatus::PROCESSED->value, 'disk' => 'public',
            'source_path' => $path, 'mime' => $type === 'video' ? 'video/mp4' : 'image/png',
            'metadata' => ['display_dimensions' => ['width' => $width, 'height' => $height]],
        ]]);
        $upload->update(['status' => 'ready']);
    }
}
