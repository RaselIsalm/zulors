<?php

namespace Tests\Feature;

use App\Enums\Ad\{AdApproval, AdStatus};
use App\Enums\Media\{MediaStatus, MediaType};
use App\Livewire\Business\Ads\Upsert;
use App\Models\{Ad, User};
use App\Services\Ad\AdCreativeUpload;
use App\Services\Filesystem\RoundRobin\RoundRobinService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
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

    public function test_initial_form_has_no_preview_or_publish_action_and_cannot_skip_steps(): void
    {
        $this->builder()->assertDontSeeHtml('class="ad-preview-card"')->assertDontSeeHtml('wire:click="requestConfirmation"')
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
        $component->assertSeeHtml('class="ad-preview-card"')->call('confirmSave')->assertHasErrors('save');
        $component->call('requestConfirmation')->assertSet('confirming', true)->call('confirmSave')->assertHasNoErrors()->assertRedirect(route('business.ads.index'));
        $this->assertSame(AdStatus::PUBLISHED, $this->ad->fresh()->status);
        $this->assertSame(AdApproval::PENDING, $this->ad->fresh()->approval);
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

    public function test_upload_replacement_is_staged_and_preserves_portrait_dimensions(): void
    {
        $component = $this->validBuilder()->set('creative', UploadedFile::fake()->image('portrait.jpg', 600, 1000))->assertHasNoErrors();
        Storage::disk('public')->assertExists('ads/original.jpg');
        $this->assertSame(1, $this->ad->media()->count());
        $component->call('saveDraft')->assertHasNoErrors();
        Storage::disk('public')->assertMissing('ads/original.jpg');
        $media = $this->ad->fresh()->media->sole();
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
}
