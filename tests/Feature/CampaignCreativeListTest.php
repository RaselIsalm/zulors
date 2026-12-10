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

    public function test_draft_retains_pending_gallery_media_and_submission_keeps_image_order(): void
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
        $secondPhoto = $this->start($editor, (string) Str::uuid(), 'image')['id'];
        $pendingPhoto = $this->start($editor, (string) Str::uuid(), 'image')['id'];
        $this->ready($photo, 'image', 'campaign-photo.png');
        $this->ready($secondPhoto, 'image', 'campaign-second-photo.png');
        $manifest = ['items' => [
            ['id' => 'photo', 'upload_id' => $photo, 'reels_only' => false],
            ['id' => 'second-photo', 'upload_id' => $secondPhoto, 'reels_only' => false],
            ['id' => 'pending-photo', 'upload_id' => $pendingPhoto, 'reels_only' => false],
        ], 'reels_id' => null];
        $form = array_replace($component->get('formData'), [
            'title' => 'Ordered assets', 'content' => 'A campaign with multiple creative files',
            'cta_type' => 'VISIT_WEBSITE', 'cta_text' => 'Visit', 'target_url' => 'example.com',
            'media_type' => 'image', 'total_budget' => 20, 'price_per_view' => .05, 'placement_flags' => ['feed', 'reels', 'sidebar'],
            'media_presentation' => ['reels' => ['x' => 20, 'y' => 60, 'approved' => true, 'asset' => str_repeat('0', 64)]],
        ]);
        $component->call('saveManualDraft', 6, 5, $component->get('savedVersion'), (string) Str::uuid(), [
            'name' => 'Batch draft', 'form' => $form, 'topics' => [], 'upload' => null, 'creatives' => $manifest,
        ])->assertHasNoErrors();
        $ad->refresh();
        $this->assertSame($manifest, $ad->creative_manifest);
        $this->assertSame([$photo, $secondPhoto, $pendingPhoto], $ad->creative_upload_ids);
        $this->getJson(route('business.ads.creative.status', $ad).'?id='.$pendingPhoto)
            ->assertOk()->assertJsonPath('id', $pendingPhoto)->assertJsonPath('status', 'queued');

        $version = app(AdBuilderPersistence::class)->version($ad);
        $component = Livewire::test(Upsert::class, ['adData' => $ad, 'upsertType' => 'create', 'manual' => true])
            ->assertSet('creativeList', $manifest)
            ->call('prepareReview', $version)->assertHasErrors('creative');
        $this->ready($pendingPhoto, 'image', 'campaign-pending-photo.png');
        $reordered = $manifest;
        $reordered['items'] = [$manifest['items'][1], $manifest['items'][0], $manifest['items'][2]];
        $component->set('creativeList', $reordered)
            ->call('prepareReview', $version)
            ->assertHasNoErrors()->call('confirmSave')->assertHasNoErrors()->assertRedirect();

        $ad->refresh();
        $this->assertSame(AdStatus::PUBLISHED, $ad->status);
        $this->assertSame('https://example.com', $ad->target_url);
        $this->assertSame(['campaign-second-photo.png', 'campaign-photo.png', 'campaign-pending-photo.png'], $ad->campaignMedia()->pluck('source_path')->all());
        $this->assertSame('campaign-second-photo.png', $ad->reelsMedia->source_path);
        $feed = (new AdResource($ad))->toArray(Request::create('/?placement=feed'));
        $sidebar = (new AdResource($ad))->toArray(Request::create('/?placement=sidebar'));
        $this->assertSame('image', $feed['media_type']);
        $this->assertSame(['image', 'image', 'image'], array_column($feed['creative_items'], 'type'));
        $this->assertStringEndsWith('campaign-second-photo.png', $feed['compact_media_url']);
        $this->assertSame($feed['compact_media_url'], $sidebar['compact_media_url']);
        $this->assertNull($ad->media_presentation);

        $admin = AdBuilderFixtures::createUser('campaign-ordered-admin');
        $admin->update(['role' => UserRole::ADMIN]);
        $this->actingAs($admin)->get(route('admin.ads.show', $ad))
            ->assertOk()->assertSee('campaign-second-photo.png')->assertSee('campaign-photo.png');
        $this->post(route('admin.ads.approve', $ad))->assertRedirect();
        $this->assertSame(AdApproval::APPROVED, $ad->refresh()->approval);

        $this->actingAs(AdBuilderFixtures::createUser('campaign-ordered-viewer'))->withoutMiddleware();
        $this->getJson('/api/ads/ad?placement=feed')->assertOk()
            ->assertJsonPath('data.id', $ad->id)
            ->assertJsonPath('data.creative_items.0.source_url', $feed['creative_items'][0]['source_url']);
        $this->getJson('/api/ads/ad?placement=sidebar')->assertOk()
            ->assertJsonPath('data.compact_media_url', $sidebar['compact_media_url'])
            ->assertJsonPath('data.creative_items', $feed['creative_items']);
        $this->getJson('/api/ads/ad?placement=reels')->assertOk()
            ->assertJsonPath('data.creative_items', $feed['creative_items']);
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
        $clip = $this->start($editor, (string) Str::uuid(), 'video')['id'];
        $second = $this->start($editor, (string) Str::uuid(), 'video')['id'];
        $unused = $this->start($editor, (string) Str::uuid(), 'video')['id'];
        $this->ready($clip, 'video', 'vertical-main.mp4');
        $this->ready($second, 'video', 'landscape-second.mp4', 640, 360);
        $component->set('creativeList', ['items' => [
            ['id' => 'clip', 'upload_id' => $clip, 'reels_only' => false],
            ['id' => 'second', 'upload_id' => $second, 'reels_only' => false],
            ['id' => 'unused', 'upload_id' => $unused, 'reels_only' => true],
        ], 'reels_id' => null])->set('formData', array_replace($component->get('formData'), [
            'title' => 'Vertical campaign', 'content' => 'A vertical video for our campaign.', 'media_type' => 'video',
            'cta_type' => 'NO_BUTTON', 'total_budget' => 20, 'price_per_view' => .05, 'placement_flags' => ['feed', 'reels', 'sidebar'],
        ]))->call('prepareReview', $component->get('savedVersion'))->assertHasNoErrors()
            ->call('confirmSave')->assertHasNoErrors()->assertRedirect();

        $ad->refresh();
        $this->assertSame('vertical-main.mp4', $ad->displayMedia()->source_path);
        $this->assertSame('vertical-main.mp4', $ad->reelsMedia->source_path);
        $this->assertNull($ad->media_presentation);
        foreach (['feed', 'reels', 'sidebar'] as $placement) {
            $this->assertSame(['vertical-main.mp4', 'landscape-second.mp4'], $ad->mediaForPlacement($placement)->pluck('source_path')->all());
        }

        $admin = AdBuilderFixtures::createUser('campaign-video-admin');
        $admin->update(['role' => UserRole::ADMIN]);
        $this->actingAs($admin)->post(route('admin.ads.approve', $ad))->assertRedirect();
        $this->assertSame(AdApproval::APPROVED, $ad->refresh()->approval);
        $viewer = AdBuilderFixtures::createUser('campaign-video-viewer');
        $this->actingAs($viewer)->withoutMiddleware();
        $delivery = $this->getJson('/api/ads/ad?placement=reels')->assertOk()
            ->assertJsonCount(2, 'data.creative_items')->json('data');
        $url = '/api/ads/deliveries/'.$delivery['delivery_id'].'/viewable';
        $visible = ['visible_ratio' => .6, 'visible_seconds' => 2, 'visible_creative_asset_id' => $delivery['creative_items'][1]['id']];
        $this->postJson($url, array_replace($visible, ['visible_creative_asset_id' => 99999]))->assertUnprocessable();
        $this->postJson($url, array_replace($visible, ['visible_seconds' => 1]))->assertUnprocessable();
        $this->postJson($url, $visible)->assertOk()->assertJsonPath('data.viewable', true);
        $this->postJson($url, array_replace($visible, ['visible_creative_asset_id' => $delivery['creative_items'][0]['id']]))->assertOk();
        $this->assertSame(1, $ad->events()->where('event_type', 'impression')->count());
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

    public function test_boosted_gallery_uses_the_reviewed_post_order_in_every_placement(): void
    {
        Storage::fake('public');
        $owner = AdBuilderFixtures::createUser('campaign-image-post');
        $post = $owner->posts()->create(['status' => 'active', 'type' => 'image', 'title' => 'Image post']);
        foreach (['second.png' => 2, 'first.png' => 1] as $path => $order) {
            Storage::disk('public')->put($path, 'image data');
            $post->media()->create(['type' => 'image', 'status' => MediaStatus::PROCESSED, 'disk' => 'public',
                'source_path' => $path, 'order' => $order, 'mime' => 'image/png', 'extension' => 'png']);
        }
        $ad = $owner->advertising()->create(['status' => AdStatus::DRAFT]);
        $builder = Livewire::actingAs($owner)->test(Upsert::class, ['adData' => $ad, 'upsertType' => 'create', 'manual' => true]);
        $builder->set('creativeList', ['items' => [], 'reels_id' => null])
            ->set('formData', array_replace($builder->get('formData'), [
                'source_type' => 'post', 'source_post_id' => $post->id, 'cta_type' => 'NO_BUTTON',
                'total_budget' => 20, 'price_per_view' => .05, 'placement_flags' => ['feed', 'reels', 'sidebar'],
            ]))->call('prepareReview', $builder->get('savedVersion'))->assertHasNoErrors()
            ->call('confirmSave')->assertHasNoErrors()->assertRedirect();
        $ad->refresh();
        $this->assertTrue($ad->reviewed_post_snapshot);
        $this->assertSame([1, 2], $ad->mediaForPlacement('reels')->pluck('order')->all());
        foreach (['feed', 'sidebar'] as $placement) {
            $this->assertSame($ad->mediaForPlacement('reels')->modelKeys(), $ad->mediaForPlacement($placement)->modelKeys());
        }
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
