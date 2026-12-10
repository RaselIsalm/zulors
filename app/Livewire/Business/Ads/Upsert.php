<?php

namespace App\Livewire\Business\Ads;

use Throwable;
use App\Models\Ad;
use App\Models\Media;
use App\Models\Post;
use App\Models\User;
use App\Rules\X\XRule;
use Livewire\Component;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use App\Services\Ad\AdCreativeUpload;
use App\Services\Ad\AdImageGallery;
use App\Services\Ad\CampaignReviewBudget;
use App\Services\Ad\FixedViewCampaignBudget;
use App\Services\Ad\CampaignCreativeList;
use App\Services\Ad\CampaignRevisions;
use App\Services\Ad\AdCreativeTransfer;
use App\Services\Ad\AdBuilderPersistence;
use App\Services\Ad\AdDestinationResolver;
use App\Enums\Ad\AdStatus;
use App\Enums\Ad\AdApproval;
use App\Enums\Post\PostStatus;
use App\Enums\Post\PostType;
use Livewire\WithFileUploads;
use App\Enums\Media\MediaType;
use App\Enums\Media\MediaStatus;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use App\Services\Timeline\TopicExtractionService;
use App\Services\Ad\AdUrlNormalizer;
use App\Services\Ad\AdInterestCatalog;
use App\Services\Ad\AdRewardService;
use App\Services\Ad\BangladeshAdBudget;

class Upsert extends Component
{
    use WithFileUploads;

    #[Locked]
    public Ad $adData;
    #[Locked] public ?string $editorToken = null;
    #[Locked] public array $temporaryVideoMetadata = [];
    #[Locked]
    public string $upsertType;
    public $formData = [];
    public string $campaignName = '';
    #[Locked] public ?int $revisionId = null;
    public $creative = null;
    public $reelsCreative = null;
    public ?string $directCreativeId = null;
    public ?array $creativeList = null;
    #[Locked]
    public $adMedia = null;
    public array $targetTopicChips = [];

    #[Locked] public int $currentStep = 1;
    #[Locked] public int $completedStep = 0;
    #[Locked] public string $reviewFingerprint = '';
    #[Locked] public ?string $submissionToken = null;
    #[Locked] public string $savedVersion = '';
    #[Locked] public bool $removeMain = false;
    #[Locked] public bool $removeReels = false;
    #[Locked] public bool $confirming = false;
    public string $savedMessage = '';
    #[Locked] public string $scheduleClock = '';

    public function hydrate(): void
    {
        if (! $this->adData->exists && $this->editorToken) $this->adData = $this->emptyCampaign();
        $this->authorizeOwner();
    }

    private function emptyCampaign(): Ad
    {
        return (new Ad(['user_id' => me()->id, 'status' => AdStatus::DRAFT, 'created_at' => now()]))
            ->setRelation('user', me());
    }

    private function authorizeOwner(): void
    {
        abort_unless(auth()->check() && (int) $this->adData->user_id === (int) me()->id, 403);
    }

    public function mount(?Ad $adData = null, bool $manual = false, bool $reuseLoadedCampaign = false)
    {
        $this->adData = $adData ?? $this->emptyCampaign();
        $this->authorizeOwner();
        $resume = ! $adData?->exists ? request()->string('draft_session')->toString() : '';
        $this->editorToken = $manual ? (Str::isUuid($resume) ? $resume : (string) Str::uuid()) : null;
        if ($this->adData->exists && ! $reuseLoadedCampaign) $this->adData = $this->adData->fresh();
        $this->revisionId = $this->adData->campaignRevision?->id;
        if ($this->revisionId) {
            abort_unless(config('ads.campaign_revisions_enabled') && $this->adData->campaignRevision->state === 'draft', 404);
        }
        $this->campaignName = $this->adData->campaign_name ?? '';
        $this->directCreativeId = $this->adData->creative_upload_id;
        $this->creativeList = $this->adData->creative_manifest;
        $media = $this->adData->exists
            ? $this->adData->loadMissing('media')->media
            : new \Illuminate\Database\Eloquent\Collection();
        $this->savedVersion = $this->adData->exists
            ? app(AdBuilderPersistence::class)->version($this->adData, $media->pluck('id')->sort()->values()->all())
            : '';
        $this->adMedia = $this->mainMedia($media);
        $sourceType = $this->adData->source_type ?: 'creative';
        $ctaType = $this->adData->cta_type ?: ($sourceType === 'post'
            ? (filled($this->adData->target_url) ? 'VISIT_WEBSITE' : 'NO_BUTTON')
            : 'SEND_MESSAGE');
        $noButton = __('business/ads.form.cta_presets.no_button');
        $savedStart = $this->adData->start_at?->copy()->setTimezone($this->scheduleTimezone());

        $this->formData = [
            'media_presentation' => $this->adData->media_presentation,
            'source_type' => $sourceType,
            'source_post_id' => $this->adData->source_post_id,
            'product_mode' => (bool) $this->adData->promoted_product_id,
            'product_id' => $this->adData->promoted_product_id,
            'objective' => $this->adData->objective ?: 'traffic',
            'placement_flags' => $this->adData->placement_flags ?? ($this->adData->exists ? ['feed'] : ['feed', 'reels', 'sidebar']),
            'cta_type' => $ctaType,
            'destination_type' => $this->adData->destination_type ?: 'external_url',
            'start_at' => $this->adData->start_at?->setTimezone(config('app.timezone', 'UTC'))->format('Y-m-d\\TH:i'),
            'end_at' => $this->adData->end_at?->setTimezone(config('app.timezone', 'UTC'))->format('Y-m-d\\TH:i'),
            'frequency_cap' => $this->adData->frequency_cap,
            'target_category' => $this->adData->target_category,
            'campaign_audience' => ($this->adData->campaign_audience ?? []) + array_fill_keys(['country', 'city', 'language', 'age_band', 'gender'], null),
            'media_type' => $this->adData->type ?: MediaType::IMAGE->value,
            'title' => $this->adData->title,
            'content' => $this->adData->content,
            'cta_text' => $ctaType === 'NO_BUTTON'
                ? $noButton
                : ($this->adData->cta_text ?: __('business/ads.form.cta_presets.send_message')),
            'cta_message' => $this->adData->cta_message,
            'message_greeting' => $this->adData->message_greeting,
            'total_budget' => $this->adData->total_budget,
            'price_per_view' => $this->adData->price_per_view ?: config('ads.price_per_view'),
            'billing_mode' => FixedViewCampaignBudget::billsClicks($this->adData) ? 'click' : 'view',
            'target_topics' => $this->adData->target_topics_text,
            'target_url' => $ctaType === 'NO_BUTTON' ? null : $this->adData->target_url,
            'schedule_mode' => $savedStart ? 'scheduled' : 'automatic',
            'start_date' => $savedStart?->format('Y-m-d'),
            'start_time' => $savedStart?->format('H:i'),
            'daily_budget' => $this->adData->daily_budget,
            'duration_days' => $this->adData->duration_days ?? 7,
            'renew_once' => (bool) $this->adData->renew_once,
            'delivery_schedule' => array_intersect_key($this->adData->delivery_schedule ?? [], array_flip(['days', 'from', 'until'])),
            'utm_parameters' => $this->adData->utm_parameters ?? [],
        ];

        foreach (['title', 'content', 'cta_text'] as $field) {
            $this->formData[$field] = html_entity_decode((string) $this->formData[$field], ENT_QUOTES, 'UTF-8');
        }
        if ($this->adData->status === AdStatus::DRAFT && ! $this->adData->total_budget) $this->formData['total_budget'] = null;
        $this->targetTopicChips = $this->normalizeTopicList($this->adData->target_topics ?: []);
        if ($this->adData->status === AdStatus::DRAFT && $this->adData->builder_payload) {
            $payload = $this->adData->builder_payload;
            $savedForm = $payload['form'] ?? [];
            unset($savedForm['headline'], $savedForm['primary_text']);
            $this->formData = array_replace($this->formData, $savedForm);
            $this->targetTopicChips = $payload['topics'];
            $this->currentStep = (int) $this->adData->current_step;
            $this->completedStep = (int) $this->adData->completed_step;

            if ($this->currentStep === 6 && ! $this->adData->creative_submitted_at) {
                try {
                    $this->validateBuilder();
                    $this->reviewFingerprint = $this->fingerprint();
                } catch (ValidationException $error) {
                    $this->setErrorBag(new \Illuminate\Support\MessageBag($error->errors()));
                }
            }
        }
        if ($this->adData->status === AdStatus::DRAFT && ! $this->adData->builder_payload
            && $this->adData->source_type && ! $this->revisionId && ! $this->adData->creative_submitted_at) {
            $this->restoreLegacyProgress();
        }
        // Keep new campaigns and older incomplete drafts ready to submit with clear budget values.
        // A campaign total is the hard lifetime cap, so its daily cap may be higher than the remaining total.
        if ($this->isNewCampaign()) {
            if (blank($this->formData['total_budget'] ?? null)) {
                $this->formData['total_budget'] = config('ads.campaign_budget_defaults.total', 10);
            }
            if ($this->usesFixedViewBudget() && blank($this->formData['daily_budget'] ?? null)) {
                $this->formData['daily_budget'] = config('ads.campaign_budget_defaults.daily', 4);
            }
        }
        if ($this->adData->creative_submitted_at) {
            $this->currentStep = 2;
            $this->completedStep = 1;
        }
        if ($this->usesBangladeshBudget()) {
            $this->targetTopicChips = array_slice(array_values(array_unique(array_intersect(
                array_map(AdInterestCatalog::canonical(...), $this->targetTopicChips), array_keys(AdInterestCatalog::TOPICS),
            ))), 0, AdInterestCatalog::MAX_SELECTED);
            if (! in_array($this->formData['target_category'], AdInterestCatalog::CATEGORY_KEYS, true)) {
                $this->formData['target_category'] = null;
            }
        }
    }

    private function restoreLegacyProgress(): void
    {
        foreach ($this->stepFields() as $step => $fields) {
            try {
                $this->validateBuilder($step);
                $this->completedStep = $step;
            } catch (ValidationException) {
                $this->currentStep = $step;

                return;
            }
        }

        try {
            $this->validateBuilder();
            $this->currentStep = 6;
            $this->reviewFingerprint = $this->fingerprint();
        } catch (ValidationException) {
            // The validator positions the editor at the first step that needs attention.
        }
    }

    private function directCreative()
    {
        if ($this->creativeList !== null || $this->upsertType !== 'create' || ($this->formData['source_type'] ?? '') !== 'creative'
            || ! $this->directCreativeId) {
            return null;
        }
        $transfer = app(AdCreativeTransfer::class);
        $ad = $this->adData->exists ? $this->adData->fresh() : $this->adData;
        $upload = $this->editorToken
            ? $transfer->selected($ad, $this->editorToken, $this->directCreativeId)
            : $transfer->current($ad);

        return $upload?->id === $this->directCreativeId && $upload->items->first()?->type === ($this->formData['media_type'] ?? null)
            && ! in_array($upload->status, ['cancelled', 'published'], true) ? $upload : null;
    }

    public function updatedDirectCreativeId(): void
    {
        if (! $this->editorToken) $this->formData['media_presentation'] = null;
        $this->invalidateReview(2);
        $this->resetValidation('creative');
    }

    public function updatedCreative(): void
    {
        $this->formData['media_presentation'] = null;
        $this->invalidateReview(2);
        $this->validateUpload('creative');
    }

    public function updatedReelsCreative(): void
    {
        $this->formData['media_presentation'] = null;
        $this->invalidateReview(2);
        $this->validateUpload('reelsCreative');
    }

    private function validateUpload(string $property): void
    {
        if (! $this->{$property}) return;
        $reels = $property === 'reelsCreative';
        $video = $reels || ($this->formData['media_type'] ?? '') === 'video';
        $config = config('ads.ad.validation.' . ($video ? 'video' : 'creative'));
        try {
            if ($reels && ! in_array('reels', $this->formData['placement_flags'] ?? [], true)) {
                throw ValidationException::withMessages([$property => __('business/ads.builder.enable_reels')]);
            }
            if (! $reels && ($this->formData['source_type'] ?? '') === 'post') {
                throw ValidationException::withMessages([$property => __('business/ads.form.creative_post_mode')]);
            }
            $this->validate([$property => ['required', $video ? 'file' : 'image', 'mimes:' . $config['mimes'], 'mimetypes:' . $config['mimetypes'], 'max:' . $config['max']]]);
            if ($video) {
                $metadata = app(AdCreativeUpload::class)->inspectVideo($this->{$property}, $reels);
                $this->temporaryVideoMetadata[$property] = [
                    'file' => $this->{$property}->getFilename(),
                    'dimensions' => $metadata['dimensions'],
                ];
            }
            $this->resetValidation($property);
        } catch (ValidationException $e) {
            $this->{$property} = null;
            throw $e;
        } catch (Throwable $e) {
            report($e);
            $this->{$property} = null;
            throw ValidationException::withMessages([$property => __('business/ads.builder.invalid_media')]);
        }
    }

    private function invalidateReview(int $step = 1): void
    {
        $this->reviewFingerprint = '';
        $this->submissionToken = null;
        $this->confirming = false;
        $this->savedMessage = '';
        $this->completedStep = min($this->completedStep, $step - 1);
        if ($this->currentStep === 6) $this->currentStep = $step;
    }

    private function stepFields(): array
    {
        $fields = AdBuilderPersistence::STEP_FIELDS;
        if ($this->editorToken) return $fields;

        // Pre-existing server-driven callers use the original field order.
        $fields[1] = [...$fields[1], 'title'];
        $fields[3] = array_diff($fields[3], ['title']);
        $fields[4] = [...$fields[4], 'duration_days'];
        $fields[5] = array_diff($fields[5], ['duration_days']);

        return $fields;
    }

    public function setReelsCrop(float $x, float $y, bool $approved = false): void
    {
        $this->authorizeOwner();
        if ($approved && $this->directCreative() && $this->directCreative()->status !== 'ready') {
            throw ValidationException::withMessages(['formData.media_presentation' => __('business/ads.builder.crop_required')]);
        }
        $this->formData['media_presentation'] = ['reels' => [
            'x' => max(0, min(100, $x)), 'y' => max(0, min(100, $y)), 'approved' => $approved,
        ]];
        $this->invalidateReview(2);
    }

    public function updatedFormData($value, $key): void
    {
        if (in_array($key, ['source_type', 'source_post_id', 'media_type'], true)) $this->formData['media_presentation'] = null;
        if (in_array($key, ['media_presentation.reels.x', 'media_presentation.reels.y'], true)) $this->formData['media_presentation']['reels']['approved'] = false;
        if ($key === 'destination_type' && $value === 'zulors_message') {
            $this->formData['target_url'] = null;
            $this->formData['cta_type'] = 'SEND_MESSAGE';
            $this->formData['cta_text'] = __('business/ads.builder.ctas.SEND_MESSAGE');
        }
        if ($key === 'cta_type') {
            $labels = __('business/ads.builder.ctas');
            $this->formData['cta_text'] = $labels[$value] ?? '';
            if ($value === 'NO_BUTTON') $this->formData['target_url'] = null;
        }
        if (str_starts_with((string) $key, 'placement_flags') && ! in_array('reels', $this->formData['placement_flags'] ?? [], true)) $this->reelsCreative = null;
        foreach ($this->stepFields() as $step => $fields) {
            if (in_array(explode('.', (string) $key)[0], $fields, true)) {
                $this->invalidateReview($step);
                return;
            }
        }
    }

    public function editStep(int $step): void
    {
        if ($step >= 1 && $step <= min(6, $this->completedStep + 1)) {
            if ($step === 6) {
                $this->validateBuilder();
                $this->reviewFingerprint = $this->fingerprint();
            }
            $previous = $this->currentStep;
            $this->currentStep = $step;
            $this->confirming = false;
            if (! $this->editorToken && $this->upsertType === 'create' && ! $this->adData->creative_submitted_at) {
                try {
                    if ($this->saveDraft() !== true) $this->currentStep = $previous;
                } catch (ValidationException $error) {
                    $this->currentStep = $previous;
                    throw $error;
                }
            }
            $this->dispatch('ad-step-focus');
        }
    }

    public function nextStep(): void
    {
        if ($this->currentStep >= 6) { $this->requestConfirmation(); return; }
        $previous = $this->currentStep;
        $previousCompleted = $this->completedStep;
        $this->validateBuilder($this->currentStep);
        $this->completedStep = max($this->completedStep, $this->currentStep);
        if ($this->currentStep === 5) {
            $this->validateBuilder();
            $this->reviewFingerprint = $this->fingerprint();
        }
        $this->currentStep = min(6, $this->currentStep + 1);
        if (! $this->editorToken && $this->upsertType === 'create') {
            try {
                if ($this->saveDraft() !== true) {
                    $this->currentStep = $previous;
                    $this->completedStep = $previousCompleted;
                    return;
                }
            } catch (ValidationException $error) {
                $this->currentStep = $previous;
                $this->completedStep = $previousCompleted;
                throw $error;
            }
        }
        $this->dispatch('ad-step-focus');
    }

    public function requestConfirmation(): void
    {
        $this->validateBuilder();
        if ($this->currentStep !== 6 || ! hash_equals($this->reviewFingerprint, $this->fingerprint())) {
            $this->addError('save', __('business/ads.builder.review_again'));
            return;
        }
        $this->confirming = true;
        $this->dispatch('ad-confirmation-focus');
    }

    public function prepareReview(?string $version = null): void
    {
        $this->authorizeOwner();
        if ($this->upsertType === 'create' && $this->adData->exists) {
            $ad = $this->adData->fresh();
            $saved = app(AdBuilderPersistence::class)->version($ad);
            if ($ad->status !== AdStatus::DRAFT || $ad->creative_submitted_at || $ad->draft_deleted_at
                || ($ad->campaignRevision && $ad->campaignRevision->state !== 'draft')
                || ! hash_equals($saved, $version ?? '')) {
                throw ValidationException::withMessages(['save' => __('business/ads.builder.conflict')]);
            }

            $this->adData = $ad;
            $this->savedVersion = $saved;
            if (! $this->editorToken) {
                $this->directCreativeId = $ad->creative_upload_id;
                $this->campaignName = $ad->campaign_name ?? '';
                $savedForm = $ad->builder_payload['form'] ?? [];
                unset($savedForm['headline'], $savedForm['primary_text']);
                $this->formData = array_replace($this->formData, $savedForm);
                $this->targetTopicChips = $ad->builder_payload['topics'] ?? $this->targetTopicChips;
            }
            $this->refreshAdMedia();
        }

        $this->validateBuilder();
        if (! $this->usesBangladeshBudget() && $this->upsertType === 'create' && $this->scheduleDate('end_at')?->isPast()) {
            $this->currentStep = 5;
            $this->dispatch('ad-validation-focus', field: 'formData.end_at');
            throw ValidationException::withMessages(['formData.end_at' => __('Choose an end date in the future.')]);
        }

        $this->currentStep = 6;
        $this->completedStep = 5;
        $this->reviewFingerprint = $this->fingerprint();
        $this->submissionToken = (string) \Illuminate\Support\Str::uuid();
        $this->confirming = true;
        $this->dispatch('ad-confirmation-focus');
    }

    public function cancelConfirmation(): void
    {
        $this->confirming = false;
        $this->submissionToken = null;
        $this->dispatch('ad-confirmation-cancelled');
    }

    public function confirmSave()
    {
        if ($this->currentStep !== 6 || ! $this->confirming || ! hash_equals($this->reviewFingerprint, $this->fingerprint())) {
            $this->addError('save', __('business/ads.builder.review_again'));
            return;
        }
        if ($redirect = $this->existingSubmission()) return $redirect;

        try {
            if ($this->adData->exists) return $this->persistForm();

            return $this->persistNew(function (bool $created) {
                if (! $created) {
                    abort_unless($result = $this->existingSubmission(), 409);
                    return $result;
                }

                $result = $this->persistForm();
                if ($result === false) throw ValidationException::withMessages(['save' => __('business/ads.builder.save_error')]);

                return $result ?? redirect()->route('business.ads.edit', $this->adData);
            });
        } catch (ValidationException $error) {
            if ($redirect = $this->existingSubmission()) return $redirect;
            throw $error;
        }
    }

    private function existingSubmission()
    {
        if (! $this->submissionToken || $this->upsertType !== 'create' || ! $this->adData->exists) return null;

        $ad = $this->adData->fresh();
        if (data_get($ad?->builder_payload, 'submission_receipt') !== $this->submissionToken) return null;

        if ($this->revisionId && $ad->campaignRevision) return redirect()->route('business.ads.show', $ad->campaignRevision->ad_id);

        return redirect()->route($ad->creative_submitted_at ? 'business.ads.edit' : 'business.ads.index',
            $ad->creative_submitted_at ? [$ad] : []);
    }

    private function fingerprint(): string
    {
        $post = ($this->formData['source_type'] ?? '') === 'post' ? $this->selectedSourcePost() : null;
        return hash('sha256', json_encode([$this->campaignName, $this->formData, $this->targetTopicChips,
            $this->usesFixedViewBudget() ? $this->fixedRateCents() : null,
            $this->creative?->getFilename(), $this->reelsCreative?->getFilename(), $this->directCreativeId, $this->removeMain, $this->removeReels,
            $this->creativeList, $post?->only(['id', 'title', 'content']), $post?->media->map(fn (Media $media) => [
                $media->id, $media->status->value, CampaignCreativeList::framingKey($media),
            ])->all()]));
    }

    private function submissionCreatives(): ?array
    {
        if ($this->creativeList === null) return null;

        $list = app(CampaignCreativeList::class);
        $manifest = $list->validate($this->creativeList);
        if ($this->formData['product_mode'] ?? false) return ['items' => [], 'reels_id' => null];
        $source = $this->formData['source_type'] ?? '';
        if ($source === 'post') {
            return ['items' => [], 'reels_id' => null];
        } elseif ($source === 'creative') {
            $manifest['items'] = array_map(function ($item) {
                unset($item['placements']);

                return $item;
            }, $manifest['items']);
        }
        if (in_array('reels', $this->formData['placement_flags'] ?? [], true)) {
            if ($source === 'creative') {
                $rows = $list->read($this->adData, $this->editorToken, $manifest);
                $row = $list->reelsRow($rows, null);
                $legacy = $rows->firstWhere('entry.id', $manifest['reels_id']);
                $manifest['reels_id'] = $legacy && $legacy['entry']['reels_only'] && $list->rowMedia($legacy)?->type->isVideo()
                    ? $legacy['entry']['id'] : ($row['entry']['id'] ?? null);
            }
        } else {
            $manifest['reels_id'] = null;
        }
        $manifest['items'] = array_values(array_filter($manifest['items'], fn ($item) => ! $item['reels_only'] || $item['id'] === $manifest['reels_id']));

        return $manifest;
    }

    private function reelsMediaForReview(?array $manifest): ?Media
    {
        if (($this->formData['source_type'] ?? '') === 'post') {
            return CampaignCreativeList::postMedia($this->selectedSourcePost())->first();
        }
        if ($manifest !== null && $manifest['reels_id'] !== null) {
            $list = app(CampaignCreativeList::class);
            $row = $list->reelsRow($list->read($this->adData, $this->editorToken, $manifest), $manifest['reels_id']);

            return $row ? $list->rowMedia($row) : null;
        }
        if ($manifest === null && ($temporary = $this->temporaryReelsMedia())) return $temporary;
        if ($manifest === null && ! $this->removeReels && $this->adData->reelsMedia) return $this->adData->reelsMedia;
        return $manifest === null && ! $this->removeMain
            ? (CampaignCreativeList::readyMedia($this->directCreative()) ?? $this->adMedia->first()) : null;
    }

    private function temporaryReelsMedia(): ?Media
    {
        if (($this->formData['source_type'] ?? '') !== 'creative'
            || ($this->formData['product_mode'] ?? false)
            || ($this->formData['media_type'] ?? '') !== 'video') return null;

        $field = 'creative';
        $file = $this->creative;
        $metadata = $this->temporaryVideoMetadata[$field] ?? [];
        if (! $file || ($metadata['file'] ?? null) !== $file->getFilename()) return null;

        return new Media([
            'type' => MediaType::VIDEO, 'status' => MediaStatus::PROCESSED,
            'disk' => 'temporary', 'source_path' => $metadata['file'],
            'metadata' => ['display_dimensions' => $metadata['dimensions']],
        ]);
    }

    private function validateBuilder(?int $step = null, bool $draft = false): void
    {
        $this->resetValidation();
        try {
            if (($step === null || $step === 3) && filled($this->formData['target_url'] ?? null)
                && ($this->formData['cta_type'] ?? '') !== 'NO_BUTTON'
                && ($this->formData['destination_type'] ?? '') !== 'zulors_message') {
                try { $this->formData['target_url'] = app(AdUrlNormalizer::class)->normalize($this->formData['target_url']); }
                catch (\InvalidArgumentException $e) { throw ValidationException::withMessages(['formData.target_url' => $e->getMessage()]); }
            }
            $rules = $this->getRules($draft);
            if ($step !== null) {
                $fields = $this->stepFields()[$step] ?? [];
                $rules = array_filter($rules, fn($key) => in_array((str_starts_with($key, 'targetTopicChips') ? 'target_topics' : (explode('.', $key)[1] ?? '')), $fields, true), ARRAY_FILTER_USE_KEY);
            }
            $this->validate($rules, [
                'formData.placement_flags.required' => __('business/ads.builder.required_placements'),
                'formData.placement_flags.min' => __('business/ads.builder.required_placements'),
            ], attributes: collect($this->formData)->mapWithKeys(fn($value, $key) => ['formData.' . $key => str_replace('_', ' ', $key)])->all());
            if (($step === null || $step === 5) && ! $this->usesBangladeshBudget()) {
                foreach (['start_at', 'end_at'] as $field) {
                    $date = $this->scheduleDate($field);
                    if ($date && $date->setTimezone(config('app.timezone', 'UTC'))->format('Y-m-d\\TH:i') !== $this->formData[$field]) {
                        throw ValidationException::withMessages(['formData.' . $field => __('business/ads.builder.invalid_schedule_time')]);
                    }
                }
            }
            if (($step === null || $step === 5) && $this->usesBangladeshBudget() && $this->isNewCampaign()
                && $this->plannedStart()?->lte(now())) {
                throw ValidationException::withMessages(['formData.start_date' => __('business/ads.schedule.future_start')]);
            }
            if ($step === null || $step === 2) {
                $this->validateUpload('creative');
                $this->validateUpload('reelsCreative');
                if (! $draft && ($this->formData['product_mode'] ?? false)) {
                    if (($this->formData['source_type'] ?? '') !== 'creative' || ! $this->selectedProduct()) {
                        throw ValidationException::withMessages(['formData.product_id' => __('Choose an available product from your Marketplace listings.')]);
                    }
                } elseif (($this->formData['source_type'] ?? '') === 'post') {
                    $post = $this->selectedSourcePost();
                    if ((! $draft || filled($this->formData['source_post_id'] ?? null)) && ! $post) {
                        throw ValidationException::withMessages(['formData.source_post_id' => __('business/ads.form.source_post_required')]);
                    }
                    if (! $draft && $post && ! $post->type->isTextified()
                        && CampaignCreativeList::postMedia($post)->isEmpty()) {
                        throw ValidationException::withMessages(['formData.source_post_id' => __('business/ads.builder.invalid_media')]);
                    }
                } elseif (! $draft && $this->creativeList !== null) {
                    $list = app(CampaignCreativeList::class);
                    $rows = $list->read($this->adData, $this->editorToken, $this->submissionCreatives());
                    if (! $rows->contains(fn ($row) => ! $row['entry']['reels_only'] && ($list->rowMedia($row)
                        || in_array($row['upload']?->status, ['queued', 'uploading', 'processing'], true)))) {
                        throw ValidationException::withMessages(['creative' => __('business/ads.form.creative_required')]);
                    }
                } elseif (! $draft && ! $this->creative) {
                    $direct = $this->directCreative();
                    $media = $this->removeMain ? null : $this->freshAdMedia()->first();
                    if ($direct && in_array($direct->status, ['failed', 'cancelled'], true)) {
                        throw ValidationException::withMessages(['creative' => __('business/ads.builder.upload_error')]);
                    }
                    if ($step === null && $direct && $direct->status !== 'ready') {
                        throw ValidationException::withMessages(['creative' => __('Wait for the creative to finish processing.')]);
                    }
                    if (! $direct && (! $media?->status->isProcessed() || $media->type->value !== $this->formData['media_type'])) {
                        throw ValidationException::withMessages(['creative' => __('business/ads.form.creative_required')]);
                    }
                }
            }
            if (! $draft && $step === null && ($manifest = $this->submissionCreatives()) !== null) {
                $list = app(CampaignCreativeList::class);
                $requiresMain = ($this->formData['source_type'] ?? '') === 'creative' && ! ($this->formData['product_mode'] ?? false);
                $placements = $this->formData['placement_flags'] ?? [];
                $list->assertReady($this->adData, $this->editorToken, $manifest, $placements, $requiresMain);
            }
            if (($step === null || $step === 4) && ($this->upsertType === 'edit' || $this->revisionId)
                && (float) $this->formData['total_budget'] !== (float) $this->adData->total_budget) {
                throw ValidationException::withMessages(['formData.total_budget' => __('business/ads.form.budget_edit')]);
            }
            if (! $draft && $step === null && $this->usesFixedViewBudget()
                && ($this->isNewCampaign() ? ($this->formData['billing_mode'] ?? null) === 'click' : FixedViewCampaignBudget::billsClicks($this->adData))
                && ($this->formData['cta_type'] ?? 'NO_BUTTON') === 'NO_BUTTON') {
                throw ValidationException::withMessages(['formData.cta_type' => __('Click billing requires an ad button. Choose a button or switch to impression billing.')]);
            }
            if (! $draft && ($step === null || $step === 1) && ($this->formData['product_mode'] ?? false)
                && $this->formData['placement_flags'] !== ['feed']) {
                throw ValidationException::withMessages(['formData.placement_flags' => __('Product ads use the Feed placement.')]);
            }
            if (! $draft && ($step === null || $step === 4)) {
                $listingPlacements = array_intersect($this->formData['placement_flags'] ?? [], \App\Services\Ad\CampaignListingDestination::PLACEMENTS);
                foreach ($listingPlacements as $placement) {
                    if (($this->formData['destination_type'] ?? null) !== 'external_url'
                        || ($this->formData['cta_type'] ?? null) === 'NO_BUTTON'
                        || ! app(\App\Services\Ad\CampaignListingDestination::class)->find(
                            $placement, $this->formData['target_url'] ?? null, me()->id
                        )) {
                        throw ValidationException::withMessages(['formData.placement_flags' => __(
                            'For :placement, add a website CTA in Content & CTA with the URL of your active Zulors listing.',
                            ['placement' => __('business/ads.form.'.$placement)]
                        )]);
                    }
                }
            }
            if (! $draft && ($step === null || $step === 2)) {
                $sourceType = $this->formData['source_type'] ?? '';
                $reelsSelected = in_array('reels', $this->formData['placement_flags'] ?? [], true);

                if ($sourceType === 'post' && $reelsSelected) {
                    $sourcePost = $this->selectedSourcePost();
                    if (CampaignCreativeList::postMedia($sourcePost)->isEmpty()) {
                        throw ValidationException::withMessages([
                            'creative' => __('business/ads.builder.reels_required'),
                        ]);
                    }
                }

            }
            if (! $draft && $step === null && in_array('stories', $this->formData['placement_flags'] ?? [], true)) {
                $list = app(CampaignCreativeList::class);
                $primary = isset($manifest) ? $list->read($this->adData, $this->editorToken, $manifest)
                    ->first(fn ($row) => ! $row['entry']['reels_only']) : null;
                $media = CampaignCreativeList::readyMedia($primary['replacement'] ?? $primary['upload'] ?? $this->directCreative())
                    ?? $primary['media'] ?? $this->adMedia->first();
                if ($this->formData['source_type'] !== 'creative' || $this->adData->promoted_product_id
                    || $this->formData['destination_type'] === 'zulors_message' || ! Ad::supportsStoryMedia($media)) {
                    throw ValidationException::withMessages(['formData.placement_flags' => __('Stories require a ready 9:16 image or video and a website or profile CTA.')]);
                }
            }
        } catch (ValidationException $e) {
            foreach (array_keys($e->errors()) as $key) {
                foreach ($this->stepFields() as $number => $fields) {
                    if (in_array((str_starts_with($key, 'targetTopicChips') ? 'target_topics' : (explode('.', $key)[1] ?? '')), $fields, true)
                        || ($number === 2 && (in_array($key, ['creative', 'reelsCreative', 'formData.media_presentation']) || str_starts_with($key, 'creativeList')))) {
                        $this->currentStep = $number;
                        $this->completedStep = min($this->completedStep, $number - 1);
                        break 2;
                    }
                }
            }
            $this->reviewFingerprint = '';
            $this->confirming = false;
            $this->dispatch('ad-validation-focus', field: array_key_first($e->errors()));
            throw $e;
        }
    }

    public function render()
    {
        $selectedPost = ($this->formData['source_type'] ?? '') === 'post'
            ? $this->selectedSourcePost()
            : null;
        $selectedProduct = $this->selectedProduct();

        $fixedBudget = $this->usesBangladeshBudget();
        $this->scheduleClock = now(BangladeshAdBudget::ZONE)->format('Y-m-d\TH:i');
        $budgetBalance = $fixedBudget ? app(AdRewardService::class)->getWalletSummary($this->adData->user)['balance'] + [
            'usd' => ($this->adData->user->wallet?->currency ?? config('app.default_currency')) === 'USD',
        ] : null;
        $schedule = $this->currentStep === 6 && $this->reviewFingerprint ? $this->billingFields() : [];
        $form = $schedule ? array_replace($this->formData, $schedule) : $this->formData;

        $manageCreatives = $this->editorToken && ! $this->adData->creative_submitted_at
            && (app(\App\Services\Media\Publication\PublicationService::class)->enabled(me()) || $this->creativeList !== null);
        $list = app(CampaignCreativeList::class);
        $manifest = $manageCreatives ? $list->initial($this->adData) : null;
        return view('livewire.business.ads.upsert', [
            'creativeManifest' => $manifest,
            'creativeRows' => $manifest === null ? [] : $list->describe($this->adData, $this->editorToken, $manifest),
            'selectedProduct' => $selectedProduct,
            'selectedSourcePost' => $selectedPost,
            'selectedBoostPost' => $selectedPost ? $this->boostPostSummary($selectedPost) : null,
            'previewData' => $this->previewData($selectedPost, $selectedProduct),
            'fixedBudget' => $fixedBudget,
            'fixedViewBudget' => $this->usesFixedViewBudget(),
            'suggestedTopics' => config('ads.campaign_topic_matching') ? array_values(array_diff(
                AdInterestCatalog::matchText(($this->formData['target_category'] ?? '').' '
                    .($selectedPost?->content ?? (($this->formData['title'] ?? '').' '.($this->formData['content'] ?? '')))),
                $this->targetTopicChips,
            )) : [],
            'fixedRateCents' => $this->fixedRateCents(),
            'canChooseBillingMode' => $this->usesFixedViewBudget() && $this->isNewCampaign(),
            'dailyBudgetMinimum' => $this->dailyBudgetMinimum(),
            'budgetBalance' => $budgetBalance,
            'dailyViewHistory' => $fixedBudget && $this->currentStep === 6
                ? app(BangladeshAdBudget::class)->historicalRange($this->formData['objective'], $this->formData['placement_flags'] ?? []) : null,
            'reviewBudget' => $this->currentStep === 6 && $this->reviewFingerprint
                ? app(CampaignReviewBudget::class)->summarize(
                    $this->adData,
                    $this->revisionId ? $this->adData->campaignRevision->ad
                        : ($this->upsertType === 'edit' ? $this->adData : null),
                    $form,
                    $fixedBudget ? ($schedule['start_at'] ?? null) : $this->scheduleDate('start_at'),
                    $fixedBudget ? ($schedule['end_at'] ?? null) : $this->scheduleDate('end_at'),
                ) : null,
        ]);
    }

    public function getRules(bool $draft = false)
    {
        $noButton = __('business/ads.form.cta_presets.no_button');
        $rules = [
            'formData.media_presentation' => ['nullable', 'array:reels'],
            'formData.media_presentation.reels' => ['sometimes', 'array:x,y,approved,asset'],
            'formData.media_presentation.reels.x' => ['required_with:formData.media_presentation.reels', 'numeric', 'between:0,100'],
            'formData.media_presentation.reels.y' => ['required_with:formData.media_presentation.reels', 'numeric', 'between:0,100'],
            'formData.media_presentation.reels.approved' => ['sometimes', 'boolean'],
            'formData.media_presentation.reels.asset' => ['nullable', 'regex:/\A[a-f0-9]{64}\z/'],
            'formData.source_type' => ['required', Rule::in(['creative', 'post'])],
            'formData.product_mode' => ['sometimes', 'boolean'],
            'formData.product_id' => ['nullable', 'integer', 'min:1'],
            'formData.objective' => ['required', Rule::in(['traffic', 'message', 'booking', 'offer', 'awareness', 'lead'])],
            'formData.placement_flags' => ['required', 'array', 'min:1'],
            'formData.placement_flags.*' => [Rule::in(\App\Services\Ad\AdDeliveryService::placements())],
            'formData.cta_type' => ['required', Rule::in(['NO_BUTTON', 'ORDER_NOW', 'BOOK_NOW', 'GET_OFFER', 'SIGN_UP', 'SEND_MESSAGE', 'LEARN_MORE', 'VISIT_WEBSITE', 'CALL_NOW', 'WHATSAPP_MESSAGE'])],
            'formData.destination_type' => ['required', Rule::in(['external_url', 'internal_post', 'profile', 'message', ...((config('ads.messenger_enabled') || $this->adData->destination_type === 'zulors_message') ? ['zulors_message'] : []), 'product', 'offer', 'booking', 'phone', 'whatsapp', ...(($this->formData['objective'] ?? null) === 'lead' ? ['lead_form'] : [])])],
            'formData.start_at' => ['nullable', 'date_format:Y-m-d\\TH:i'],
            'formData.end_at' => array_filter(['nullable', 'date_format:Y-m-d\\TH:i', filled($this->formData['start_at'] ?? null) ? 'after_or_equal:formData.start_at' : null]),
            'formData.frequency_cap' => ['nullable', 'integer', 'min:1', 'max:100'],
            ...\App\Services\Ad\CampaignDeliverySchedule::rules('formData.delivery_schedule', complete: ! $draft),
            ...\App\Services\Ad\AdDestinationResolver::utmRules('formData.utm_parameters'),
            'formData.target_category' => ['nullable', 'string', 'max:120'],
            'formData.cta_text' => [
                'required',
                'string',
                XRule::join('max', config('ads.ad.validation.cta_text.max'))
            ],
            'formData.cta_message' => ['nullable', 'string', 'max:500'],
            'formData.message_greeting' => ['nullable', 'string', 'max:250'],
            'formData.total_budget' => [
                'required',
                'numeric',
                XRule::join('min', config('ads.ad.validation.total_budget.min')),
                XRule::join('max', config('ads.ad.validation.total_budget.max'))
            ],
            'formData.price_per_view' => [
                'required',
                'numeric',
                XRule::join('min', config('ads.price_per_view_limits.min')),
                XRule::join('max', config('ads.price_per_view_limits.max'))
            ],
            'formData.target_topics' => ['nullable', 'string', 'max:' . config('ads.targeting.topics_max_length', 320)],
            ...\App\Services\Ad\CampaignAudience::rules('formData.campaign_audience'),
            'targetTopicChips' => ['array'],
            'targetTopicChips.*' => ['string', 'max:320'],
        ];

        $destinationType = $this->formData['destination_type'] ?? 'external_url';
        if ($this->usesFixedViewBudget()) {
            unset($rules['formData.price_per_view']);
            $rules['formData.total_budget'][] = 'decimal:0,2';
            if ($this->isNewCampaign()) {
                $rules['formData.billing_mode'] = ['required', 'in:view,click'];
            }
            $rules['formData.daily_budget'] = [
                'required', 'numeric', 'decimal:0,2', 'min:'.$this->dailyBudgetMinimum(),
            ];
        }
        $hasAdvertiserPhone = filled($this->adData->user?->phone);
        $hasSourcePost = ($this->formData['source_type'] ?? 'creative') === 'post'
            && filled($this->formData['source_post_id'] ?? null);
        $derivedDestination = in_array($destinationType, ['profile', 'zulors_message', 'lead_form'], true)
            || ($destinationType === 'internal_post' && $hasSourcePost)
            || ($destinationType === 'product' && ($this->formData['product_mode'] ?? false))
            || in_array($destinationType, ['phone', 'whatsapp'], true) && $hasAdvertiserPhone;

        if(($this->formData['cta_type'] ?? '') !== 'NO_BUTTON' && ($this->formData['cta_text'] ?? '') !== $noButton && ! $derivedDestination) {
            $rules['formData.target_url'] = [
                'required',
                'url',
                XRule::join('max', config('ads.ad.validation.target_url.max')),
            ];
        }

        if(($this->formData['source_type'] ?? 'creative') === 'post') {
            $rules['formData.source_post_id'] = ['required', 'integer'];
        }
        else {
            $rules['formData.media_type'] = ['required', Rule::in([MediaType::IMAGE->value, MediaType::VIDEO->value])];
            $rules['formData.title'] = [
                'required',
                'string',
                XRule::join('max', config('ads.ad.validation.title.max'))
            ];
            $rules['formData.content'] = [
                'required',
                'string',
                XRule::join('max', config('ads.ad.validation.content.max'))
            ];
        }

        if ($this->usesBangladeshBudget()) {
            unset($rules['formData.total_budget'], $rules['formData.price_per_view'], $rules['formData.end_at'], $rules['formData.start_at'], $rules['formData.target_topics']);
            if ($this->isNewCampaign()) {
                $rules['formData.daily_budget'] = ['required', 'numeric', 'decimal:0,2',
                    'min:'.max(config('ads.bangladesh.min_daily'), $this->fixedRateCents() / 100), 'max:'.config('ads.bangladesh.max_daily')];
                $rules['formData.duration_days'] = ['required', 'integer', 'between:1,'.config('ads.bangladesh.max_days')];
                $rules['formData.schedule_mode'] = ['required', Rule::in(['automatic', 'scheduled'])];
                $rules['formData.renew_once'] = ['sometimes', 'boolean'];
                if (($this->formData['schedule_mode'] ?? null) === 'scheduled') {
                    $rules['formData.start_date'] = ['required', 'date_format:Y-m-d'];
                    $rules['formData.start_time'] = ['required', 'date_format:H:i'];
                }
            }
            $rules['formData.target_category'] = ['nullable', Rule::in(AdInterestCatalog::CATEGORY_KEYS)];
            $rules['targetTopicChips'] = ['array', 'max:'.AdInterestCatalog::MAX_SELECTED];
            $rules['targetTopicChips.*'] = ['string', 'distinct', Rule::in(array_keys(AdInterestCatalog::TOPICS))];
        }

        if ($draft) {
            foreach ($rules as $key => &$constraints) {
                $constraints = array_map(fn($rule) => $rule === 'required' ? 'nullable' : $rule, $constraints);
                if ($key === 'formData.placement_flags') $constraints = array_diff($constraints, ['min:1']);
            }
            unset($constraints);
        }
        return $rules;
    }

    private function persistNew(callable $persist)
    {
        abort_unless($this->editorToken && config('ads.campaign_draft_writes_enabled'), 503);
        $empty = $this->adData;
        try {
            return DB::transaction(function () use ($persist) {
                $owner = User::query()->lockForUpdate()->findOrFail(me()->id);
                $draft = $owner->advertising()->firstOrCreate(['creation_token' => $this->editorToken], ['status' => AdStatus::DRAFT]);
                $this->adData = $draft->fresh();
                $this->savedVersion = app(AdBuilderPersistence::class)->version($this->adData);

                return $persist($draft->wasRecentlyCreated);
            });
        } catch (Throwable $error) {
            $this->adData = $empty;
            $this->savedVersion = '';
            throw $error;
        }
    }

    public function saveManualDraft(int $step, int $completed, string $version, string $mutation, array $state): array
    {
        $this->authorizeOwner();
        abort_unless($this->editorToken && $this->upsertType === 'create' && Str::isUuid($mutation)
            && $step >= 1 && $step <= 6 && $completed >= 0 && $completed <= 5, 422);
        $this->resetValidation('save');
        $request = validator($state, [
            'name' => ['nullable', 'string', 'max:120'], 'form' => ['required', 'array'],
            'topics' => ['present', 'array', 'max:30'], 'topics.*' => ['string', 'max:320'],
            'upload' => ['nullable', 'uuid'],
            'creatives' => ['nullable', 'array'],
        ]);
        if ($request->fails()) return ['errors' => $request->errors()->toArray()];
        $editing = [$this->campaignName, $this->formData, $this->targetTopicChips, $this->directCreativeId, $this->creativeList];
        $this->campaignName = $state['name'] ?? '';
        $this->formData = $state['form'];
        $this->targetTopicChips = $state['topics'];
        $this->directCreativeId = $state['upload'] ?? null;
        $this->creativeList = $state['creatives'] ?? $this->adData->creative_manifest;
        try {
            return $this->persistManualDraft($step, $completed, $version, $mutation);
        } catch (ValidationException $error) {
            $this->setErrorBag($error->validator->errors());

            return ['errors' => $error->errors()];
        } finally {
            [$this->campaignName, $this->formData, $this->targetTopicChips, $this->directCreativeId, $this->creativeList] = $editing;
        }
    }

    private function persistManualDraft(int $step, int $completed, string $version, string $mutation): array
    {
        $this->currentStep = min($step, $completed + 1);
        $this->completedStep = $completed;
        $values = $this->draftValues();
        $values['builder_payload']['last_mutation'] = $mutation;

        $persist = function (bool $created) use ($values, $version, $mutation) {
            $current = $this->adData->fresh();
            $currentVersion = app(AdBuilderPersistence::class)->version($current);
            if (data_get($current->builder_payload, 'last_mutation') === $mutation) {
                $this->adData = $current;
                $this->savedVersion = $currentVersion;
                $this->creative = $this->reelsCreative = null;
                $this->removeMain = $this->removeReels = false;
                $this->refreshAdMedia();
            } elseif ((! $created && ! hash_equals($currentVersion, $version)) || $current->status !== AdStatus::DRAFT || $current->draft_deleted_at
                || $current->creative_submitted_at) {
                throw ValidationException::withMessages(['save' => [! $created && ! hash_equals($currentVersion, $version)
                    ? __('business/ads.builder.conflict') : __('business/ads.builder.save_error')]]);
            } else {
                abort_unless($this->writeBuilder($values, draft: true), 500);
            }

            return [
                'version' => $this->savedVersion,
                'saved_at' => $this->adData->last_edited_at?->toISOString(),
                'edit_url' => route('business.ads.edit', $this->adData),
            ];
        };

        try {
            return $this->adData->exists ? $persist(false) : $this->persistNew($persist);
        } catch (ValidationException $error) {
            $this->setErrorBag($error->validator->errors());

            return [
                'conflict' => ($error->errors()['save'][0] ?? null) === __('business/ads.builder.conflict'),
                'errors' => $error->errors(),
            ];
        }
    }

    public function saveDraft(?int $step = null, ?int $completed = null, ?string $version = null)
    {
        $this->authorizeOwner();
        $this->resetValidation('save');

        if ($step !== null && $completed !== null && $version !== null) {
            abort_unless($step >= 1 && $step <= 6 && $completed >= 0 && $completed <= 5, 422);
            $current = $this->adData->fresh();
            if (! hash_equals(app(AdBuilderPersistence::class)->version($current), $version)) {
                throw ValidationException::withMessages(['save' => __('business/ads.builder.conflict')]);
            }
            $this->savedVersion = $version;
            $this->currentStep = min($step, $completed + 1);
            $this->completedStep = $completed;
        }

        $saved = $this->writeBuilder($this->draftValues(), draft: true);
        if (! $saved) return false;

        if ($this->currentStep === 6 && $this->reviewFingerprint !== '') $this->reviewFingerprint = $this->fingerprint();
        $this->savedMessage = __('business/ads.builder.draft_saved');
        $this->dispatch('ad-builder-saved');

        return true;
    }

    public function saveAsNewDraft(?int $step = null, ?int $completed = null)
    {
        $this->authorizeOwner();
        abort_unless(config('ads.campaign_draft_writes_enabled'), 503);
        abort_unless($this->upsertType === 'create', 409);
        $values = $this->draftValues();
        if ($step !== null && $completed !== null) {
            abort_unless($step >= 1 && $step <= 6 && $completed >= 0 && $completed <= 5, 422);
            $values['completed_step'] = $completed;
            $values['current_step'] = min($step, $completed + 1);
        }
        $assets = $this->creativeList === null
            ? $this->prepareDraftAssets($this->formData['source_type'] ?? 'creative', $this->formData['placement_flags'] ?? []) : [];
        try {
            $selected = $this->directCreative();
            $staged = $this->editorToken && $selected && ! data_get($selected->payload, 'ad_id') ? $selected->id : null;
            $new = app(\App\Services\Ad\CampaignDrafts::class)->duplicate(me()->id, $this->adData->id,
                (string) Str::uuid(), $values, $assets, $this->removeMain, $this->removeReels, $this->editorToken, $staged, $this->creativeList);
        } catch (Throwable $error) {
            foreach ($assets as $asset) app(AdCreativeUpload::class)->discard($asset);
            throw $error;
        }
        $this->dispatch('ad-builder-saved');

        return $step === null ? redirect()->route('business.ads.edit', $new) : route('business.ads.edit', $new);
    }

    private function draftValues(): array
    {
        $fields = array_merge(...array_values($this->stepFields()));
        $form = array_intersect_key($this->formData, array_flip($fields));
        $rules = $this->getRules(draft: true);
        $rules['formData.target_url'] = ['nullable', 'string', 'max:'.config('ads.ad.validation.target_url.max')];
        foreach (['start_at', 'end_at', 'total_budget', 'price_per_view', 'frequency_cap', 'daily_budget', 'duration_days', 'start_date', 'start_time'] as $field) {
            $rules['formData.'.$field] = ['nullable', 'max:2048', function ($key, $value, $fail) {
                if (! is_string($value) && ! is_numeric($value)) $fail(__('validation.string', ['attribute' => $key]));
            }];
        }
        $rules['formData.title'] = ['nullable', 'string', 'max:'.config('ads.ad.validation.title.max')];
        $rules['formData.content'] = ['nullable', 'string', 'max:'.config('ads.ad.validation.content.max')];
        $rules['formData.placement_flags'][] = 'max:'.count(\App\Services\Ad\AdDeliveryService::placements());
        $rules['targetTopicChips'][] = 'max:30';
        $rules['campaignName'] = ['string', 'max:120'];
        $this->validate($rules);
        return [
            'campaign_name' => trim($this->campaignName) ?: null,
            'builder_payload' => ['form' => $form, 'topics' => $this->normalizeTargetTopics()],
            'current_step' => $this->currentStep,
            'completed_step' => $this->completedStep,
            'last_edited_at' => now(),
        ];
    }

    public function cancelSubmission(): void
    {
        $this->authorizeOwner();
        $this->adData = \Illuminate\Support\Facades\DB::transaction(function () {
            $ad = Ad::where('user_id', me()->id)->where('status', AdStatus::DRAFT)
                ->lockForUpdate()->findOrFail($this->adData->id);
            if (! hash_equals($this->savedVersion, app(AdBuilderPersistence::class)->version($ad))) {
                throw ValidationException::withMessages(['save' => __('business/ads.builder.conflict')]);
            }
            $payload = $ad->builder_payload;
            if ($payload) unset($payload['submission_receipt']);
            $ad->update(['creative_submitted_at' => null, 'builder_payload' => $payload]);

            return $ad;
        });
        $this->savedVersion = app(AdBuilderPersistence::class)->version($this->adData);
        $this->confirming = false;
        $this->reviewFingerprint = '';
        $this->savedMessage = '';
        $this->dispatch('ad-submission-cancelled');
    }

    public function saveAndExit()
    {
        if ($this->saveDraft() === true) {
            return $this->revisionId
                ? redirect()->route('business.ads.show', $this->adData->campaignRevision->ad_id)
                : redirect()->route('business.ads.index', ['type' => 'draft']);
        }
    }

    private function scheduleDate(string $field): ?Carbon
    {
        $value = $this->formData[$field] ?? null;
        return filled($value)
            ? Carbon::createFromFormat('!Y-m-d\\TH:i', $value, config('app.timezone', 'UTC'))->setTimezone(date_default_timezone_get())
            : null;
    }

    private function isNewCampaign(): bool
    {
        return $this->upsertType === 'create' && ! $this->revisionId;
    }

    private function usesBangladeshBudget(): bool
    {
        return ! $this->usesFixedViewBudget() && ($this->adData->billing_policy_version === BangladeshAdBudget::VERSION
            || ($this->isNewCampaign() && config('ads.bangladesh.builder_enabled')));
    }

    private function usesFixedViewBudget(): bool
    {
        return \App\Services\Ad\FixedViewCampaignBudget::applies($this->adData)
            || ($this->isNewCampaign() && config('ads.campaign_fixed_view_builder'));
    }

    private function scheduleTimezone(): string
    {
        if ($this->usesFixedViewBudget() && $this->isNewCampaign()) return 'UTC';

        return $this->usesBangladeshBudget() ? BangladeshAdBudget::ZONE
            : \App\Services\Ad\CampaignDeliverySchedule::zone($this->adData);
    }

    private function fixedRateCents(): int
    {
        if ($this->usesFixedViewBudget()) {
            if (! $this->isNewCampaign()) {
                $original = $this->revisionId ? $this->adData->campaignRevision->ad : $this->adData;
                return FixedViewCampaignBudget::rateCents($original);
            }

            $rate = ($this->formData['billing_mode'] ?? 'view') === 'click'
                ? config('ads.price_per_click') : config('ads.price_per_view');
            return max(1, BangladeshAdBudget::cents($rate));
        }

        return $this->adData->billing_policy_version === BangladeshAdBudget::VERSION
            ? BangladeshAdBudget::cents($this->adData->price_per_view) : BangladeshAdBudget::rateCents();
    }

    private function dailyBudgetMinimum(): float
    {
        $minimum = $this->fixedRateCents() / 100;
        if ($this->isNewCampaign()) {
            $minimum = max($minimum, (float) config('ads.campaign_budget_defaults.minimum_daily', 4));
        }

        return $minimum;
    }

    private function plannedStart(): ?Carbon
    {
        if (($this->formData['schedule_mode'] ?? null) !== 'scheduled') return null;
        return Carbon::createFromFormat('!Y-m-d H:i', $this->formData['start_date'].' '.$this->formData['start_time'],
            BangladeshAdBudget::ZONE)->setTimezone(date_default_timezone_get());
    }

    private function billingFields(): array
    {
        if ($this->usesFixedViewBudget()) {
            if (! $this->isNewCampaign()) {
                $original = $this->revisionId ? $this->adData->campaignRevision->ad : $this->adData;
                return $original->only(['billing_policy_version', 'price_per_view', 'price_per_click', 'total_budget', 'daily_budget',
                    'start_at', 'end_at', 'renew_once']);
            }

            $billsClicks = ($this->formData['billing_mode'] ?? 'view') === 'click';

            return [
                'billing_policy_version' => $billsClicks ? FixedViewCampaignBudget::CLICK_VERSION : FixedViewCampaignBudget::VERSION,
                'price_per_view' => $billsClicks ? 0 : $this->fixedRateCents() / 100,
                'price_per_click' => $billsClicks ? $this->fixedRateCents() / 100 : null,
                'daily_budget' => BangladeshAdBudget::cents($this->formData['daily_budget']) / 100,
                'country_code' => null,
                'renew_once' => false,
            ];
        }
        if (! $this->usesBangladeshBudget()) return [];
        $original = $this->revisionId ? $this->adData->campaignRevision->ad : $this->adData;
        if (! $this->isNewCampaign()) {
            return $original->only(['start_at', 'end_at', 'price_per_view', 'country_code', 'billing_policy_version',
                'total_budget', 'daily_budget', 'duration_days', 'renew_once']);
        }

        $start = $this->plannedStart();
        $days = (int) $this->formData['duration_days'];
        $daily = BangladeshAdBudget::cents($this->formData['daily_budget']);
        return [
            'country_code' => 'BD', 'billing_policy_version' => BangladeshAdBudget::VERSION,
            'start_at' => $start, 'end_at' => $start ? app(BangladeshAdBudget::class)->endAt($start, $days)->setTimezone(date_default_timezone_get()) : null,
            'price_per_view' => $this->fixedRateCents() / 100, 'total_budget' => $daily * $days / 100,
            'daily_budget' => $daily / 100, 'duration_days' => $days,
            'renew_once' => config('ads.bangladesh.renewal_controls_enabled') && (bool) $this->formData['renew_once'],
        ];
    }

    private function persistForm()
    {
        $this->authorizeOwner();
        $this->validateBuilder();
        if (! $this->usesBangladeshBudget() && $this->upsertType === 'create' && $this->scheduleDate('end_at')?->isPast()) {
            $this->currentStep = 5;
            $this->dispatch('ad-validation-focus', field: 'formData.end_at');
            throw ValidationException::withMessages(['formData.end_at' => __('Choose an end date in the future.')]);
        }
        $this->validate(['campaignName' => ['string', 'max:120']]);
        $noButton = __('business/ads.form.cta_presets.no_button');
        $isNoButton = ($this->formData['cta_type'] ?? '') === 'NO_BUTTON'
            || ($this->formData['cta_text'] ?? '') === $noButton;
        $destinationType = $this->formData['destination_type'] ?? 'external_url';
        $hasAdvertiserPhone = filled($this->adData->user?->phone);
        $hasSourcePost = ($this->formData['source_type'] ?? 'creative') === 'post'
            && filled($this->formData['source_post_id'] ?? null);
        $derivedDestination = in_array($destinationType, ['profile', 'zulors_message'], true)
            || ($destinationType === 'internal_post' && $hasSourcePost)
            || in_array($destinationType, ['phone', 'whatsapp'], true) && $hasAdvertiserPhone;

        $sourceType = $this->formData['source_type'] ?? 'creative';
        $sourcePost = $sourceType === 'post' ? $this->selectedSourcePost() : null;
        $product = $this->selectedProduct();
        $productMedia = $this->productMedia($product);

        $updateData = [
            'campaign_name' => trim($this->campaignName) ?: ($this->upsertType === 'create'
                ? $this->adData->generatedCampaignName($this->formData['objective'])
                : $this->adData->campaign_name),
            'last_edited_at' => now(),
            'media_presentation' => $this->deliveryPresentation(),
            'source_type' => $sourceType,
            'source_post_id' => $sourcePost?->id,
            'promoted_product_id' => $product?->id,
            'promoted_media_id' => $productMedia?->id,
            'objective' => $this->formData['objective'],
            'placement_flags' => array_values(array_unique($this->formData['placement_flags'] ?? [])),
            'cta_type' => $product ? 'VISIT_WEBSITE' : ((($this->formData['cta_type'] ?? '') === 'NO_BUTTON' || ($this->formData['cta_text'] ?? '') === $noButton)
                ? 'NO_BUTTON'
                : $this->formData['cta_type']),
            'destination_type' => $product ? 'product' : $this->formData['destination_type'],
            'start_at' => $this->usesBangladeshBudget() ? null : $this->scheduleDate('start_at'),
            'end_at' => $this->usesBangladeshBudget() ? null : $this->scheduleDate('end_at'),
            'frequency_cap' => $this->formData['frequency_cap'] ?: null,
            'delivery_schedule' => $this->normalizedDeliverySchedule(),
            'utm_parameters' => $isNoButton ? null : (array_filter($this->formData['utm_parameters'] ?? [], 'filled') ?: null),
            'target_category' => filled($this->formData['target_category'] ?? null) ? trim($this->formData['target_category']) : null,
            'title' => e($product ? str($product->title)->limit(config('ads.ad.validation.title.max'), '')->toString()
                : ($sourceType === 'post' ? $this->postPreviewTitle($sourcePost) : $this->formData['title'])),
            'headline' => null,
            'primary_text' => null,
            'content' => e($sourceType === 'post' ? $sourcePost?->content : $this->formData['content']),
            'cta_text' => e($product ? __('View product') : ($isNoButton ? $noButton : $this->formData['cta_text'])),
            'message_greeting' => ! $isNoButton && $destinationType === 'zulors_message'
                ? (blank($greeting = trim((string) ($this->formData['message_greeting'] ?? ''))) ? null : $greeting)
                : null,
            'cta_message' => $isNoButton ? null : (trim((string) ($this->formData['cta_message'] ?? '')) ?: null),
            'price_per_view' => $this->formData['price_per_view'] ?: config('ads.price_per_view'),
            'target_topics' => $this->normalizeTargetTopics(),
            'campaign_audience' => array_filter($this->formData['campaign_audience'] ?? [], 'filled') ?: null,
            'target_url' => $product || $isNoButton || $derivedDestination || blank($this->formData['target_url'] ?? null) ? null : app(AdUrlNormalizer::class)->normalize($this->formData['target_url']),
            'type' => $product ? 'image' : ($sourceType === 'post' ? $this->postAdType($sourcePost) : $this->formData['media_type']),
        ];

        if($this->upsertType == 'create') {
            $updateData['approval'] = AdApproval::PENDING;
            $updateData['status'] = $this->revisionId ? AdStatus::DRAFT : AdStatus::PUBLISHED;
            $updateData['total_budget'] = $this->formData['total_budget'] ?: 0;
            $updateData['funding_metadata'] = null;
            $updateData['pause_reason'] = null;
            if ($this->submissionToken) {
                $updateData['builder_payload'] = array_replace($this->adData->builder_payload ?? [], [
                    'submission_receipt' => $this->submissionToken,
                ]);
            }
        }
        else if($this->upsertType == 'edit') {
            // If the ad is rejected, set it to pending.
            // This is to allow the user to update the ad and resubmit it for approval.
            if($this->adData->approval->isRejected()) {
                $updateData['approval'] = AdApproval::PENDING;
                $updateData['status'] = AdStatus::PUBLISHED;
                $updateData['pause_reason'] = null;
                $updateData['rejection_reason'] = null;
            }

        }

        $updateData = array_replace($updateData, $this->billingFields());
        if ($this->revisionId) {
            $revision = $this->adData->campaignRevision()->firstOrFail();
            $submitted = app(CampaignRevisions::class)->submit($revision, me()->id,
                fn () => $this->writeBuilder($updateData, revisionSubmit: true));
            if ($submitted) $this->dispatch('ad-publication-saved');

            return $submitted ? redirect()->route('business.ads.show', $revision->ad_id) : false;
        }

        if ($sourcePost) {
            $saved = app(CampaignRevisions::class)->saveBoost(me()->id,
                fn () => $this->writeBuilder($updateData) ? $this->adData : false);
        } else {
            $updateData['reviewed_post_snapshot'] = false;
            $saved = $this->writeBuilder($updateData);
        }
        if (! $saved) return false;
        $this->dispatch('ad-publication-saved');
        if ($this->adData->creative_submitted_at) {
            $this->savedMessage = __('business/ads.builder.preparing_video');
            $this->confirming = false;
            $this->dispatch('ad-builder-saved');

            return;
        }
        $this->savedMessage = __('business/ads.builder.' . ($this->upsertType === 'create' ? 'submitted' : 'changes_saved'));
        $this->dispatch('ad-builder-saved');
        session()->flash('flashMessage', ['type' => 'success', 'content' => $this->savedMessage]);
        return redirect()->route('business.ads.index');
    }

    private function writeBuilder(array $updateData, bool $draft = false, bool $revisionSubmit = false): bool
    {
        $sourceType = $this->formData['source_type'] ?? 'creative';
        $placements = $this->formData['placement_flags'] ?? [];
        $assets = [];
        $uploads = app(AdCreativeUpload::class);
        try {
            $manifest = $draft ? $this->creativeList : $this->submissionCreatives();
            if ($manifest === null) $assets = $this->prepareDraftAssets($sourceType, $placements);
            if ($manifest !== null && ! $draft && $sourceType === 'creative' && empty($updateData['promoted_product_id'])) {
                $primary = app(CampaignCreativeList::class)->read($this->adData, $this->editorToken, $manifest)
                    ->first(fn ($row) => ! $row['entry']['reels_only']);
                $updateData['type'] = $primary['replacement']?->items->first()?->type
                    ?? $primary['upload']?->items->first()?->type ?? ($primary['media'] ?? $primary['library'])->type->value;
            }
            $this->adData = app(AdBuilderPersistence::class)->save($this->adData, $updateData, $this->savedVersion, $assets,
                $this->removeMain || $sourceType === 'post' || (bool) ($updateData['promoted_product_id'] ?? null),
                $this->removeReels || $sourceType === 'post'
                    || ($sourceType === 'creative' && ! ($this->formData['product_mode'] ?? false))
                    || ! in_array('reels', $placements, true),
                ($this->formData['product_mode'] ?? false) ? null : $this->directCreative()?->id,
                $this->directCreativeId, $draft, $revisionSubmit, $this->editorToken, $manifest);
        } catch (Throwable $e) {
            foreach ($assets as $asset) $uploads->discard($asset);
            if ($e instanceof ValidationException) throw $e;
            report($e);
            $this->addError('save', __('business/ads.builder.save_error'));
            return false;
        }
        $this->savedVersion = app(AdBuilderPersistence::class)->version($this->adData);
        $this->creative = $this->reelsCreative = null;
        $this->removeMain = $this->removeReels = false;
        $this->refreshAdMedia();
        return true;
    }

    private function normalizedDeliverySchedule(): ?array
    {
        $schedule = array_filter(\Illuminate\Support\Arr::only($this->formData['delivery_schedule'] ?? [], ['days', 'from', 'until']));

        return $schedule === [] && ! $this->usesFixedViewBudget() ? null : $schedule + ['zone' => $this->scheduleTimezone()];
    }

    private function deliveryPresentation(): ?array
    {
        if (! in_array('reels', $this->formData['placement_flags'] ?? [], true)) return null;
        $crop = data_get($this->formData, 'media_presentation.reels', []);
        if (! ($crop['approved'] ?? false)) return null;
        $media = $this->reelsMediaForReview($this->submissionCreatives());
        if (isset($crop['asset']) && (! $media || ! hash_equals(CampaignCreativeList::framingKey($media), $crop['asset']))) return null;

        return ['reels' => \Illuminate\Support\Arr::only($crop, ['x', 'y', 'approved'])];
    }

    private function prepareDraftAssets(string $sourceType, array $placements): array
    {
        $uploads = app(AdCreativeUpload::class);
        $assets = [];
        try {
            if ($sourceType === 'creative' && ! ($this->formData['product_mode'] ?? false) && $this->creative) {
                $assets['main'] = $uploads->prepare($this->creative, $this->formData['media_type']);
            }
        } catch (Throwable $error) {
            foreach ($assets as $asset) $uploads->discard($asset);
            throw $error;
        }

        return $assets;
    }

    public function updatedFormDataSourceType($value): void
    {
        $this->creative = null;
        $this->reelsCreative = null;

        if ($value === 'post') {
            $this->formData['source_post_id'] ??= null;
            $this->resetBoostPostCtaState();
        } elseif ($value === 'creative') {
            $this->formData['cta_type'] = 'SEND_MESSAGE';
            $this->formData['cta_text'] = __('business/ads.form.cta_presets.send_message');
            $this->formData['target_url'] = null;
            $this->formData['cta_message'] = null;
            $this->formData['destination_type'] = 'external_url';
        }
    }

    public function setSourceType(string $value): void
    {
        if (! in_array($value, ['creative', 'post'], true) || $value === ($this->formData['source_type'] ?? null)) {
            return;
        }

        $this->formData['source_type'] = $value;
        $this->invalidateReview(1);
        $this->updatedFormDataSourceType($value);
    }

    private function resetBoostPostCtaState(): void
    {
        $this->formData['cta_type'] = 'NO_BUTTON';
        $this->formData['cta_text'] = __('business/ads.form.cta_presets.no_button');
        $this->formData['target_url'] = null;
        $this->formData['cta_message'] = null;
        $this->formData['destination_type'] = 'external_url';
    }

    public function chooseBoostPost(int $postId): bool
    {
        if (($this->formData['source_type'] ?? '') !== 'post' || ! $this->validBoostPost($postId)) {
            $this->skipRender();
            return false;
        }

        if ((int) ($this->formData['source_post_id'] ?? 0) !== $postId) {
            $this->invalidateReview(2);
            $this->formData['media_presentation'] = null;
            $this->formData['source_post_id'] = $postId;
            $this->resetBoostPostCtaState();
        }
        $this->resetValidation('formData.source_post_id');
        return true;
    }

    public function clearBoostPostSelection(): void
    {
        $this->invalidateReview(2);
        $this->formData['media_presentation'] = null;
        $this->formData['source_post_id'] = null;
        $this->resetBoostPostCtaState();
        $this->resetValidation('formData.source_post_id');
    }

    public function setMediaType(string $value): void
    {
        if(! in_array($value, [MediaType::IMAGE->value, MediaType::VIDEO->value], true)) {
            return;
        }

        if ($value === ($this->formData['media_type'] ?? null)) return;
        $this->formData['media_type'] = $value;
        $this->updatedFormDataMediaType($value);
    }

    public function updatedFormDataSourcePostId($value)
    {
        $post = $this->selectedSourcePost();

        if($post) {
            $this->formData['cta_type'] = 'NO_BUTTON';
            $this->formData['cta_text'] = __('business/ads.form.cta_presets.no_button');
            $this->formData['target_url'] = null;
            $this->formData['cta_message'] = null;
            $this->formData['destination_type'] = 'external_url';
        }
    }

    public function updatedFormDataMediaType($value)
    {
        $this->invalidateReview(2);
        $this->creative = null;
        $this->resetValidation('creative');
        $current = $this->adMedia->first();
        $this->removeMain = $current && $current->type->value !== $value;
    }

    public function addTargetTopic(string $value): void
    {
        $this->invalidateReview(4);
        $values = preg_split('/[,\r\n]+/u', $value, -1, PREG_SPLIT_NO_EMPTY);

        foreach($values as $topic) {
            $normalizedTopic = app(TopicExtractionService::class)->normalizeTopic($topic);

            if($normalizedTopic && ! in_array($normalizedTopic, $this->targetTopicChips, true)) {
                $this->targetTopicChips[] = $normalizedTopic;
            }
        }

        $this->syncTargetTopicsField();
    }

    public function removeTargetTopic(string $topic): void
    {
        $this->invalidateReview(4);
        $normalizedTopic = app(TopicExtractionService::class)->normalizeTopic($topic);

        $this->targetTopicChips = array_values(array_filter(
            $this->targetTopicChips,
            fn(string $item) => $item !== $normalizedTopic
        ));
        $this->syncTargetTopicsField();
    }

    public function updatedFormDataTargetTopics($value): void
    {
        $this->targetTopicChips = $this->normalizeTopicList($value);
    }

    private function syncTargetTopicsField(): void
    {
        $this->formData['target_topics'] = implode(', ', $this->targetTopicChips);
    }

    private function normalizeTargetTopics(): array
    {
        $topics = $this->targetTopicChips;

        if(empty($topics) && filled($this->formData['target_topics'] ?? null)) {
            $topics = preg_split('/[\s,]+/u', (string) $this->formData['target_topics']);
        }

        return $this->normalizeTopicList($topics);
    }

    private function normalizeTopicList(array|string|null $topics): array
    {
        $topicExtractionService = app(TopicExtractionService::class);
        $topics = is_array($topics)
            ? $topics
            : preg_split('/[\s,]+/u', (string) $topics, -1, PREG_SPLIT_NO_EMPTY);

        return collect($topics)
            ->map(fn($topic) => $topicExtractionService->normalizeTopic($topic))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    public function deleteAdCreative(int $mediaId = 0): void
    {
        $this->formData['media_presentation'] = null;
        $this->invalidateReview(2);
        $this->creative = null;
        $this->removeMain = true;
        $this->resetValidation('creative');
    }

    public function deleteReelsCreative(int $mediaId = 0): void
    {
        $this->formData['media_presentation'] = null;
        $this->invalidateReview(2);
        $this->reelsCreative = null;
        $this->removeReels = true;
        $this->resetValidation('reelsCreative');
    }

    #[Renderless]
    public function browseBoostPosts(string $search = '', string $sort = 'recent', int $page = 1, string $type = ''): array
    {
        if (($this->formData['source_type'] ?? '') !== 'post') {
            return ['posts' => [], 'hasMore' => false];
        }

        $perPage = 12;
        $page = max(1, min($page, intdiv(PHP_INT_MAX, $perPage)));
        $search = mb_substr(trim($search), 0, 160);
        $normalizedSearch = app(TopicExtractionService::class)->normalizeTopic($search) ?? $search;

        $query = Post::query()
            ->where('user_id', me()->id)
            ->where('status', PostStatus::ACTIVE)
            ->whereIn('type', $this->supportedBoostPostTypes())
            ->when(in_array($type, ['image', 'video'], true), fn ($query) => $query->whereHas('media',
                fn ($media) => $media->where('type', $type)->where('status', 'processed')))
            ->when(in_array($type, ['text', 'gif'], true), fn ($query) => $query->where('type', $type))
            ->with(['media' => fn($mediaQuery) => $mediaQuery->orderBy('order')->orderBy('id')]);

        if ($search !== '') {
            $searchTerm = str_replace(['%', '_'], ['\\%', '\\_'], $search);
            $normalizedTerm = str_replace(['%', '_'], ['\\%', '\\_'], $normalizedSearch);

            $query->where(function($query) use ($searchTerm, $normalizedTerm) {
                $query->where('title', 'like', "%{$searchTerm}%")
                    ->orWhere('content', 'like', "%{$searchTerm}%")
                    ->orWhere('title', 'like', "%{$normalizedTerm}%")
                    ->orWhere('content', 'like', "%{$normalizedTerm}%")
                    ->orWhereHas('topics', function($topicQuery) use ($normalizedTerm) {
                        $topicQuery->where('topic', 'like', "%{$normalizedTerm}%");
                    });
            });
        }

        if ($sort === 'views') {
            $query
                ->orderByDesc('views_count')
                ->orderByDesc('comments_count')
                ->orderByDesc('shares_count')
                ->latest('id');
        }
        else {
            $query
                ->orderByDesc('created_at')
                ->orderByDesc('id');
        }

        // Browsing creatives in the builder should not register post views.
        $posts = Post::withoutEvents(fn () => $query->skip(($page - 1) * $perPage)->take($perPage + 1)->get());

        return [
            'hasMore' => $posts->count() > $perPage,
            'posts' => $posts->take($perPage)->map(fn (Post $post) => $this->boostPostSummary($post))->all(),
        ];
    }

    private function boostPostSummary(Post $post): array
    {
        $media = CampaignCreativeList::postMedia($post)->first();
        $label = $post->type->label();
        $title = trim($post->title ?: strip_tags($post->content));

        return [
            'id' => $post->id,
            'type' => $post->type->value,
            'title' => $title === '' ? $label : (string) str($title)->squish()->limit(96),
            'date' => $post->created_at?->getDate(),
            'label' => $label,
            'views' => trans_choice('business/ads.form.post_views', $post->views_count, ['count' => number_format($post->views_count)]),
            'thumbnail' => $media?->type->isVideo()
                ? $media->thumbnail_url
                : ($media?->thumbnail_url ?: $media?->source_url),
        ];
    }

    private function validBoostPost(?int $postId): ?Post
    {
        $postId = (int) ($postId ?? 0);

        if($postId < 1) {
            return null;
        }

        return Post::withoutEvents(fn () => Post::query()
            ->where('id', $postId)
            ->where('user_id', me()->id)
            ->where('status', PostStatus::ACTIVE)
            ->whereIn('type', $this->supportedBoostPostTypes())
            ->with(['user', 'media' => fn ($media) => $media->orderBy('order')->orderBy('id'), 'topics'])
            ->first());
    }

    private function selectedSourcePost(): ?Post
    {
        return $this->validBoostPost((int) ($this->formData['source_post_id'] ?? 0));
    }

    private function supportedBoostPostTypes(): array
    {
        return [
            PostType::TEXT->value,
            PostType::IMAGE->value,
            PostType::VIDEO->value,
            PostType::GIF->value,
        ];
    }

    private function postPreviewTitle(?Post $post): string
    {
        if(empty($post)) {
            return '';
        }

        return filled($post->title) ? $post->title : (string) str($post->content)->limit(80);
    }

    private function postAdType(?Post $post): string
    {
        $media = CampaignCreativeList::postMedia($post)->first();

        return $media?->type->value ?: ($post?->type->value ?: MediaType::IMAGE->value);
    }

    private function campaignProducts()
    {
        return \App\Models\Product::query()->listable()->where('user_id', me()->id)
            ->whereHas('media', fn ($query) => $query->where('type', 'image')->where('status', 'processed'))
            ->with('media');
    }

    public function browseProducts(string $search = '', int $category = 0, int $page = 1): array
    {
        $this->authorizeOwner();
        abort_unless(config('ads.campaign_product_ads'), 404);
        $products = $this->campaignProducts()->filter([
            'query' => Str::limit(trim($search), 120, ''), 'category_id' => $category,
        ])->latest('id')->simplePaginate(12, page: max(1, $page));

        return ['items' => $products->map(fn ($product) => [
            'id' => $product->id, 'title' => $product->title,
            'image' => $this->productMedia($product)?->source_url, 'price' => $product->formatted_price,
        ])->all(), 'more' => $products->hasMorePages()];
    }

    public function chooseProduct(int $productId): bool
    {
        $this->authorizeOwner();
        abort_unless(config('ads.campaign_product_ads'), 404);
        $product = $this->campaignProducts()->find($productId);
        if (! $product) return false;

        $this->formData = array_replace($this->formData, [
            'source_type' => 'creative', 'product_mode' => true, 'product_id' => $product->id,
            'source_post_id' => null, 'media_type' => 'image', 'placement_flags' => ['feed'], 'media_presentation' => null,
            'title' => Str::limit($product->title, config('ads.ad.validation.title.max'), ''),
            'content' => Str::limit(strip_tags($product->description ?: $product->title), config('ads.ad.validation.content.max'), ''),
            'cta_type' => 'VISIT_WEBSITE', 'cta_text' => __('View product'), 'destination_type' => 'product', 'target_url' => null,
        ]);
        $this->creative = $this->reelsCreative = null;
        $this->directCreativeId = null;

        return true;
    }

    private function selectedProduct(): ?\App\Models\Product
    {
        $id = $this->formData['product_id'] ?? null;
        if (! $id || ! ($this->formData['product_mode'] ?? false) || ! config('ads.campaign_product_ads')) return null;

        return $this->campaignProducts()->find($id);
    }

    private function productMedia(?\App\Models\Product $product): ?\App\Models\Media
    {
        return $product?->media->first(fn ($media) => $media->type->isImage() && $media->status->isProcessed());
    }

    private function previewData(?Post $post, ?\App\Models\Product $product): array
    {
        $postItems = CampaignCreativeList::postMedia($post);
        $media = $post ? $postItems->first() : ($this->removeMain ? null : $this->adMedia->first());
        $upload = $this->directCreative();
        if ($upload?->status === 'ready') $media = new \App\Models\Media($upload->items->first()->output);
        if ($product) $media = $this->productMedia($product);
        $temporary = ! $post && $this->creative && ! $this->getErrorBag()->has('creative') ? $this->creative : null;
        $title = $post ? $this->postPreviewTitle($post) : ($this->formData['title'] ?? '');
        $content = $post ? $post->content : ($this->formData['content'] ?? '');
        $postReels = $postItems->first();
        $temporaryReels = $post ? null : $this->temporaryReelsMedia();
        $reels = $post ? $postReels : ($temporaryReels ?: $media);
        $reelsPreviewMedia = $reels;
        $reelsPreviewUrl = $post ? $postReels?->source_url
            : ($temporaryReels && $temporary ? $temporary->temporaryUrl() : $reels?->source_url);
        $reelsPreviewType = $reels?->type->value ?: ($temporaryReels ? 'video' : $media?->type->value);
        $previewAd = clone $this->adData;
        $previewAd->fill(collect($this->formData)->only(['cta_type', 'destination_type', 'target_url', 'cta_message', 'message_greeting'])->all());
        $previewAd->setRelation('sourcePost', $post);
        $destination = $product?->url ?? app(AdDestinationResolver::class)->resolve($previewAd);
        $nativeMessage = config('ads.messenger_enabled') && $previewAd->destination_type === 'zulors_message'
            && $previewAd->cta_type !== 'NO_BUTTON';
        $gallery = AdImageGallery::presentation($postItems);
        $metadataKeys = ['dimensions', 'display_dimensions', 'aspect_ratio'];
        $mediaType = $temporary ? $this->formData['media_type'] : ($media?->type->value ?: 'text');
        $reelsType = $reelsPreviewType ?: $mediaType;
        $defaultPoster = asset(config('ads.ad.default_preview'));
        return [
            'media_presentation' => $this->formData['media_presentation'] ?? null,
            'upload_id' => $upload?->status === 'ready' ? $upload->id : null,
            'media_metadata' => \Illuminate\Support\Arr::only($media?->metadata ?? [], $metadataKeys),
            'reels_metadata' => \Illuminate\Support\Arr::only($reelsPreviewMedia?->metadata ?? [], $metadataKeys),
            'reels_framing_key' => $reelsPreviewMedia?->type->isVideo() ? CampaignCreativeList::framingKey($reelsPreviewMedia) : null,
            'title' => $title,
            'source_post_id' => $post?->id,
            'product_id' => $product?->id,
            'source_content' => html_entity_decode((string) $content, ENT_QUOTES, 'UTF-8'),
            'destination_type' => $previewAd->destination_type,
            'headline' => $title,
            'primary_text' => html_entity_decode((string) $content, ENT_QUOTES, 'UTF-8'),
            'cta_type' => $this->formData['cta_type'],
            'cta_text' => $this->formData['cta_text'],
            'cta_icon' => AdDestinationResolver::icon($previewAd->destination_type),
            'target_url' => $destination,
            'cta_enabled' => $nativeMessage || ($this->formData['cta_type'] !== 'NO_BUTTON' && filled($destination)),
            'native_message' => $nativeMessage,
            'media_items' => $gallery,
            'creative_items' => $postItems->map(CampaignCreativeList::presentation(...))->all(),
            'compact_media_url' => $postItems->first(fn ($item) => $item->type->isImage())?->source_url,
            'message_greeting' => $nativeMessage ? trim((string) ($this->formData['message_greeting'] ?? '')) : '',
            'message_card_source' => $post ? 'post' : 'ad',
            'source_type' => $post ? 'post' : 'creative',
            'post_author' => $post ? [
                'name' => $post->user?->name,
                'avatar_url' => $post->user?->avatar_url,
                'verified' => $post->user?->isVerified() ?? false,
            ] : null,
            'media_type' => $mediaType,
            'media_url' => $temporary ? $temporary->temporaryUrl() : $media?->source_url,
            'thumbnail_url' => ($temporary ? null : $media?->thumbnail_url) ?: ($mediaType === 'video' ? $defaultPoster : null),
            'reels_media_type' => $reelsPreviewType ?: $reelsType,
            'reels_media_url' => $reelsPreviewUrl,
            'reels_thumbnail_url' => ($reels ? $reels->thumbnail_url : null)
                ?: (($reelsPreviewType ?: $reelsType) === 'video' ? $defaultPoster : null),
        ];
    }

    private function freshAdMedia()
    {
        $this->adData->unsetRelation('media');

        if (! $this->adData->exists) return new \Illuminate\Database\Eloquent\Collection();

        return $this->mainMedia($this->adData->media()->get());
    }

    private function mainMedia(\Illuminate\Database\Eloquent\Collection $media): \Illuminate\Database\Eloquent\Collection
    {
        if ($this->adData->creative_manifest !== null) {
            return $this->adData->setRelation('media', $media)->campaignMedia();
        }
        return $media
            ->reject(fn($mediaItem) => (int) $mediaItem->id === (int) $this->adData->reels_media_id)
            ->values();
    }

    private function refreshAdMedia(): void
    {
        $this->adMedia = $this->freshAdMedia();
    }
}
