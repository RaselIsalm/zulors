<?php

namespace Tests\Feature;

use App\Enums\Ad\AdStatus;
use App\Jobs\Media\ProcessAdCreative;
use App\Services\Ad\AdBuilderPersistence;
use App\Services\Ad\AdCreativeTransfer;
use App\Services\Media\Cloudflare\R2DirectUploadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\AdBuilderFixtures;
use Tests\TestCase;

class AdCreativeReplacementTest extends TestCase
{
    use RefreshDatabase;

    public function test_retries_and_stale_requests_do_not_displace_the_latest_creative(): void
    {
        Queue::fake();
        config(['media.publications.enabled' => true]);
        $this->mock(R2DirectUploadService::class)->shouldReceive('isConfigured')->andReturnTrue();
        $owner = AdBuilderFixtures::createUser('creative-replacement');
        $this->actingAs($owner);
        $ad = $owner->advertising()->create(['status' => AdStatus::DRAFT]);
        $endpoint = route('business.ads.creative.status', $ad->id);
        $file = ['client_uid' => (string) Str::uuid(), 'type' => 'video', 'name' => 'first.mp4',
            'mime' => 'video/mp4', 'size' => 1073741824, 'duration_seconds' => 30];

        $first = $this->postJson($endpoint.'/start', $file)->assertOk()
            ->assertJsonPath('client_uid', $file['client_uid'])->json('id');
        $ad->update(['creative_submitted_at' => now()]);
        $this->postJson($endpoint.'/remove', ['id' => $first])->assertConflict();
        \Livewire\Livewire::actingAs($owner)->test(\App\Livewire\Business\Ads\Upsert::class, [
            'adData' => $ad->fresh(), 'upsertType' => 'create',
        ])->call('cancelSubmission')->assertHasNoErrors();
        $version = app(AdBuilderPersistence::class)->version($ad->fresh());

        $this->postJson($endpoint.'/remove', ['id' => $first])->assertOk()
            ->assertJsonPath('id', null)->assertJsonPath('submitted', false);
        $this->assertSame($version, app(AdBuilderPersistence::class)->version($ad->fresh()));
        $this->postJson($endpoint.'/remove', ['id' => $first])->assertOk()->assertJsonPath('id', null);

        $replacement = array_replace($file, ['client_uid' => (string) Str::uuid(), 'name' => 'replacement.mp4']);
        $second = $this->postJson($endpoint.'/start', $replacement)->assertOk()->json('id');
        $this->postJson($endpoint.'/start', $replacement)->assertOk()->assertJsonPath('id', $second);
        $this->postJson($endpoint.'/start', $file + ['replaces' => $first])->assertConflict();
        $this->postJson($endpoint.'/remove', ['id' => $first])->assertConflict();
        $this->postJson($endpoint.'/complete', ['id' => $first, 'generation' => 1, 'parts' => []])->assertConflict();

        (new ProcessAdCreative($first, 1))->handle(app(AdCreativeTransfer::class), app(R2DirectUploadService::class));
        $this->getJson($endpoint)->assertOk()->assertJsonPath('id', $second)->assertJsonPath('submitted', false);
        $this->assertDatabaseHas('media_publications', ['id' => $first, 'status' => 'cancelled']);
        $this->assertFalse($ad->media()->exists());

        try {
            app(AdBuilderPersistence::class)->save($ad, ['status' => AdStatus::PUBLISHED, 'source_type' => 'creative'],
                $version, [], false, false, expectedUploadId: $first);
            $this->fail('A stale review was allowed to publish.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('creative', $error->errors());
        }
        $this->assertSame($second, $ad->fresh()->creative_upload_id);
        $this->assertSame(AdStatus::DRAFT, $ad->fresh()->status);
    }
}
