<?php

namespace Tests\Feature;

use App\Enums\Ad\AdStatus;
use App\Jobs\Media\CleanupPublication;
use App\Models\MediaPublication;
use App\Services\Media\Cloudflare\R2DirectUploadService;
use App\Services\Safety\SafetyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\AdBuilderFixtures;
use Tests\TestCase;

class AdCreativeStagingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config(['media.publications.enabled' => true]);
        $this->mock(R2DirectUploadService::class)->shouldReceive('isConfigured')->andReturnTrue();
        $this->actingAs(AdBuilderFixtures::createUser('staged-creative-owner'));
    }

    private function startCreative(string $editor, string $clientUid, string $type = 'image')
    {
        $name = $type === 'video' ? 'creative.mp4' : 'creative.png';

        return $this->postJson(route('business.ads.creative.staging', $editor).'/start', [
            'client_uid' => $clientUid,
            'type' => $type,
            'name' => $name,
            'mime' => $type === 'video' ? 'video/mp4' : 'image/png',
            'size' => 120,
            'duration_seconds' => $type === 'video' ? 5 : null,
        ]);
    }

    public function test_removing_staged_creative_cancels_it_and_releases_user_capacity(): void
    {
        config(['media.publications.per_user_limit' => 2]);
        $firstEditor = (string) Str::uuid();
        $firstClient = (string) Str::uuid();
        $secondEditor = (string) Str::uuid();
        $secondClient = (string) Str::uuid();
        $thirdEditor = (string) Str::uuid();
        $thirdClient = (string) Str::uuid();

        $firstId = $this->startCreative($firstEditor, $firstClient)->assertOk()->json('id');
        $secondId = $this->startCreative($secondEditor, $secondClient)->assertOk()->json('id');
        MediaPublication::whereKey($firstId)->update(['status' => 'ready']);
        MediaPublication::whereKey($secondId)->update(['status' => 'ready']);

        $this->startCreative($thirdEditor, $thirdClient)
            ->assertStatus(429)->assertJsonPath('code', 'user_capacity_full')->assertHeader('Retry-After', '60');

        $removeUrl = route('business.ads.creative.staging', $firstEditor).'/remove';
        $this->postJson($removeUrl, ['client_uid' => $firstClient])->assertOk()->assertJsonPath('cancelled', true);
        $this->postJson($removeUrl, ['client_uid' => $firstClient])->assertOk()->assertJsonPath('cancelled', true);
        $this->assertDatabaseHas('media_publications', ['id' => $firstId, 'status' => 'cancelled']);
        Queue::assertPushed(CleanupPublication::class);

        $this->startCreative($thirdEditor, $thirdClient)->assertOk();
        $this->assertDatabaseHas('media_publications', ['id' => $secondId, 'status' => 'ready']);
    }

    public function test_replacement_cleans_only_unattached_creatives_for_the_same_editor(): void
    {
        config(['media.publications.per_user_limit' => 2]);
        $editor = (string) Str::uuid();
        $firstClient = (string) Str::uuid();
        $firstId = $this->startCreative($editor, $firstClient)->assertOk()->json('id');
        $firstOtherEditor = (string) Str::uuid();
        $otherClient = (string) Str::uuid();
        $otherId = $this->startCreative($firstOtherEditor, $otherClient)->assertOk()->json('id');

        $replacementClient = (string) Str::uuid();
        $replacementId = $this->startCreative($editor, $replacementClient)->assertOk()->json('id');

        $this->assertDatabaseHas('media_publications', ['id' => $firstId, 'status' => 'cancelled']);
        $this->assertDatabaseHas('media_publications', ['id' => $otherId, 'status' => 'uploading']);
        $this->assertDatabaseHas('media_publications', ['id' => $replacementId, 'status' => 'uploading']);
        $this->startCreative((string) Str::uuid(), (string) Str::uuid())
            ->assertStatus(429)->assertJsonPath('code', 'user_capacity_full');
    }

    public function test_staged_cancellation_is_scoped_to_the_owner_and_does_not_cancel_attached_creatives(): void
    {
        $owner = auth()->user();
        $editor = (string) Str::uuid();
        $client = (string) Str::uuid();
        $uploadId = $this->startCreative($editor, $client)->assertOk()->json('id');
        $removeUrl = route('business.ads.creative.staging', $editor).'/remove';

        $this->actingAs(AdBuilderFixtures::createUser('another-staged-owner'))
            ->postJson($removeUrl, ['client_uid' => $client])->assertOk();
        $this->assertDatabaseHas('media_publications', ['id' => $uploadId, 'status' => 'uploading']);

        $this->actingAs($owner);
        $ad = $owner->advertising()->create(['status' => AdStatus::DRAFT]);
        $publication = MediaPublication::findOrFail($uploadId);
        $publication->payload = array_merge($publication->payload, ['ad_id' => $ad->id]);
        $publication->save();

        $this->postJson($removeUrl, ['client_uid' => $client])->assertConflict();
        $this->assertDatabaseHas('media_publications', ['id' => $uploadId, 'status' => 'uploading']);
    }

    public function test_video_capacity_backlog_and_safety_hold_return_distinct_codes(): void
    {
        config(['media.publications.per_user_limit' => 10, 'media.publications.video_limit' => 1]);
        $video = $this->startCreative((string) Str::uuid(), (string) Str::uuid(), 'video')->assertOk()->json('id');
        $this->startCreative((string) Str::uuid(), (string) Str::uuid(), 'video')
            ->assertStatus(429)->assertJsonPath('code', 'video_capacity_full');
        $this->startCreative((string) Str::uuid(), (string) Str::uuid(), 'image')->assertOk();

        config(['media.publications.video_limit' => 5]);
        $publication = MediaPublication::findOrFail($video);
        $publication->update(['status' => 'processing']);
        $publication->items()->first()->forceFill(['status' => 'processing', 'queued_at' => now()->subMinutes(30)])->save();
        $this->startCreative((string) Str::uuid(), (string) Str::uuid(), 'video')
            ->assertStatus(429)->assertJsonPath('code', 'video_backlog');

        app(SafetyService::class)->userSafety(auth()->user())->update(['frozen_until' => now()->addMinutes(5)]);
        $this->startCreative((string) Str::uuid(), (string) Str::uuid(), 'image')
            ->assertStatus(429)->assertJsonPath('code', 'publishing_paused');
    }
}
