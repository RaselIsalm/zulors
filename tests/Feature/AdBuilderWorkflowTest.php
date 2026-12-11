<?php

namespace Tests\Feature;

use App\Enums\Ad\{AdApproval, AdStatus};
use App\Enums\User\UserRole;
use App\Enums\Media\{MediaStatus, MediaType};
use App\Livewire\Business\Ads\Upsert;
use App\Models\{Ad, MediaPublication, User};
use App\Jobs\Media\ProcessAdCreative;
use App\Services\Ad\AdCreativeTransfer;
use App\Services\Ad\AdBuilderPersistence;
use App\Services\Media\Cloudflare\R2DirectUploadService;
use App\Services\Media\Publication\MediaEncodingProfile;
use App\Services\Ad\AdCreativeUpload;
use App\Services\Filesystem\RoundRobin\RoundRobinService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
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
            ->set('formData.placement_flags', ['feed'])
            ->set('formData.cta_type', 'NO_BUTTON')->set('formData.total_budget', 20)->set('formData.price_per_view', .05);
    }

    public function test_initial_page_mounts_the_preview_and_cannot_skip_server_validation(): void
    {
        $this->builder()->assertSeeHtml('data-ad-preview-mount')
            ->call('editStep', 5)->assertSet('currentStep', 1)
            ->call('nextStep')->assertHasErrors('formData.title')->assertSet('currentStep', 1);
    }

    public function test_fixed_view_campaign_accepts_one_dollar_total_budget_and_rejects_less(): void
    {
        config([
            'ads.campaign_fixed_view_enabled' => true,
            'ads.campaign_fixed_view_builder' => true,
            'ads.ad.validation.total_budget.min' => 1,
        ]);

        $component = $this->validBuilder()
            ->set('formData.total_budget', '1.00')
            ->set('formData.daily_budget', '4.00');

        $this->review($component)->assertHasNoErrors();

        $component->set('formData.total_budget', '0.99')
            ->call('requestConfirmation')
            ->assertHasErrors('formData.total_budget');
    }

    public function test_campaign_shell_returns_a_private_editor_fragment_and_keeps_direct_pages_working(): void
    {
        $this->existingMedia();
        $this->ad->update(['campaign_name' => 'Saved campaign']);
        $this->actingAs($this->owner);

        foreach ([route('business.ads.create'), route('business.ads.edit', $this->ad)] as $url) {
            $this->get($url)->assertOk()->assertSeeHtml('data-business-refresh-region')
                ->assertSeeHtml('data-campaign-editor-pending')->assertDontSeeHtml('data-business-editor-shell');
            DB::enableQueryLog();
            try {
                $response = $this->get($url, ['X-Business-Shell' => '1'])->assertOk()
                    ->assertSeeHtml('data-business-editor-shell')->assertSeeHtml('data-ad-builder')
                    ->assertDontSeeHtml('data-campaign-editor-pending');
                $localeQueries = collect(DB::getQueryLog())->filter(fn ($query) => str_contains($query['query'], 'locales'));
                $this->assertLessThan(3, $localeQueries->count(), 'Editor Blade components should not query locales individually.');
            } finally {
                DB::disableQueryLog();
                DB::flushQueryLog();
            }
            $this->assertContains('X-Business-Shell', $response->baseResponse->getVary());
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
            $this->assertStringContainsString('editor-render;dur=', $response->headers->get('Server-Timing'));
        }

        $this->assertSame(1, $this->owner->advertising()->count());
        $draft = $this->ad->fresh(['media']);
        Livewire::actingAs($this->owner)->test(Upsert::class, [
            'adData' => $draft, 'manual' => true, 'upsertType' => 'create', 'reuseLoadedCampaign' => true,
        ])
            ->assertSet('savedVersion', app(AdBuilderPersistence::class)->version($draft));
        $this->actingAs(AdBuilderFixtures::createUser('different-editor-owner'))
            ->get(route('business.ads.edit', $this->ad), ['X-Business-Shell' => '1'])->assertNotFound();
    }

    public function test_admin_rejection_requires_and_records_a_reason(): void
    {
        $this->ad->update([
            'status' => AdStatus::PUBLISHED,
            'approval' => AdApproval::PENDING,
            'title' => 'Campaign awaiting review',
            'total_budget' => 20,
        ]);
        $admin = AdBuilderFixtures::createUser('campaign-review-admin');
        $admin->update(['role' => UserRole::ADMIN]);

        $rejectUrl = route('admin.ads.reject', $this->ad);
        $this->actingAs($admin)->post($rejectUrl, ['reason' => " \t\n"])->assertSessionHasErrors('reason');
        $this->assertSame(AdApproval::PENDING, $this->ad->fresh()->approval);

        $reason = 'The landing page does not match the advertised offer.';
        $this->actingAs($admin)->post($rejectUrl, ['reason' => "  {$reason}  "])->assertRedirect();

        $this->assertSame(AdApproval::REJECTED, $this->ad->fresh()->approval);
        $this->assertSame(AdStatus::PAUSED, $this->ad->fresh()->status);
        $this->assertSame($reason, $this->ad->fresh()->rejection_reason);

        $this->actingAs($this->owner)
            ->get(route('business.ads.show', $this->ad))
            ->assertOk()->assertSee(__('business/ads.rejected_campaign'))->assertSee($reason)->assertSee(__('business/ads.fix_and_resubmit'));
        $this->get(route('business.ads.edit', $this->ad))
            ->assertOk()->assertSee(__('business/ads.rejected_campaign'))->assertSee($reason);

        $this->review($this->validBuilder('edit'))->call('confirmSave')->assertHasNoErrors()
            ->assertRedirect(route('business.ads.index'));
        $this->assertSame(AdApproval::PENDING, $this->ad->fresh()->approval);
        $this->assertNull($this->ad->fresh()->rejection_reason);
    }

    public function test_new_manual_editor_keeps_settings_and_creative_unsaved_until_an_explicit_save(): void
    {
        $this->actingAs($this->owner)->get(route('business.ads.create'))->assertOk()->assertSee('Save Draft');
        $component = Livewire::actingAs($this->owner)->test(Upsert::class, ['upsertType' => 'create', 'manual' => true])
            ->set('formData.title', 'Unsaved setup')
            ->call('nextStep')->assertSet('currentStep', 2);
        $this->assertSame(1, $this->owner->advertising()->count());

        Queue::fake();
        config(['media.publications.enabled' => true]);
        $this->mock(R2DirectUploadService::class)->shouldReceive('isConfigured')->andReturnTrue();
        $editor = $component->get('editorToken');
        $client = (string) Str::uuid();
        $endpoint = route('business.ads.creative.staging', $editor);
        $upload = $this->postJson($endpoint.'/start', [
            'client_uid' => $client, 'type' => 'image', 'name' => 'creative.png',
            'mime' => 'image/png', 'size' => 120,
        ])->assertOk()->json('id');
        $this->assertNull(MediaPublication::findOrFail($upload)->payload['ad_id'] ?? null);
        $this->assertSame(1, $this->owner->advertising()->count());

        $this->actingAs(AdBuilderFixtures::createUser('unrelated-campaign-owner'))
            ->getJson($endpoint.'?client_uid='.$client)->assertOk()->assertJsonPath('id', null);
        $this->actingAs($this->owner);
        $state = ['name' => 'Manual draft', 'form' => $component->get('formData'), 'topics' => [], 'upload' => $upload];
        $mutation = (string) Str::uuid();
        $component->call('saveManualDraft', 2, 1, '', $mutation, $state)->assertHasNoErrors();
        $fresh = $this->owner->advertising()->where('creation_token', $editor)->firstOrFail();
        $this->assertSame($upload, $fresh->creative_upload_id);
        $this->assertSame($fresh->id, MediaPublication::findOrFail($upload)->payload['ad_id']);
        $this->assertSame('Manual draft', $fresh->campaign_name);
        $this->assertSame(2, (int) $fresh->current_step);
        $component->call('saveManualDraft', 2, 1, '', $mutation, $state)->assertHasNoErrors();
        $this->assertSame(2, $this->owner->advertising()->count());

        $reloaded = Livewire::actingAs($this->owner)->test(Upsert::class, ['adData' => $fresh, 'upsertType' => 'create', 'manual' => true]);
        $reloaded->set('directCreativeId', null);
        $this->assertSame($upload, $fresh->fresh()->creative_upload_id, 'Removing from the editor must leave the saved selection intact.');
        $reloaded->call('saveManualDraft', 2, 1, $reloaded->get('savedVersion'), (string) Str::uuid(),
            array_replace($state, ['upload' => null]))->assertHasNoErrors();
        $this->assertNull($fresh->fresh()->creative_upload_id);
        $this->assertSame('cancelled', MediaPublication::findOrFail($upload)->status);
    }

    public function test_new_campaign_can_submit_without_creating_a_draft_on_review(): void
    {
        $post = $this->owner->posts()->create([
            'type' => 'text', 'status' => 'active', 'title' => 'Published post', 'content' => 'Test campaign content',
        ]);
        $component = Livewire::actingAs($this->owner)->test(Upsert::class, ['upsertType' => 'create', 'manual' => true])
            ->set('formData.source_type', 'post')->set('formData.source_post_id', $post->id)
            ->set('formData.placement_flags', ['feed'])
            ->set('formData.cta_type', 'NO_BUTTON')->set('formData.total_budget', 20);
        $component->call('prepareReview', null)->assertHasNoErrors()->assertSet('confirming', true);
        $this->assertSame(1, $this->owner->advertising()->count());
        $component->call('confirmSave')->assertHasNoErrors()->assertRedirect(route('business.ads.index'));
        $campaign = $this->owner->advertising()->where('source_post_id', $post->id)->firstOrFail();
        $this->assertSame(AdStatus::PUBLISHED, $campaign->status);
    }

    public function test_draft_patch_merges_fields_and_rejects_stale_or_foreign_writes(): void
    {
        $builder = app(AdBuilderPersistence::class);
        $this->actingAs($this->owner);
        $url = route('business.ads.drafts.update', $this->ad);
        $patch = ['version' => $builder->version($this->ad->fresh()), 'mutation' => (string) Str::uuid(), 'step' => 2,
            'completed' => 1, 'name' => 'বাংলা campaign', 'form' => ['title' => 'First draft', 'placement_flags' => ['feed']]];

        $saved = $this->patchJson($url, $patch)->assertOk()->json();
        $this->patchJson($url, $patch)->assertOk()->assertJson($saved);
        $this->patchJson($url, array_replace($patch, ['mutation' => (string) Str::uuid()]))
            ->assertConflict()->assertJsonPath('code', 'draft_conflict');
        $changes = ['version' => $saved['version'], 'mutation' => (string) Str::uuid(), 'step' => 3,
            'completed' => 2, 'form' => ['content' => 'Second patch.']];
        $this->patchJson($url, $changes)->assertOk();
        $ad = $this->ad->fresh();
        $this->assertSame('First draft', $ad->builder_payload['form']['title']);
        $this->assertSame('Second patch.', $ad->builder_payload['form']['content']);
        $this->assertSame('বাংলা campaign', $ad->campaign_name);
        $this->assertSame(3, (int) $ad->current_step);
        $this->assertNull($ad->funding_metadata);
        $this->actingAs(AdBuilderFixtures::createUser('other-ads-owner'))->patchJson($url, $changes)->assertNotFound();
    }

    public function test_client_review_requires_the_acknowledged_draft_and_uses_its_content(): void
    {
        $this->existingMedia();
        $component = $this->builder();
        $this->actingAs($this->owner);
        $builder = app(AdBuilderPersistence::class);
        $version = $builder->version($this->ad->fresh());
        $saved = $this->patchJson(route('business.ads.drafts.update', $this->ad), [
            'version' => $version, 'mutation' => (string) Str::uuid(), 'step' => 6, 'completed' => 5,
            'form' => ['title' => 'Saved headline', 'content' => 'Saved offer', 'total_budget' => '20', 'placement_flags' => ['feed'],
                'price_per_view' => '.05', 'cta_type' => 'NO_BUTTON', 'cta_text' => 'No button'],
        ])->assertOk()->json('version');
        $component->call('prepareReview', $version)->assertHasErrors('save')->assertSet('confirming', false);
        $component->call('prepareReview', $saved)->assertHasNoErrors()->assertSet('confirming', true)
            ->assertSet('formData.title', 'Saved headline')->call('confirmSave')->assertRedirect(route('business.ads.index'));
        $this->assertSame(AdApproval::PENDING, $this->ad->fresh()->approval);
    }

    public function test_dhaka_schedule_and_daily_budget_round_trip_through_autosave_and_submission(): void
    {
        config(['ads.bangladesh.builder_enabled' => true, 'ads.bangladesh.renewal_controls_enabled' => true]);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2030-04-10 12:00', 'Asia/Dhaka'));
        $this->existingMedia();
        $component = $this->builder();
        $this->actingAs($this->owner);
        $version = app(AdBuilderPersistence::class)->version($this->ad->fresh());
        $saved = $this->patchJson(route('business.ads.drafts.update', $this->ad), [
            'version' => $version, 'mutation' => (string) Str::uuid(), 'step' => 6, 'completed' => 5,
            'form' => ['title' => 'Dhaka campaign', 'content' => 'Offer for the Dhaka campaign.', 'placement_flags' => ['feed'],
                'cta_type' => 'NO_BUTTON', 'cta_text' => 'No button', 'daily_budget' => '7.25', 'duration_days' => '2',
                'schedule_mode' => 'scheduled', 'start_date' => '2030-04-11', 'start_time' => '14:30', 'renew_once' => true],
        ])->assertOk()->json('version');
        $component->call('prepareReview', $saved)->assertHasNoErrors()->assertSee('Asia/Dhaka')
            ->call('confirmSave')->assertRedirect(route('business.ads.index'));

        $ad = $this->ad->fresh();
        $this->assertSame('BD', $ad->country_code);
        $this->assertEquals(14.50, $ad->total_budget);
        $this->assertSame('2030-04-11 14:30', $ad->start_at->copy()->setTimezone('Asia/Dhaka')->format('Y-m-d H:i'));
        $this->assertSame('2030-04-13 00:00', $ad->end_at->copy()->setTimezone('Asia/Dhaka')->format('Y-m-d H:i'));
        $this->assertTrue($ad->renew_once);
        $this->assertNull($ad->funding_metadata);
    }

    public function test_incomplete_draft_round_trips_without_publishing(): void
    {
        $this->builder()->set('formData.title', 'Draft & planning')->call('saveDraft')->assertHasNoErrors()
            ->assertDispatched('ad-builder-saved');
        $this->assertSame(AdStatus::DRAFT, $this->ad->fresh()->status);
        $this->assertNull($this->ad->fresh()->funding_metadata);
        $this->builder()->assertSet('formData.title', 'Draft & planning')->assertSet('formData.total_budget', 10);
    }

    public function test_draft_and_submission_share_the_destination_url_length_limit(): void
    {
        $component = $this->validBuilder()->set('formData.cta_type', 'VISIT_WEBSITE')
            ->set('formData.cta_text', 'Visit website')->set('formData.target_url', 'https://');
        $component->call('saveDraft')->assertHasNoErrors();
        $this->assertSame('https://', data_get($this->ad->fresh()->builder_payload, 'form.target_url'));
        $prefix = 'https://example.com/';
        $overLimit = $prefix.str_repeat('a', 321 - strlen($prefix));
        $component->set('formData.target_url', $overLimit)
            ->call('saveDraft')->assertHasErrors('formData.target_url');

        foreach ([255, 256] as $length) {
            $draftUrl = $prefix.str_repeat('a', $length - strlen($prefix));
            $component->set('formData.target_url', $draftUrl)->call('saveDraft')->assertHasNoErrors();
            $this->assertSame($draftUrl, data_get($this->ad->fresh()->builder_payload, 'form.target_url'));
        }
        $component->call('nextStep')->call('nextStep')->assertHasNoErrors();
        $component->set('formData.target_url', $overLimit)->call('nextStep')->assertHasErrors('formData.target_url');
        $url = $prefix.str_repeat('a', 320 - strlen($prefix));
        $component->set('formData.target_url', $url)->call('nextStep')->call('nextStep')->call('nextStep')
            ->call('requestConfirmation')->call('confirmSave')->assertHasNoErrors()->assertRedirect();
        $this->assertSame($url, $this->ad->fresh()->target_url);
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

    public function test_review_calculates_funding_and_partial_billable_view_without_allocating_funds(): void
    {
        config(['app.timezone' => 'America/New_York']);
        $component = $this->validBuilder()->set('formData.total_budget', 20.01)
            ->set('formData.start_at', '2030-06-08T12:00')->set('formData.end_at', '2030-06-10T12:00');
        $this->review($component)
            ->assertSee('Maximum campaign spend')
            ->assertSee('Estimated daily average')
            ->assertSee('10.01')
            ->assertSee('401')
            ->assertSee('at least 50% of the ad is visible')
            ->assertSee('More funds needed')
            ->assertSee('America/New_York');

        $this->assertSame(0, \App\Models\WalletTransaction::query()->count());
        $this->assertNull($this->ad->fresh()->funding_metadata);
        $this->assertSame(AdStatus::DRAFT, $this->ad->fresh()->status);
    }

    public function test_open_schedule_does_not_display_a_daily_average(): void
    {
        $this->review($this->validBuilder())
            ->assertSee('After approval and funding')->assertSee('No fixed end')
            ->assertDontSeeHtml('<dt>Estimated daily average</dt>');
    }

    public function test_end_only_schedule_is_valid_but_reversed_dates_are_not(): void
    {
        $component = $this->validBuilder()->set('formData.end_at', '2030-06-08T12:00')->call('saveDraft')->assertHasNoErrors();
        $this->assertSame('2030-06-08T12:00', data_get($this->ad->fresh()->builder_payload, 'form.end_at'));
        $component->set('formData.start_at', '2030-06-09T12:00')->call('saveDraft')->assertHasNoErrors();
        for ($step = 1; $step <= 4; $step++) $component->call('nextStep')->assertHasNoErrors();
        $component->call('nextStep')->assertHasErrors('formData.end_at');
    }

    public function test_schedule_wall_clock_round_trips_in_the_campaign_timezone(): void
    {
        config(['app.timezone' => 'America/New_York']);
        $this->validBuilder()->set('formData.start_at', '2030-06-08T12:00')->call('saveDraft')->assertHasNoErrors();
        $restored = $this->builder()->assertSet('formData.start_at', '2030-06-08T12:00');
        $this->review($restored)->call('confirmSave')->assertHasNoErrors();
        $this->assertSame('2030-06-08 16:00', $this->ad->fresh()->start_at->utc()->format('Y-m-d H:i'));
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
        $this->assertSame('First saved', data_get($this->ad->fresh()->builder_payload, 'form.title'));
    }

    public function test_campaign_creation_is_idempotent_and_drafts_resume_independently(): void
    {
        $this->actingAs($this->owner);
        $firstToken = (string) Str::uuid();
        $first = $this->post(route('business.ads.drafts.store'), ['creation_token' => $firstToken]);
        $second = $this->post(route('business.ads.drafts.store'), ['creation_token' => (string) Str::uuid()]);
        $this->assertNotSame($first->headers->get('Location'), $second->headers->get('Location'));
        $this->post(route('business.ads.drafts.store'), ['creation_token' => $firstToken])
            ->assertRedirect($first->headers->get('Location'));

        $newAd = $this->owner->advertising()->where('creation_token', $firstToken)->firstOrFail();
        Livewire::test(Upsert::class, ['adData' => $newAd, 'upsertType' => 'create'])
            ->set('formData.title', 'Independent campaign')
            ->call('nextStep')->assertSet('currentStep', 2)
            ->set('formData.target_url', 'https://')
            ->call('saveAndExit')->assertRedirect(route('business.ads.index', ['type' => 'draft']));

        $this->assertNull($this->ad->fresh()->builder_payload);
        Livewire::test(Upsert::class, ['adData' => $newAd->fresh(), 'upsertType' => 'create'])
            ->assertSet('currentStep', 2)
            ->assertSet('formData.title', 'Independent campaign')
            ->assertSet('formData.target_url', 'https://');
    }

    public function test_draft_duplicate_has_independent_media_and_delete_does_not_touch_the_copy(): void
    {
        $this->existingMedia();
        $service = app(\App\Services\Ad\CampaignDrafts::class);
        $copy = $service->duplicate($this->owner->id, $this->ad->id, (string) Str::uuid());
        $copiedPath = $copy->media()->firstOrFail()->source_path;
        $this->assertNotSame('ads/original.jpg', $copiedPath);

        $service->delete($this->owner->id, $this->ad->id);

        Storage::disk('public')->assertExists($copiedPath);
        $this->assertSame(AdStatus::DRAFT, $copy->fresh()->status);
    }

    public function test_a_revision_does_not_replace_live_content_until_admin_approval(): void
    {
        $this->existingMedia();
        $this->ad->update([
            'status' => AdStatus::PAUSED, 'approval' => AdApproval::APPROVED, 'total_budget' => 20,
            'title' => 'Original headline', 'source_type' => 'creative', 'type' => 'image',
            'content' => 'Original caption', 'cta_type' => 'NO_BUTTON', 'spent_budget' => 4,
        ]);
        $service = app(\App\Services\Ad\CampaignRevisions::class);
        $draft = $service->start($this->owner->id, $this->ad->id);
        $this->assertSame($draft->id, $service->start($this->owner->id, $this->ad->id)->id);
        $component = Livewire::actingAs($this->owner)->test(Upsert::class, ['adData' => $draft, 'upsertType' => 'create'])
            ->set('formData.title', 'Approved replacement');
        $this->review($component)->call('confirmSave')->assertHasNoErrors()->assertRedirect();
        $revision = $draft->campaignRevision()->firstOrFail();
        $this->assertSame('submitted', $revision->state);
        $this->assertSame('Original headline', $this->ad->fresh()->title);

        $decisionUrl = route('admin.ads.revisions.decide', [$this->ad->id, $revision->id]);
        $this->actingAs($this->owner)->post($decisionUrl, ['decision' => 'approve'])->assertRedirect(route('admin.auth.login'));
        $admin = AdBuilderFixtures::createUser('campaign-admin');
        $admin->update(['role' => \App\Enums\User\UserRole::ADMIN]);
        $this->actingAs($admin)->post($decisionUrl, ['decision' => 'approve'])->assertRedirect();
        $updated = $this->ad->fresh();
        $this->assertSame('Approved replacement', $updated->title);
        $this->assertSame(AdStatus::PAUSED, $updated->status);
        $this->assertEquals(4, $updated->spent_budget);
    }

    public function test_boosted_image_gallery_preserves_the_reviewed_order_after_revision_approval(): void
    {
        $post = \App\Models\Post::withoutEvents(fn () => \App\Models\Post::create([
            'user_id' => $this->owner->id, 'type' => 'image', 'status' => 'active',
            'title' => 'Gallery campaign', 'content' => 'Two different images.',
        ]));
        foreach (['first' => 720, 'second' => 1280] as $name => $width) {
            $path = "posts/{$name}.jpg";
            Storage::disk('public')->put($path, $name);
            $post->media()->create([
                'source_path' => $path, 'type' => MediaType::IMAGE, 'status' => MediaStatus::PROCESSED,
                'disk' => 'public', 'mime' => 'image/jpeg', 'extension' => 'jpg', 'size' => strlen($name),
                'metadata' => ['dimensions' => ['width' => $width, 'height' => 720]],
            ]);
        }
        $this->ad->update([
            'status' => AdStatus::PUBLISHED, 'approval' => AdApproval::APPROVED,
            'source_type' => 'post', 'source_post_id' => $post->id, 'type' => 'image',
            'total_budget' => 20, 'title' => $post->title, 'content' => $post->content, 'cta_type' => 'NO_BUTTON',
        ]);
        $revisions = app(\App\Services\Ad\CampaignRevisions::class);
        $draft = $revisions->start($this->owner->id, $this->ad->id);
        $component = Livewire::actingAs($this->owner)->test(Upsert::class, ['adData' => $draft, 'upsertType' => 'create']);
        $this->review($component)->assertSee('first.jpg')->assertSee('second.jpg')
            ->call('confirmSave')->assertHasNoErrors();

        $revisions->decide($this->ad->id, $draft->campaignRevision()->firstOrFail()->id, null);
        $updated = $this->ad->fresh();
        $request = \Illuminate\Http\Request::create('/?placement=feed');
        $data = (new \App\Http\Resources\Ad\AdResource($updated))->toArray($request);
        $this->assertSame([720, 1280], array_column(array_column(array_column($data['media_items'], 'metadata'), 'dimensions'), 'width'));
        $this->assertSame(['first', 'second'], $updated->media()->orderBy('id')->get()
            ->map(fn ($item) => Storage::disk('public')->get($item->source_path))->all());
    }

    public function test_rejected_update_leaves_delivery_fields_unchanged_and_can_be_reworked(): void
    {
        $this->ad->update([
            'status' => AdStatus::PUBLISHED, 'approval' => AdApproval::APPROVED,
            'total_budget' => 20, 'title' => 'Live headline',
        ]);
        $revisions = app(\App\Services\Ad\CampaignRevisions::class);
        $draft = $revisions->start($this->owner->id, $this->ad->id);
        $revision = $draft->campaignRevision;
        $this->assertTrue($revisions->submit($revision, $this->owner->id,
            fn () => $draft->update(['title' => 'Proposed headline'])));
        $next = $revisions->start($this->owner->id, $this->ad->id);
        $this->assertNotSame($draft->id, $next->id);
        $this->assertSame('Proposed headline', $next->title);

        $revisions->decide($this->ad->id, $revision->id, 'Please revise this headline.');
        $this->assertSame('rejected', $revision->fresh()->state);
        $this->assertSame('Live headline', $this->ad->fresh()->title);
        $this->assertSame(AdStatus::PUBLISHED, $this->ad->fresh()->status);
    }

    public function test_other_users_cannot_mount_the_builder(): void
    {
        Livewire::actingAs(AdBuilderFixtures::createUser('intruder'))->test(Upsert::class, ['adData' => $this->ad, 'upsertType' => 'create'])->assertForbidden();
    }

    public function test_existing_ad_budget_is_immutable_and_paused_status_is_preserved(): void
    {
        config(['ads.campaign_revisions_enabled' => false]);
        $this->ad->update(['status' => AdStatus::PAUSED, 'approval' => AdApproval::APPROVED, 'total_budget' => 20]);
        $component = $this->validBuilder('edit')->set('formData.total_budget', 30)->call('requestConfirmation')->assertHasErrors('formData.total_budget');
        $component->set('formData.total_budget', 20)->call('editStep', 1);
        $this->review($component)->call('confirmSave')->assertHasNoErrors()->assertRedirect();
        $this->assertSame(AdStatus::PAUSED, $this->ad->fresh()->status);
    }

    public function test_duplicate_publish_from_an_old_snapshot_does_not_reapply_changes(): void
    {
        $first = $this->validBuilder();
        $this->review($first);
        $second = $this->builder()->assertSet('currentStep', 6)->call('requestConfirmation')->assertSet('confirming', true);
        $first->call('confirmSave')->assertHasNoErrors();
        $second->call('confirmSave')->assertHasErrors('save');
        $this->assertEquals(20, $this->ad->fresh()->total_budget);
    }

    public function test_new_image_creatives_keep_all_selected_placements_for_review(): void
    {
        $builder = $this->validBuilder();
        $builder->set('formData.placement_flags', ['feed', 'reels', 'sidebar'])
            ->call('nextStep')->assertHasNoErrors()->assertSet('currentStep', 2)
            ->call('nextStep')->assertHasNoErrors()->assertSet('currentStep', 3)
            ->assertSet('formData.placement_flags', ['feed', 'reels', 'sidebar']);
        $this->assertSame(AdStatus::DRAFT, $this->ad->fresh()->status);
    }

    public function test_reels_cannot_be_submitted_while_processing(): void
    {
        $this->upload('video', 'uploading');
        $builder = $this->builder()
            ->set('formData.title', 'One creative for every placement')
            ->set('formData.content', 'An offer with a video.')
            ->set('formData.cta_type', 'NO_BUTTON')->set('formData.total_budget', 20)
            ->set('formData.media_type', 'video')->set('formData.placement_flags', ['feed', 'reels', 'sidebar']);
        for ($step = 1; $step <= 4; $step++) $builder->call('nextStep')->assertHasNoErrors();
        $builder->call('nextStep')->assertHasErrors('creative');
        $this->assertSame(\App\Enums\Ad\CampaignStatus::DRAFT, $this->ad->fresh()->campaign_status);
        $this->assertNull($this->ad->fresh()->creative_submitted_at);

    }

    public function test_crop_is_saved_and_changes_invalidate_approval(): void
    {
        $builder = $this->validBuilder();
        $builder->call('setReelsCrop', 20, 70, true)
            ->assertSet('formData.media_presentation.reels.approved', true)
            ->call('saveDraft')->assertHasNoErrors();
        $this->assertEquals(20, data_get($this->ad->fresh()->builder_payload, 'form.media_presentation.reels.x'));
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

    public function test_expiry_cleanup_preserves_ready_media_linked_to_a_saved_draft(): void
    {
        Queue::fake();
        $upload = $this->upload('image', 'ready');
        $upload->update(['expires_at' => now()->subDay()]);

        $this->artisan('media:reconcile-publications')->assertSuccessful();
        $this->assertSame('ready', $upload->fresh()->status);
        $this->assertSame(AdStatus::DRAFT, $this->ad->fresh()->status);
        $this->assertNull($this->ad->fresh()->creative_submitted_at);

        $this->ad->update(['creative_upload_id' => null]);
        $this->artisan('media:reconcile-publications')->assertSuccessful();
        $this->assertSame('cancelled', $upload->fresh()->status);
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
            $recording = $seconds === 30;
            $path = 'source-'.Str::uuid().($recording ? '.webm' : '.mp4');
            (new \Symfony\Component\Process\Process([$ffmpeg, '-hide_banner', '-loglevel', 'error',
                '-f', 'lavfi', '-i', 'color=size=160x90:rate=10', '-t', (string) $seconds,
                '-c:v', $recording ? 'libvpx-vp9' : 'libx264', '-pix_fmt', 'yuv420p', ...($recording ? ['-live', '1'] : []),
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
                $output = Storage::disk('public')->path($asset['source_path']);
                $codec = (new \Symfony\Component\Process\Process([$ffprobe, '-v', 'error', '-select_streams', 'v:0',
                    '-show_entries', 'stream=codec_name', '-of', 'csv=p=0', $output]))->mustRun()->getOutput();
                $this->assertSame('h264', trim($codec));
                if (! $recording) {
                    $streamHash = fn ($file) => (new \Symfony\Component\Process\Process([$ffmpeg, '-v', 'error',
                        '-i', $file, '-map', '0:v:0', '-c', 'copy', '-f', 'hash', '-']))->mustRun()->getOutput();
                    $this->assertSame($streamHash(Storage::disk('local')->path($path)), $streamHash($output));
                }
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
