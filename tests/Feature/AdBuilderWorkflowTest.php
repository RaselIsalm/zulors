<?php

namespace Tests\Feature;

use App\Enums\Ad\{AdApproval, AdStatus};
use App\Enums\Media\{MediaStatus, MediaType};
use App\Livewire\Business\Ads\Upsert;
use App\Models\{Ad, MediaPublication, User};
use App\Jobs\Media\ProcessAdCreative;
use App\Services\Ad\AdCreativeTransfer;
use App\Services\Media\Cloudflare\R2DirectUploadService;
use App\Services\Media\Publication\MediaEncodingProfile;
use App\Services\Ad\AdCreativeUpload;
use App\Services\Filesystem\RoundRobin\RoundRobinService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\AdBuilderFixtures;
use Tests\TestCase;

class AdBuilderWorkflowTest extends TestCase
{
    use RefreshDatabase;
    private User $owner;
    private Ad $ad;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('local');
        $this->owner = AdBuilderFixtures::createUser('ad-builder-owner');
        $this->ad = $this->owner->advertising()->create(['status' => AdStatus::DRAFT]);
        $this->mock(RoundRobinService::class)->shouldReceive('getNextDisk')->andReturn('public');
    }

    private function builder(string $mode = 'create')
    {
        return Livewire::actingAs($this->owner)->test(Upsert::class, ['adData' => $this->ad, 'upsertType' => $mode]);
    }

    private function review($component)
    {
        for ($step = 1; $step <= 5; $step++) $component->call('nextStep')->assertHasNoErrors();
        return $component->call('requestConfirmation')->assertSet('confirming', true);
    }

    private function existingMedia(): void
    {
        Storage::disk('public')->put('ads/original.jpg', 'original');
        $this->ad->media()->create(['source_path' => 'ads/original.jpg', 'type' => MediaType::IMAGE,
            'status' => MediaStatus::PROCESSED, 'disk' => 'public', 'mime' => 'image/jpeg', 'extension' => 'jpg', 'size' => 8]);
    }

    private function validBuilder(string $mode = 'create')
    {
        $this->existingMedia();
        return $this->builder($mode)->set('formData.title', 'A clear campaign headline')
            ->set('formData.content', 'A useful offer for our community.')
            ->set('formData.cta_type', 'NO_BUTTON')->set('formData.total_budget', 20)->set('formData.price_per_view', .05);
    }

    public function test_bangladesh_draft_uses_server_owned_rate_and_calculates_total_and_end(): void
    {
        config(['ads.bangladesh.builder_enabled' => true]);
        $this->builder()->set('formData.daily_budget', '10.25')
            ->set('formData.duration_days', 3)
            ->set('formData.schedule_mode', 'scheduled')->set('formData.start_date', '2026-12-05')->set('formData.start_time', '10:00')
            ->set('formData.price_per_view', 0.75)
            ->set('formData.total_budget', 1)
            ->set('targetTopicChips', ['business', 'social media'])
            ->call('saveDraft')->assertHasNoErrors();

        $saved = $this->ad->fresh();
        $this->assertSame('BD', $saved->country_code);
        $this->assertSame(0.01, (float) $saved->price_per_view);
        $this->assertSame(30.75, (float) $saved->total_budget);
        $this->assertSame('2026-12-08 00:00', $saved->end_at->setTimezone('Asia/Dhaka')->format('Y-m-d H:i'));
        $this->assertSame(['business', 'social media'], $saved->target_topics);
        $this->builder()->set('targetTopicChips', [])->call('saveDraft')->assertHasNoErrors();
        $this->assertSame([], $this->ad->fresh()->target_topics);
    }

    public function test_dhaka_clock_is_a_preview_and_expired_schedule_requires_a_new_time(): void
    {
        config(['ads.bangladesh.builder_enabled' => true]);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-31 18:01:00', 'UTC'));
        $component = $this->validBuilder()->set('formData.daily_budget', 10);
        $component->assertSeeHtml('data-ad-schedule-now="2027-01-01T00:01"')
            ->assertSet('formData.schedule_mode', 'automatic')
            ->call('saveDraft')->assertHasNoErrors();
        $this->assertNull($this->ad->fresh()->start_at);
        $this->assertNull($this->ad->fresh()->end_at);
        for ($step = 1; $step <= 4; $step++) $component->call('nextStep')->assertHasNoErrors();
        $component->set('formData.schedule_mode', 'scheduled')
            ->set('formData.start_date', '2027-01-01')->set('formData.start_time', '00:00')
            ->call('nextStep')->assertHasErrors('formData.start_time')->assertSet('currentStep', 5);
        $component->set('formData.start_time', '00:15')->set('formData.duration_days', 4)
            ->call('nextStep')->assertHasNoErrors()->assertSet('currentStep', 6)
            ->call('requestConfirmation')->assertSet('confirming', true);
        $this->travel(15)->minutes();
        $component->call('confirmSave')->assertHasErrors('formData.start_time')->assertSet('currentStep', 5);
    }

    public function test_duration_has_one_input_and_renewal_is_opt_in_and_persists(): void
    {
        config(['ads.bangladesh.builder_enabled' => true, 'ads.bangladesh.renewal_controls_enabled' => true]);
        $component = $this->validBuilder()->set('formData.daily_budget', 10)->set('formData.duration_days', 4)
            ->assertSet('formData.renew_once', false);
        $this->assertSame(1, substr_count($component->html(), 'wire:model="formData.duration_days"'));
        $component->set('formData.renew_once', true)->call('saveDraft')->assertHasNoErrors();
        $this->assertTrue($this->ad->fresh()->renew_once);
        $this->assertSame(4, (int) $this->ad->fresh()->duration_days);
        $this->assertEquals(40, $this->ad->fresh()->total_budget);
        $this->builder()->assertSet('formData.renew_once', true)->assertSet('formData.duration_days', 4);
    }

    public function test_existing_budgeted_draft_opens_new_audience_and_preserves_budget_until_replaced(): void
    {
        config(['ads.bangladesh.builder_enabled' => true]);
        $this->ad->update(['total_budget' => 55, 'price_per_view' => 0.05,
            'target_category' => 'health', 'target_topics' => ['ব্যবসা', 'old unsupported interest']]);

        $this->builder()->assertSee('Daily budget (USD)')->assertDontSeeHtml('name="formData.price_per_view"')
            ->assertSet('targetTopicChips', ['business'])->assertSet('formData.target_category', null)
            ->call('saveDraft')->assertHasNoErrors();

        $this->assertSame(55.0, (float) $this->ad->fresh()->total_budget);
        $this->assertNull($this->ad->fresh()->billing_policy_version);

        $this->builder()->set('formData.daily_budget', '10')->set('formData.duration_days', 3)
            ->call('saveDraft')->assertHasNoErrors();
        $this->assertSame(30.0, (float) $this->ad->fresh()->total_budget);
        $this->assertSame('BD', $this->ad->fresh()->country_code);
    }

    public function test_published_legacy_campaign_keeps_its_budget_controls(): void
    {
        config(['ads.bangladesh.builder_enabled' => true]);
        $this->ad->update(['status' => AdStatus::PUBLISHED, 'total_budget' => 55, 'price_per_view' => 0.05]);

        $this->builder('edit')->assertSeeHtml('name="formData.total_budget"')
            ->assertSeeHtml('name="formData.price_per_view"')->assertDontSee('Daily budget (USD)');
    }

    public function test_bangladesh_draft_rejects_invalid_budget_and_interest(): void
    {
        config(['ads.bangladesh.builder_enabled' => true]);
        $this->builder()->set('formData.daily_budget', '0.01')
            ->set('formData.duration_days', 91)
            ->set('targetTopicChips', ['politics'])
            ->call('saveDraft')
            ->assertHasErrors(['formData.daily_budget', 'formData.duration_days', 'targetTopicChips.0']);
    }

    public function test_initial_form_has_no_preview_or_publish_action_and_cannot_skip_steps(): void
    {
        $this->builder()->assertDontSeeHtml('x-data="adPlacementPreview(')->assertDontSeeHtml('wire:click="requestConfirmation"')
            ->call('editStep', 5)->assertSet('currentStep', 1)
            ->call('nextStep')->assertHasErrors('formData.title')->assertSet('currentStep', 1);
    }

    public function test_incomplete_draft_round_trips_without_publishing(): void
    {
        $this->builder()->set('formData.title', 'Draft & planning')->call('saveDraft')->assertHasNoErrors()
            ->assertDispatched('ad-builder-saved');
        $this->assertSame(AdStatus::DRAFT, $this->ad->fresh()->status);
        $this->assertNull($this->ad->fresh()->funding_metadata);
        $this->builder()->assertSet('formData.title', 'Draft & planning')->assertSet('formData.total_budget', null);
    }

    public function test_review_unlocks_only_after_all_steps_and_requires_confirmation(): void
    {
        $component = $this->validBuilder();
        for ($step = 1; $step <= 5; $step++) $component->call('nextStep')->assertHasNoErrors()->assertSet('currentStep', $step + 1);
        $component->assertSeeHtml('x-data="adPlacementPreview(')->call('confirmSave')->assertHasErrors('save');
        $component->call('requestConfirmation')->assertSet('confirming', true)->call('confirmSave')->assertHasNoErrors()->assertRedirect(route('business.ads.index'));
        $this->assertSame(AdStatus::PUBLISHED, $this->ad->fresh()->status);
        $this->assertSame(AdApproval::PENDING, $this->ad->fresh()->approval);
    }

    public function test_legacy_review_shows_spend_and_view_capacity_without_allocating_wallet_funds(): void
    {
        config(['ads.bangladesh.builder_enabled' => false, 'app.timezone' => 'UTC']);
        $component = $this->validBuilder()->set('formData.total_budget', 20.01)
            ->set('formData.start_at', '2030-06-08T12:00')->set('formData.end_at', '2030-06-10T12:00');

        $this->review($component)->assertSee('Maximum campaign spend')->assertSee('Estimated daily average')
            ->assertSee('10.01')->assertSee('401')->assertSee('More funds needed');
        $this->assertSame(0, \App\Models\WalletTransaction::query()->count());
        $this->assertNull($this->ad->fresh()->funding_metadata);
    }

    public function test_changing_reviewed_data_invalidates_review_and_confirmation(): void
    {
        $component = $this->validBuilder();
        for ($i = 0; $i < 5; $i++) $component->call('nextStep');
        $component->call('requestConfirmation')->set('formData.total_budget', 25)
            ->assertSet('reviewFingerprint', '')->assertSet('confirming', false)->assertSet('currentStep', 4)
            ->call('confirmSave')->assertHasErrors('save');
        $this->assertSame(AdStatus::DRAFT, $this->ad->fresh()->status);
    }

    public function test_end_only_schedule_is_valid_but_reversed_dates_are_not(): void
    {
        $component = $this->validBuilder()->set('formData.end_at', '2030-06-08T12:00')->call('saveDraft')->assertHasNoErrors();
        $this->assertSame('2030-06-08 12:00', $this->ad->fresh()->end_at->format('Y-m-d H:i'));
        $component->set('formData.start_at', '2030-06-09T12:00')->call('saveDraft')->assertHasErrors('formData.end_at');
    }

    public function test_schedule_wall_clock_round_trips_in_the_campaign_timezone(): void
    {
        config(['app.timezone' => 'America/New_York']);
        $this->builder()->set('formData.start_at', '2030-06-08T12:00')->call('saveDraft')->assertHasNoErrors();
        $this->assertSame('2030-06-08 16:00', $this->ad->fresh()->start_at->utc()->format('Y-m-d H:i'));
        $this->builder()->assertSet('formData.start_at', '2030-06-08T12:00');
    }

    public function test_media_type_changes_and_removal_do_not_delete_saved_assets_until_save(): void
    {
        $component = $this->validBuilder()->call('setMediaType', 'video');
        Storage::disk('public')->assertExists('ads/original.jpg');
        $this->assertSame(1, $this->ad->media()->count());
        $component->call('setMediaType', 'image')->assertSet('removeMain', false)
            ->call('deleteAdCreative')->call('requestConfirmation')->assertHasErrors('creative');
        Storage::disk('public')->assertExists('ads/original.jpg');
    }

    public function test_adding_image_preserves_existing_image_and_portrait_dimensions(): void
    {
        $component = $this->validBuilder()->set('creative', UploadedFile::fake()->image('portrait.jpg', 600, 1000))->assertHasNoErrors();
        Storage::disk('public')->assertExists('ads/original.jpg');
        $this->assertSame(1, $this->ad->media()->count());
        $component->call('saveDraft')->assertHasNoErrors();
        Storage::disk('public')->assertExists('ads/original.jpg');
        $this->assertCount(2, $this->ad->fresh()->media);
        $media = $this->ad->fresh()->media->last();
        $this->assertSame(['width' => 600, 'height' => 1000], $media->metadata['dimensions']);
        $this->assertSame('image/webp', $media->mime);
        $this->assertSame('webp', $media->extension);
    }

    public function test_invalid_upload_keeps_saved_media_and_reports_an_error(): void
    {
        $this->validBuilder()->set('creative', UploadedFile::fake()->create('bad.pdf', 10, 'application/pdf'))->assertHasErrors('creative');
        Storage::disk('public')->assertExists('ads/original.jpg');
    }

    public function test_failed_storage_write_leaves_form_and_original_asset_intact(): void
    {
        $component = $this->validBuilder()->set('creative', UploadedFile::fake()->image('new.jpg', 400, 400));
        $this->mock(AdCreativeUpload::class)->shouldReceive('prepare')->once()->andThrow(new \RuntimeException('storage unavailable'));
        $component->call('saveDraft')->assertHasErrors('save')->assertSet('formData.title', 'A clear campaign headline');
        Storage::disk('public')->assertExists('ads/original.jpg');
        $this->assertSame(AdStatus::DRAFT, $this->ad->fresh()->status);
    }

    public function test_stale_session_cannot_overwrite_a_saved_draft(): void
    {
        $first = $this->builder();
        $second = $this->builder();
        $first->set('formData.title', 'First saved')->call('saveDraft')->assertHasNoErrors();
        $second->set('formData.title', 'Stale title')->call('saveDraft')->assertHasErrors('save');
        $this->assertSame('First saved', $this->ad->fresh()->title);
    }

    public function test_other_users_cannot_mount_the_builder(): void
    {
        Livewire::actingAs(AdBuilderFixtures::createUser('intruder'))->test(Upsert::class, ['adData' => $this->ad, 'upsertType' => 'create'])->assertForbidden();
    }

    public function test_existing_ad_budget_is_immutable_and_paused_status_is_preserved(): void
    {
        $this->ad->update(['status' => AdStatus::PAUSED, 'approval' => AdApproval::APPROVED, 'total_budget' => 20]);
        $component = $this->validBuilder('edit')->set('formData.total_budget', 30)->call('requestConfirmation')->assertHasErrors('formData.total_budget');
        $component->set('formData.total_budget', 20)->call('editStep', 1);
        $this->review($component)->call('confirmSave')->assertHasNoErrors()->assertRedirect();
        $this->assertSame(AdStatus::PAUSED, $this->ad->fresh()->status);
    }

    public function test_duplicate_publish_from_an_old_snapshot_does_not_reapply_changes(): void
    {
        $first = $this->validBuilder();
        $second = $this->builder()->set('formData.title', 'Stale request')->set('formData.content', 'A caption')
            ->set('formData.cta_type', 'NO_BUTTON')->set('formData.total_budget', 50);
        $this->review($first);
        $this->review($second);
        $first->call('confirmSave')->assertHasNoErrors();
        $second->call('confirmSave')->assertHasErrors('save');
        $this->assertEquals(20, $this->ad->fresh()->total_budget);
    }

    public function test_new_image_creatives_keep_compatible_placements_and_fall_back_to_feed(): void
    {
        $builder = $this->validBuilder();
        $builder->set('formData.placement_flags', ['feed', 'reels', 'sidebar'])
            ->call('nextStep')->call('nextStep')->assertHasNoErrors()
            ->assertSet('currentStep', 3)
            ->assertSet('formData.placement_flags', ['feed', 'sidebar'])
            ->call('editStep', 1)
            ->set('formData.placement_flags', ['reels']);
        $this->review($builder)->assertSet('formData.placement_flags', ['feed'])
            ->call('confirmSave')->assertHasNoErrors()->assertRedirect();
        $this->assertSame(['feed'], $this->ad->fresh()->placement_flags);
    }

    public function test_reels_submission_requires_approved_framing(): void
    {
        $upload = $this->upload('video', 'uploading');
        $builder = $this->builder()
            ->set('formData.title', 'One creative for every placement')
            ->set('formData.content', 'An offer with a video.')
            ->set('formData.cta_type', 'NO_BUTTON')->set('formData.total_budget', 20)
            ->set('formData.media_type', 'video')->set('formData.placement_flags', ['feed', 'reels', 'sidebar']);
        for ($step = 1; $step <= 4; $step++) $builder->call('nextStep')->assertHasNoErrors();
        $builder->call('nextStep')->assertHasErrors('formData.media_presentation');
        $this->assertNull($this->ad->fresh()->creative_submitted_at);

    }

    public function test_backfill_preserves_the_original_image_and_is_idempotent(): void
    {
        $this->existingMedia();
        $file = UploadedFile::fake()->image('portrait.jpg', 240, 480);
        Storage::disk('public')->put('ads/original.jpg', file_get_contents($file->getRealPath()));
        $hash = hash('sha256', Storage::disk('public')->get('ads/original.jpg'));
        $media = $this->ad->media()->first();
        $job = new \App\Jobs\Media\BackfillAdMediaDimensions($media->id);
        $job->handle();
        $job->handle();
        $this->assertEquals(.5, $media->fresh()->metadata['aspect_ratio']);
        $this->assertSame($hash, hash('sha256', Storage::disk('public')->get('ads/original.jpg')));
    }

    public function test_image_variants_preserve_portrait_ratio_without_upscaling(): void
    {
        $file = UploadedFile::fake()->image('portrait.jpg', 600, 1200);
        $variants = app(\App\Services\Ad\AdImageVariants::class)->create($file->getRealPath(), 'public', 'ads/test', 600);
        $this->assertCount(1, $variants);
        $this->assertSame(480, $variants[0]['width']);
        $this->assertSame(960, $variants[0]['height']);
        Storage::disk('public')->assertExists($variants[0]['path']);
    }

    public function test_image_gallery_survives_draft_reload_and_reaches_the_feed_payload(): void
    {
        $builder = $this->validBuilder()->call('deleteAdCreative')->set('formData.placement_flags', ['feed', 'reels']);
        $builder->set('creative', [
            UploadedFile::fake()->image('portrait.jpg', 240, 480),
            UploadedFile::fake()->image('landscape.jpg', 480, 240),
        ])->assertHasNoErrors()->call('saveDraft')->assertHasNoErrors();

        $this->review($this->builder())->assertSet('formData.placement_flags', ['feed'])
            ->call('confirmSave')->assertHasNoErrors();

        $ad = $this->ad->fresh();
        $this->assertSame(AdStatus::PUBLISHED, $ad->status);
        $this->assertCount(2, $ad->media);
        $request = \Illuminate\Http\Request::create('/api/ads', 'GET', ['placement' => 'feed']);
        $payload = (new \App\Http\Resources\Ad\AdResource($ad))->toArray($request);
        $this->assertSame($ad->media()->orderBy('id')->pluck('id')->all(), array_column($payload['media_images'], 'id'));
    }

    public function test_individual_images_can_be_restored_and_only_selected_saved_images_are_removed(): void
    {
        $builder = $this->validBuilder();
        $original = $this->ad->media()->sole();
        $builder->set('creative', [
            UploadedFile::fake()->image('same.jpg', 240, 480),
            UploadedFile::fake()->image('same.jpg', 480, 240),
        ])->assertHasNoErrors();
        [$saved, $first, $second] = $builder->instance()->creativeImageItems();

        $builder->call('setCreativeImageRemoved', $first['key']);
        $this->assertSame([$saved['key'], $second['key']], array_column($builder->instance()->creativeImageItems(), 'key'));
        $builder->call('setCreativeImageRemoved', $first['key'], false);
        $this->assertSame([$saved['key'], $first['key'], $second['key']], array_column($builder->instance()->creativeImageItems(), 'key'));

        $builder->call('setCreativeImageRemoved', $saved['key'])->call('setCreativeImageRemoved', $first['key']);
        Storage::disk('public')->assertExists($original->source_path);
        $builder->call('saveDraft')->assertHasNoErrors();
        $this->assertSame(['width' => 480, 'height' => 240], $this->ad->fresh()->media->sole()->metadata['dimensions']);
        Storage::disk('public')->assertMissing($original->source_path);
    }

    public function test_caption_saves_without_erasing_existing_placement_copy(): void
    {
        $this->ad->update(['headline' => 'Existing headline', 'primary_text' => 'Existing placement copy']);
        $this->validBuilder()->set('formData.content', 'A new caption.')
            ->call('saveDraft')->assertHasNoErrors();

        $this->assertSame('A new caption.', $this->ad->fresh()->content);
        $this->assertSame('Existing headline', $this->ad->fresh()->headline);
        $this->assertSame('Existing placement copy', $this->ad->fresh()->primary_text);
    }

    public function test_creative_rejects_mixed_uploads_and_multiple_videos(): void
    {
        $this->validBuilder()->set('creative', [
            UploadedFile::fake()->image('portrait.jpg'),
            UploadedFile::fake()->create('video.mp4', 100, 'video/mp4'),
        ])->assertHasErrors('creative')->assertSet('creative', null);
        $this->builder()->set('formData.media_type', 'video')->set('creative', [
            UploadedFile::fake()->create('first.mp4', 100, 'video/mp4'),
            UploadedFile::fake()->create('second.mp4', 100, 'video/mp4'),
        ])->assertHasErrors('creative')->assertSet('creative', null);
    }

    public function test_crop_is_saved_and_changes_invalidate_approval(): void
    {
        $builder = $this->validBuilder();
        $builder->call('setReelsCrop', 20, 70, true)
            ->assertSet('formData.media_presentation.reels.approved', true)
            ->call('saveDraft')->assertHasNoErrors();
        $this->assertEquals(20, data_get($this->ad->fresh()->media_presentation, 'reels.x'));
        $this->builder()->assertSet('formData.media_presentation.reels.approved', true)
            ->call('setReelsCrop', 40, 70)->assertSet('formData.media_presentation.reels.approved', false)
            ->set('formData.media_type', 'video')->assertSet('formData.media_presentation', null);
    }

    public function test_ready_image_finishes_pending_submission_and_transfers_media_once(): void
    {
        Queue::fake();
        config(['media.cloudflare.r2.final_disk' => 'public']);
        $upload = $this->upload('image', 'processing');
        $file = UploadedFile::fake()->image('source.jpg', 600, 400);
        Storage::disk('local')->put('temporary-ad.jpg', file_get_contents($file->getRealPath()));
        $upload->items()->first()->update([
            'upload' => ['disk' => 'local', 'path' => 'temporary-ad.jpg'],
            'size' => Storage::disk('local')->size('temporary-ad.jpg'),
        ]);
        $this->ad->update(['type' => 'image', 'source_type' => 'creative', 'approval' => AdApproval::PENDING,
            'creative_submitted_at' => now(), 'placement_flags' => ['feed', 'sidebar']]);
        $job = new ProcessAdCreative($upload->id, 1);
        $job->handle(app(AdCreativeTransfer::class), app(R2DirectUploadService::class));
        $job->handle(app(AdCreativeTransfer::class), app(R2DirectUploadService::class));
        $ad = $this->ad->fresh();
        $this->assertSame(AdStatus::PUBLISHED, $ad->status);
        $this->assertSame(AdApproval::PENDING, $ad->approval);
        $this->assertSame('published', $upload->fresh()->status);
        $this->assertNull($ad->creative_upload_id);
        Storage::disk('public')->assertExists($ad->media()->sole()->source_path);
    }

    public function test_creative_session_admits_one_gib_and_enforces_owner_and_duration(): void
    {
        config(['media.publications.enabled' => true]);
        $this->mock(R2DirectUploadService::class)->shouldReceive('isConfigured')->andReturnTrue();
        $this->actingAs($this->owner);
        $url = route('business.ads.creative.status', $this->ad->id).'/start';
        $data = ['client_uid' => (string) Str::uuid(), 'type' => 'video', 'name' => 'creative.mp4',
            'mime' => 'video/mp4', 'size' => 1073741824, 'duration_seconds' => 30];
        $this->postJson($url, $data)->assertOk()->assertJsonPath('size', 1073741824);
        $this->postJson($url, $data + ['replaces' => null])->assertOk();
        $this->postJson($url, array_replace($data, ['duration_seconds' => 30.1]))
            ->assertUnprocessable()->assertJsonValidationErrors('duration_seconds');
        $this->actingAs(AdBuilderFixtures::createUser('direct-upload-intruder'))
            ->postJson($url, $data)->assertNotFound();
    }

    public function test_video_probe_uses_actual_duration_and_produces_playable_creative(): void
    {
        $ffmpeg = getenv('AD_TEST_FFMPEG');
        $ffprobe = getenv('AD_TEST_FFPROBE');
        if (! $ffmpeg || ! $ffprobe) $this->markTestSkipped('Video fixture requires FFmpeg and FFprobe.');
        Queue::fake();
        config(['ffmpeg.ffmpeg_path' => $ffmpeg, 'ffmpeg.ffprobe_path' => $ffprobe,
            'media.cloudflare.r2.final_disk' => 'public']);
        foreach ([29.9, 30, 30.1] as $seconds) {
            $upload = $this->upload('video', 'processing');
            $path = 'source-'.Str::uuid().'.mp4';
            (new \Symfony\Component\Process\Process([$ffmpeg, '-hide_banner', '-loglevel', 'error',
                '-f', 'lavfi', '-i', 'color=size=160x90:rate=10', '-t', (string) $seconds, '-c:v', 'libx264',
                Storage::disk('local')->path($path)]))->mustRun();
            $upload->items()->first()->update([
                'upload' => ['disk' => 'local', 'path' => $path],
                'size' => Storage::disk('local')->size($path),
                'metadata' => ['duration_seconds' => 5],
            ]);
            (new ProcessAdCreative($upload->id, 1))->handle(app(AdCreativeTransfer::class), app(R2DirectUploadService::class));
            if ($seconds > 30) {
                $this->assertSame('duration_limit', $upload->fresh()->error);
            } else {
                $this->assertSame('ready', $upload->fresh()->status);
                $asset = $upload->items()->first()->output;
                $this->assertEquals($seconds, data_get($asset, 'metadata.duration_seconds'));
                Storage::disk('public')->assertExists([$asset['source_path'], $asset['thumbnail_path']]);
            }
        }
    }

    private function upload(string $type, string $state): MediaPublication
    {
        $upload = MediaPublication::create([
            'id' => (string) Str::uuid(), 'client_uid' => (string) Str::uuid(), 'user_id' => $this->owner->id,
            'request_hash' => str_repeat('0', 64), 'kind' => 'ad_creative', 'has_video' => $type === 'video',
            'status' => $state, 'payload' => ['ad_id' => $this->ad->id], 'profile' => MediaEncodingProfile::defaults(),
            'expires_at' => now()->addHour(),
        ]);
        $upload->items()->create(['id' => (string) Str::uuid(), 'client_uid' => (string) Str::uuid(), 'position' => 0,
            'type' => $type, 'name' => $type === 'video' ? 'clip.mp4' : 'source.jpg',
            'mime' => $type === 'video' ? 'video/mp4' : 'image/jpeg', 'size' => 512, 'metadata' => [],
            'status' => $state === 'processing' ? 'uploaded' : 'pending', 'generation' => 1]);
        $this->ad->update(['creative_upload_id' => $upload->id]);
        $this->ad->refresh();

        return $upload;
    }
}
