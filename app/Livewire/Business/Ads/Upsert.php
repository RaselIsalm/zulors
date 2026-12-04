<?php

namespace App\Livewire\Business\Ads;

use Throwable;
use App\Models\Ad;
use App\Models\Post;
use App\Rules\X\XRule;
use Livewire\Component;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use App\Services\Ad\AdInterestCatalog;
use App\Services\Ad\AdRewardService;
use App\Services\Ad\BangladeshAdBudget;
use App\Services\Ad\AdCreativeUpload;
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
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use App\Services\Timeline\TopicExtractionService;
use App\Services\Ad\AdUrlNormalizer;

class Upsert extends Component
{
    use WithFileUploads;

    #[Locked]
    public Ad $adData;
    #[Locked]
    public string $upsertType;
    public $formData = [];
    public $creative = null;
    #[Locked] public array $validatedUploadKeys = [];
    public ?string $directCreativeId = null;
    #[Locked]
    public $adMedia = null;
    public array $targetTopicChips = [];

    #[Locked] public int $currentStep = 1;
    #[Locked] public int $completedStep = 0;
    #[Locked] public string $scheduleClock = '';
    #[Locked] public ?array $budgetBalance = null;
    #[Locked] public string $reviewFingerprint = '';
    #[Locked] public string $savedVersion = '';
    #[Locked] public array $removedImages = [];
    #[Locked] public bool $removeMain = false;
    #[Locked] public bool $removeReels = false;
    #[Locked] public bool $confirming = false;
    public string $savedMessage = '';

    public function hydrate(): void
    {
        $this->authorizeOwner();
    }

    public function dehydrate(): void
    {
        unset($this->formData['cta_name_action']);
    }

    private function authorizeOwner(): void
    {
        abort_unless(auth()->check() && (int) $this->adData->user_id === (int) me()->id, 403);
    }

    public function mount()
    {
        $this->authorizeOwner();
        $this->adData = $this->adData->fresh();
        $this->directCreativeId = $this->adData->creative_upload_id;
        $this->savedVersion = app(AdBuilderPersistence::class)->version($this->adData);
        $this->refreshAdMedia();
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
            'objective' => $this->adData->objective ?: 'traffic',
            'placement_flags' => $this->adData->placement_flags ?? ['feed'],
            'cta_type' => $ctaType,
            'destination_type' => $this->adData->destination_type ?: ($ctaType === 'SEND_MESSAGE'
                && config('ads.messenger_enabled') && blank($this->adData->target_url) ? 'zulors_message' : 'external_url'),
            'start_at' => $this->adData->start_at?->setTimezone($this->scheduleTimezone())->format('Y-m-d\\TH:i'),
            'schedule_mode' => $savedStart ? 'scheduled' : 'automatic',
            'start_date' => $savedStart?->format('Y-m-d'),
            'start_time' => $savedStart?->format('H:i'),
            'end_at' => $this->adData->end_at?->setTimezone($this->scheduleTimezone())->format('Y-m-d\\TH:i'),
            'frequency_cap' => $this->adData->frequency_cap,
            'target_category' => $this->adData->target_category,
            'media_type' => $this->adData->type ?: MediaType::IMAGE->value,
            'title' => $this->adData->title,
            'content' => $this->adData->content,
            'cta_text' => $ctaType === 'NO_BUTTON'
                ? $noButton
                : ($this->adData->cta_text ?: __('business/ads.form.cta_presets.send_message')),
            'cta_message' => $this->adData->cta_message,
            'message_greeting' => $this->adData->message_greeting,
            'daily_budget' => $this->adData->daily_budget,
            'renew_once' => (bool) $this->adData->renew_once,
            'duration_days' => $this->adData->duration_days ?? 7,
            'total_budget' => $this->adData->total_budget,
            'price_per_view' => $this->adData->price_per_view ?: config('ads.price_per_view'),
            'target_topics' => $this->adData->target_topics_text,
            'target_url' => $ctaType === 'NO_BUTTON' ? null : $this->adData->target_url,
        ];

        foreach (['title', 'content', 'cta_text'] as $field) {
            $this->formData[$field] = html_entity_decode((string) $this->formData[$field], ENT_QUOTES, 'UTF-8');
        }
        if ($this->adData->status === AdStatus::DRAFT && ! $this->adData->total_budget) $this->formData['total_budget'] = null;
        $this->targetTopicChips = $this->normalizeTopicList($this->adData->target_topics ?: []);
        if ($this->usesBangladeshBudget() && $this->adData->billing_policy_version !== BangladeshAdBudget::VERSION) {
            $this->targetTopicChips = array_slice(array_values(array_unique(array_intersect(
                array_map(AdInterestCatalog::canonical(...), $this->targetTopicChips),
                array_keys(AdInterestCatalog::TOPICS),
            ))), 0, AdInterestCatalog::MAX_SELECTED);
            if (!in_array($this->formData['target_category'], AdInterestCatalog::CATEGORY_KEYS, true)) {
                $this->formData['target_category'] = null;
            }
        }
        if ($this->adData->creative_submitted_at) {
            $this->currentStep = 2;
            $this->completedStep = 1;
        }
    }

    private function directCreative()
    {
        if ($this->creative || $this->upsertType !== 'create' || ($this->formData['source_type'] ?? '') !== 'creative'
            || ! $this->directCreativeId) {
            return null;
        }
        $upload = app(AdCreativeTransfer::class)->current($this->adData->fresh());

        return $upload?->id === $this->directCreativeId && $upload->items->first()?->type === ($this->formData['media_type'] ?? null)
            && ! in_array($upload->status, ['cancelled', 'published'], true) ? $upload : null;
    }

    public function updatedDirectCreativeId(): void
    {
        $this->formData['media_presentation'] = null;
        $this->invalidateReview(2);
        $this->resetValidation('creative');
    }

    public function updatedCreative(): void
    {
        $this->formData['media_presentation'] = null;
        $this->invalidateReview(2);
        $previousKeys = $this->validatedUploadKeys;
        try {
            $this->validateUpload('creative');
            $this->validatedUploadKeys = array_map(fn ($file) => $this->uploadImageKey($file), $this->creativeFiles());
        } catch (ValidationException $error) {
            if (($this->formData['media_type'] ?? null) === 'image') {
                $files = is_array($this->creative) ? $this->creative : array_filter([$this->creative]);
                $restored = array_values(array_filter($files, fn ($file) =>
                    in_array($this->uploadImageKey($file), $previousKeys, true) || isset($this->removedImages[$this->uploadImageKey($file)])
                ));
                $this->creative = $restored ?: null;
            }
            throw $error;
        }
    }

    private function validateUpload(string $property): void
    {
        if (!$this->creative) return;

        $video = ($this->formData['media_type'] ?? '') === 'video';
        $config = config('ads.ad.validation.' . ($video ? 'video' : 'creative'));
        $fileRules = [$video ? 'file' : 'image', 'mimes:' . $config['mimes'],
            'mimetypes:' . $config['mimetypes'], 'max:' . $config['max']];

        try {
            if (($this->formData['source_type'] ?? '') === 'post' || ($video && is_array($this->creative))) {
                throw ValidationException::withMessages([$property => __('business/ads.builder.creative_file_type')]);
            }
            $rules = is_array($this->creative)
                ? [$property => ['required', 'array'], $property.'.*' => $fileRules]
                : [$property => $fileRules];
            $this->validate($rules);
            if ($video) {
                app(AdCreativeUpload::class)->inspectVideo($this->creative);
            } else {
                $savedCount = $this->keptAdMedia($this->adMedia)->where('type', MediaType::IMAGE)->count();
                if ($savedCount + count($this->creativeFiles()) > config('post.max_images_count', 10)) {
                    throw ValidationException::withMessages([$property => __('business/ads.builder.gallery_limit', ['count' => config('post.max_images_count', 10)])]);
                }
            }
            $this->resetValidation($property);
        } catch (ValidationException $error) {
            if ($video) $this->creative = null;
            throw ValidationException::withMessages([$property => $error->validator->errors()->first() ?: $error->getMessage()]);
        } catch (Throwable $error) {
            report($error);
            if ($video) $this->creative = null;
            throw ValidationException::withMessages([$property => __('business/ads.builder.invalid_media')]);
        }
    }

    private function creativeFiles(): array
    {
        $files = is_array($this->creative) ? $this->creative : array_filter([$this->creative]);

        return array_values(array_filter($files, fn ($file) => !isset($this->removedImages[$this->uploadImageKey($file)])));
    }

    private function uploadImageKey($file): string
    {
        return 'upload-' . hash('sha256', $file->getFilename());
    }

    private function keptAdMedia($media)
    {
        return $this->removeMain ? collect() : $media
            ->reject(fn ($item) => isset($this->removedImages['saved-' . $item->id]));
    }

    public function setCreativeImageRemoved(string $key, bool $remove = true): bool
    {
        $this->authorizeOwner();
        if (($this->formData['source_type'] ?? null) !== 'creative' || $this->formData['media_type'] !== 'image') {
            return false;
        }

        if (!$remove) {
            if (($this->removedImages[$key] ?? 0) <= now()->getTimestampMs()
                || count($this->creativeImageItems()) >= config('post.max_images_count', 10)) return false;
            unset($this->removedImages[$key]);
        } else {
            if (!in_array($key, array_column($this->creativeImageItems(), 'key'), true)) return false;
            $this->removedImages[$key] = now()->getTimestampMs() + 5000;
        }

        $this->invalidateReview(2);
        $this->resetValidation('creative');
        return true;
    }

    private function invalidateReview(int $step = 1): void
    {
        $this->reviewFingerprint = '';
        $this->confirming = false;
        $this->savedMessage = '';
        $this->completedStep = min($this->completedStep, $step - 1);
        if ($this->currentStep === 6) $this->currentStep = $step;
    }

    private function stepFields(): array
    {
        return [
            1 => ['source_type', 'objective', 'placement_flags', 'title'],
            2 => ['source_post_id', 'media_type', 'media_presentation'],
            3 => ['content', 'cta_type', 'cta_text', 'destination_type', 'target_url', 'cta_message', 'message_greeting'],
            4 => ['total_budget', 'price_per_view', 'daily_budget', 'duration_days', 'target_category', 'target_topics'],
            5 => ['start_at', 'end_at', 'schedule_mode', 'start_date', 'start_time', 'renew_once', 'frequency_cap'],
        ];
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
            if (($this->formData['cta_name_action'] ?? null) !== 'SEND_MESSAGE') {
                $this->formData['cta_text'] = __('business/ads.builder.ctas.SEND_MESSAGE');
            }
            $this->formData['cta_name_action'] = 'SEND_MESSAGE';
        }
        if ($key === 'cta_type') {
            if ($value === 'SEND_MESSAGE' && config('ads.messenger_enabled')
                && ($this->formData['destination_type'] ?? null) === 'external_url'
                && blank($this->formData['target_url'] ?? null)) {
                $this->formData['destination_type'] = 'zulors_message';
            }
            // The picker sends the name alongside the action so edits made before Continue are preserved.
            if (($this->formData['cta_name_action'] ?? null) !== $value) {
                $labels = __('business/ads.builder.ctas');
                $this->formData['cta_text'] = $labels[$value] ?? '';
            }
            if ($value === 'NO_BUTTON') $this->formData['target_url'] = null;
        }
        foreach ($this->stepFields() as $step => $fields) {
            if (in_array(explode('.', (string) $key)[0], $fields, true)) {
                $this->invalidateReview($step);
                return;
            }
        }
    }

    public function editStep(int $step): void
    {
        if ($step >= 1 && $step <= min(5, $this->completedStep + 1)) {
            $this->currentStep = $step;
            $this->confirming = false;
            $this->dispatch('ad-step-focus');
        }
    }

    public function nextStep(?int $from = null): ?int
    {
        if ($from === null && $this->currentStep >= 6) {
            $this->requestConfirmation();
            return null;
        }
        if ($from !== null) {
            abort_unless($from >= 1 && $from <= 5, 422);
            $this->currentStep = min($from, $this->completedStep + 1);
            $this->confirming = false;
            $this->reviewFingerprint = '';
            if ($this->currentStep !== $from) {
                $this->resetValidation();
                return $this->currentStep;
            }
        }
        $this->validateBuilder($this->currentStep);
        $this->completedStep = max($this->completedStep, $this->currentStep);
        if ($this->currentStep === 5) {
            $this->validateBuilder();
            $this->reviewFingerprint = $this->fingerprint();
        }
        $this->currentStep = min(6, $this->currentStep + 1);
        return $this->currentStep;
    }

    public function updatedTargetTopicChips(): void
    {
        $this->invalidateReview(4);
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

    public function cancelConfirmation(): void
    {
        $this->confirming = false;
        $this->dispatch('ad-confirmation-cancelled');
    }

    public function confirmSave()
    {
        if ($this->currentStep !== 6 || ! $this->confirming || ! hash_equals($this->reviewFingerprint, $this->fingerprint())) {
            $this->addError('save', __('business/ads.builder.review_again'));
            return;
        }
        return $this->persistForm(false);
    }

    private function fingerprint(): string
    {
        return hash('sha256', json_encode([$this->formData, $this->targetTopicChips,
            array_map(fn ($file) => $file->getFilename(), $this->creativeFiles()), $this->directCreativeId, $this->removeMain, $this->removeReels, array_keys($this->removedImages)]));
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
            $this->validate($rules, attributes: collect($this->formData)->mapWithKeys(fn($value, $key) => ['formData.' . $key => str_replace('_', ' ', $key)])->all());
            if ($step === null || $step === 5) {
                foreach ($this->usesBangladeshBudget() ? [] : ['start_at', 'end_at'] as $field) {
                    $date = $this->scheduleDate($field);
                    if ($date && $date->setTimezone($this->scheduleTimezone())->format('Y-m-d\\TH:i') !== $this->formData[$field]) {
                        throw ValidationException::withMessages(['formData.' . $field => __('business/ads.builder.invalid_schedule_time')]);
                    }
                }
            }
            if (($step === null || $step === 5) && !$draft && $this->usesBangladeshBudget()
                && $this->upsertType === 'create' && $this->plannedBangladeshStart()?->lte(now())) {
                throw ValidationException::withMessages(['formData.start_time' => __('business/ads.schedule.future_start')]);
            }
            if ($step === null || $step === 2) {
                $this->validateUpload('creative');
                if (($this->formData['source_type'] ?? '') === 'post') {
                    $post = $this->selectedSourcePost();
                    if ((! $draft || filled($this->formData['source_post_id'] ?? null)) && ! $post) {
                        throw ValidationException::withMessages(['formData.source_post_id' => __('business/ads.form.source_post_required')]);
                    }
                    if (! $draft && $post && ! $post->type->isTextified()
                        && ! $post->media->first()?->status->isProcessed()) {
                        throw ValidationException::withMessages(['formData.source_post_id' => __('business/ads.builder.invalid_media')]);
                    }
                } elseif (! $draft && !$this->creativeFiles()) {
                    $direct = $this->directCreative();
                    $media = $this->keptAdMedia($this->freshAdMedia())->first();
                    if ($direct?->status === 'failed') {
                        throw ValidationException::withMessages(['creative' => __('business/ads.builder.upload_error')]);
                    }
                    if (! $direct && (! $media?->status->isProcessed() || $media->type->value !== $this->formData['media_type'])) {
                        throw ValidationException::withMessages(['creative' => __('business/ads.form.creative_required')]);
                    }
                }
            }
            if (($step === null || $step === 4) && $this->upsertType === 'edit'
                && !$this->usesBangladeshBudget()
                && (float) $this->formData['total_budget'] !== (float) $this->adData->total_budget) {
                throw ValidationException::withMessages(['formData.total_budget' => __('business/ads.form.budget_edit')]);
            }
            if (! $draft && ($step === null || $step === 2) && !($this->adData->reels_media_id && !$this->creative && !$this->directCreative())
                && (($this->formData['source_type'] ?? '') === 'post'
                    ? $this->postAdType($this->selectedSourcePost()) !== 'video'
                    : $this->formData['media_type'] === 'image')
                && in_array('reels', $this->formData['placement_flags'] ?? [], true)) {
                $placements = array_values(array_diff($this->formData['placement_flags'], ['reels']));
                $this->formData['placement_flags'] = $placements ?: ['feed'];
            }
            if (! $draft && $step === null && in_array('reels', $this->formData['placement_flags'] ?? [], true)
                && ($this->adData->status === AdStatus::DRAFT || data_get($this->formData, 'media_presentation.reels'))
                && (! data_get($this->formData, 'media_presentation.reels.approved')
                    || ($this->directCreative() && $this->directCreative()->status !== 'ready'))) {
                throw ValidationException::withMessages(['formData.media_presentation' => __('business/ads.builder.crop_required')]);
            }
        } catch (ValidationException $e) {
            foreach (array_keys($e->errors()) as $key) {
                $steps = $this->stepFields();
                if ($this->currentStep === 5) $steps = [5 => $steps[5]] + $steps;
                foreach ($steps as $number => $fields) {
                    if (in_array((str_starts_with($key, 'targetTopicChips') ? 'target_topics' : (explode('.', $key)[1] ?? '')), $fields, true) || ($number === 2 && $key === 'creative')) {
                        $this->currentStep = $number;
                        $this->completedStep = min($this->completedStep, $number - 1);
                        break 2;
                    }
                }
            }
            $this->reviewFingerprint = '';
            $this->confirming = false;
            $this->dispatch('ad-validation-focus');
            throw $e;
        }
    }

    public function render()
    {
        $selectedPost = ($this->formData['source_type'] ?? '') === 'post'
            ? $this->selectedSourcePost()
            : null;

        $this->scheduleClock = now(BangladeshAdBudget::ZONE)->format('Y-m-d\TH:i');
        $fixedBudget = $this->usesBangladeshBudget();
        $budgetReached = $this->currentStep >= 4 || $this->completedStep >= 3;
        $hasReels = in_array('reels', $this->formData['placement_flags'] ?? [], true);
        if ($fixedBudget && ($this->budgetBalance === null || in_array($this->currentStep, [4, 6], true))) {
            $summary = app(AdRewardService::class)->getWalletSummary($this->adData->user);
            $this->budgetBalance = $summary['balance'] + [
                'usd' => ($this->adData->user->wallet?->currency ?? config('app.default_currency', 'USD')) === 'USD',
            ];
        }

        return view('livewire.business.ads.upsert', [
            'stepFields' => $this->stepFields(),
            'selectedSourcePost' => $selectedPost,
            'selectedBoostPost' => $selectedPost ? $this->boostPostSummary($selectedPost) : null,
            'fixedBudget' => $fixedBudget,
            'reviewBudget' => ! $fixedBudget && $this->currentStep === 6 && $this->reviewFingerprint
                ? app(\App\Services\Ad\CampaignReviewBudget::class)->summarize(
                    $this->adData,
                    $this->upsertType === 'edit' ? $this->adData : null,
                    $this->formData,
                    $this->scheduleDate('start_at'),
                    $this->scheduleDate('end_at'),
                ) : null,
            'dailyViewHistory' => $fixedBudget && $budgetReached
                ? app(BangladeshAdBudget::class)->historicalRange($this->formData['objective'], $this->formData['placement_flags'] ?? []) : null,
            'fixedRateCents' => $this->fixedRateCents(),
            'previewData' => ($this->currentStep === 6 || ($budgetReached && $fixedBudget) || $hasReels) ? $this->previewData($selectedPost) : [],
        ]);
    }

    public function getRules(bool $draft = false)
    {
        $noButton = __('business/ads.form.cta_presets.no_button');
        $rules = [
            'formData.media_presentation' => ['nullable', 'array:reels'],
            'formData.media_presentation.reels' => ['sometimes', 'array:x,y,approved'],
            'formData.media_presentation.reels.x' => ['required_with:formData.media_presentation.reels', 'numeric', 'between:0,100'],
            'formData.media_presentation.reels.y' => ['required_with:formData.media_presentation.reels', 'numeric', 'between:0,100'],
            'formData.media_presentation.reels.approved' => ['sometimes', 'boolean'],
            'formData.source_type' => ['required', Rule::in(['creative', 'post'])],
            'formData.objective' => ['required', Rule::in(['traffic', 'message', 'booking', 'offer', 'awareness'])],
            'formData.placement_flags' => ['required', 'array', 'min:1'],
            'formData.placement_flags.*' => [Rule::in(['feed', 'reels', 'sidebar'])],
            'formData.cta_type' => ['required', Rule::in(['NO_BUTTON', 'ORDER_NOW', 'BOOK_NOW', 'GET_OFFER', 'SIGN_UP', 'SEND_MESSAGE', 'LEARN_MORE', 'VISIT_WEBSITE', 'CALL_NOW', 'WHATSAPP_MESSAGE'])],
            'formData.destination_type' => ['required', Rule::in(['external_url', 'internal_post', 'profile', 'message', ...((config('ads.messenger_enabled') || $this->adData->destination_type === 'zulors_message') ? ['zulors_message'] : []), 'product', 'offer', 'booking', 'phone', 'whatsapp'])],
            'formData.start_at' => ['nullable', 'date_format:Y-m-d\\TH:i'],
            'formData.end_at' => array_filter(['nullable', 'date_format:Y-m-d\\TH:i', filled($this->formData['start_at'] ?? null) ? 'after_or_equal:formData.start_at' : null]),
            'formData.frequency_cap' => ['nullable', 'integer', 'min:1', 'max:100'],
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
            'targetTopicChips' => ['array'],
            'targetTopicChips.*' => ['string', 'max:320'],
        ];

        $destinationType = $this->formData['destination_type'] ?? 'external_url';
        $hasAdvertiserPhone = filled($this->adData->user?->phone);
        $hasSourcePost = ($this->formData['source_type'] ?? 'creative') === 'post'
            && filled($this->formData['source_post_id'] ?? null);
        $derivedDestination = in_array($destinationType, ['profile', 'zulors_message'], true)
            || ($destinationType === 'internal_post' && $hasSourcePost)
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
            if ($this->upsertType === 'create') {
                $rules['formData.renew_once'] = ['sometimes', 'boolean'];
                $rules['formData.schedule_mode'] = ['required', Rule::in(['automatic', 'scheduled'])];
                if (($this->formData['schedule_mode'] ?? null) === 'scheduled') {
                    $rules['formData.start_date'] = ['required_with:formData.schedule_mode', 'date_format:Y-m-d'];
                    $rules['formData.start_time'] = ['required_with:formData.schedule_mode', 'date_format:H:i'];
                }
                $rules['formData.daily_budget'] = ['required', 'numeric', 'decimal:0,2',
                    'min:' . max(config('ads.bangladesh.min_daily'), $this->fixedRateCents() / 100), 'max:' . config('ads.bangladesh.max_daily')];
                $rules['formData.duration_days'] = ['required', 'integer', 'between:1,' . config('ads.bangladesh.max_days')];
            }
            $rules['formData.target_category'] = ['nullable', Rule::in(AdInterestCatalog::CATEGORY_KEYS)];
            $rules['targetTopicChips'] = ['array', 'max:' . AdInterestCatalog::MAX_SELECTED];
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

    public function saveDraft()
    {
        abort_unless($this->adData->fresh()->status === AdStatus::DRAFT, 403);
        return $this->persistForm(true);
    }

    private function usesBangladeshBudget(): bool
    {
        return $this->adData->billing_policy_version === BangladeshAdBudget::VERSION
            || (config('ads.bangladesh.builder_enabled') && $this->adData->status === AdStatus::DRAFT);
    }

    private function fixedRateCents(): int
    {
        return $this->adData->billing_policy_version === BangladeshAdBudget::VERSION
            ? BangladeshAdBudget::cents($this->adData->price_per_view)
            : BangladeshAdBudget::rateCents();
    }

    private function scheduleTimezone(): string
    {
        return $this->usesBangladeshBudget() ? BangladeshAdBudget::ZONE : config('app.timezone', 'UTC');
    }

    private function scheduleDate(string $field): ?Carbon
    {
        $value = $this->formData[$field] ?? null;
        return filled($value)
            ? Carbon::createFromFormat('!Y-m-d\\TH:i', $value, $this->scheduleTimezone())->setTimezone(date_default_timezone_get())
            : null;
    }

    private function plannedBangladeshStart(): ?Carbon
    {
        if (($this->formData['schedule_mode'] ?? null) !== 'scheduled') return null;

        return Carbon::createFromFormat('!Y-m-d H:i', $this->formData['start_date'] . ' ' . $this->formData['start_time'],
            BangladeshAdBudget::ZONE)->setTimezone(date_default_timezone_get());
    }

    private function persistForm(bool $draft)
    {
        $this->authorizeOwner();
        $this->validateBuilder(draft: $draft);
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

        $updateData = [
            'media_presentation' => $this->formData['media_presentation'] ?? null,
            'source_type' => $sourceType,
            'source_post_id' => $sourcePost?->id,
            'objective' => $this->formData['objective'],
            'placement_flags' => array_values(array_unique($this->formData['placement_flags'] ?? [])),
            'cta_type' => ($this->formData['cta_type'] ?? '') === 'NO_BUTTON' || ($this->formData['cta_text'] ?? '') === $noButton
                ? 'NO_BUTTON'
                : $this->formData['cta_type'],
            'destination_type' => $this->formData['destination_type'],
            'start_at' => $this->usesBangladeshBudget() ? null : $this->scheduleDate('start_at'),
            'end_at' => $this->usesBangladeshBudget() ? null : $this->scheduleDate('end_at'),
            'frequency_cap' => $this->formData['frequency_cap'] ?: null,
            'target_category' => filled($this->formData['target_category'] ?? null) ? trim($this->formData['target_category']) : null,
            'title' => e($sourceType === 'post' ? $this->postPreviewTitle($sourcePost) : $this->formData['title']),
            'content' => e($sourceType === 'post' ? $sourcePost?->content : $this->formData['content']),
            'cta_text' => e($isNoButton ? $noButton : $this->formData['cta_text']),
            'message_greeting' => ! $isNoButton && $destinationType === 'zulors_message'
                ? (blank($greeting = trim((string) ($this->formData['message_greeting'] ?? ''))) ? null : $greeting)
                : null,
            'cta_message' => $isNoButton ? null : (trim((string) ($this->formData['cta_message'] ?? '')) ?: null),
            'price_per_view' => $this->formData['price_per_view'] ?: config('ads.price_per_view'),
            'target_topics' => $this->normalizeTargetTopics(),
            'target_url' => $isNoButton || $derivedDestination || blank($this->formData['target_url'] ?? null) ? null : app(AdUrlNormalizer::class)->normalize($this->formData['target_url']),
            'type' => $sourceType === 'post' ? $this->postAdType($sourcePost) : $this->formData['media_type'],
        ];

        if($this->upsertType == 'create') {
            $updateData['approval'] = AdApproval::PENDING;
            $updateData['status'] = $draft ? AdStatus::DRAFT : AdStatus::PUBLISHED;
            $updateData['total_budget'] = $this->formData['total_budget'] ?: 0;
            $updateData['funding_metadata'] = null;
            $updateData['pause_reason'] = null;
        }
        else if($this->upsertType == 'edit') {
            // If the ad is rejected, set it to pending.
            // This is to allow the user to update the ad and resubmit it for approval.
            if($this->adData->approval->isRejected()) {
                $updateData['approval'] = AdApproval::PENDING;
            }

        }

        if ($this->usesBangladeshBudget()) {
            $creating = $this->upsertType === 'create';
            $daily = $creating ? ($this->formData['daily_budget'] ?? null) : $this->adData->daily_budget;
            $days = $creating ? ($this->formData['duration_days'] ?? null) : $this->adData->duration_days;
            $start = $creating ? $this->plannedBangladeshStart() : $this->adData->start_at;
            $updateData['start_at'] = $start;
            $updateData['end_at'] = !$creating ? $this->adData->end_at
                : ($start && $days ? app(BangladeshAdBudget::class)->endAt($start, (int) $days)->setTimezone(date_default_timezone_get()) : null);
            $updateData['price_per_view'] = $this->fixedRateCents() / 100;
            $updateData['country_code'] = 'BD';
            $updateData['billing_policy_version'] = BangladeshAdBudget::VERSION;
            if ($creating && config('ads.bangladesh.renewal_controls_enabled')) {
                $updateData['renew_once'] = (bool) ($this->formData['renew_once'] ?? false);
            }
            if ($creating && $draft && (!$daily || !$days) && $this->adData->billing_policy_version !== BangladeshAdBudget::VERSION
                && (float) $this->adData->total_budget > 0) {
                // Keep the saved budget until the advertiser supplies its replacement.
                unset($updateData['total_budget'], $updateData['price_per_view'],
                    $updateData['country_code'], $updateData['billing_policy_version']);
            } elseif ($creating) {
                $updateData['daily_budget'] = $daily;
                $updateData['duration_days'] = $days;
                $updateData['total_budget'] = BangladeshAdBudget::cents($daily) * (int) $days / 100;
            }
        }

        $assets = [];
        $uploads = app(AdCreativeUpload::class);
        try {
            if ($sourceType === 'creative') {
                foreach ($this->creativeFiles() as $file) {
                    $assets['main'][] = $uploads->prepare($file, $this->formData['media_type']);
                }
            }
            $this->adData = app(AdBuilderPersistence::class)->save($this->adData, $updateData, $this->savedVersion, $assets,
                $this->removeMain || $sourceType === 'post', $this->removeReels || !empty($assets['main']) || (bool) $this->directCreative() || ! in_array('reels', $updateData['placement_flags'], true),
                $this->directCreative()?->id, $this->directCreativeId,
                $sourceType === 'creative' && $this->formData['media_type'] === 'image',
                array_keys($this->removedImages));
        } catch (Throwable $e) {
            foreach ($assets['main'] ?? [] as $asset) $uploads->discard($asset);
            if ($e instanceof ValidationException) throw $e;
            report($e);
            $this->addError('save', __('business/ads.builder.save_error'));
            return false;
        }
        $this->savedVersion = app(AdBuilderPersistence::class)->version($this->adData);
        $this->creative = null;
        $this->removedImages = $this->validatedUploadKeys = [];
        $this->removeMain = $this->removeReels = false;
        $this->refreshAdMedia();
        if (! $draft && $this->adData->creative_submitted_at) {
            $this->savedMessage = __('business/ads.builder.preparing_video');
            $this->confirming = false;
            $this->dispatch('ad-builder-saved');

            return;
        }
        $this->savedMessage = __('business/ads.builder.' . ($draft ? 'draft_saved' : ($this->upsertType === 'create' ? 'submitted' : 'changes_saved')));
        $this->dispatch('ad-builder-saved');
        if ($draft) {
            if ($this->currentStep === 6) $this->reviewFingerprint = $this->fingerprint();
            return;
        }
        session()->flash('flashMessage', ['type' => 'success', 'content' => $this->savedMessage]);
        return redirect()->route('business.ads.index');
    }

    public function updatedFormDataSourceType($value): void
    {
        $this->creative = null;
        $this->removedImages = $this->validatedUploadKeys = [];

        if ($value === 'post') {
            $this->formData['source_post_id'] ??= null;
            $this->resetBoostPostCtaState();
        } elseif ($value === 'creative') {
            $this->formData['cta_type'] = 'SEND_MESSAGE';
            $this->formData['cta_text'] = __('business/ads.form.cta_presets.send_message');
            $this->formData['target_url'] = null;
            $this->formData['cta_message'] = null;
            $this->formData['destination_type'] = config('ads.messenger_enabled') ? 'zulors_message' : 'external_url';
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
        $this->removedImages = $this->validatedUploadKeys = [];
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
        if ($this->usesBangladeshBudget()) return $topics;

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

    #[Renderless]
    public function browseBoostPosts(string $search = '', string $sort = 'recent', int $page = 1): array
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
        $media = $post->media->first();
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
            ->with(['media', 'topics'])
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
        $media = $post?->media?->first();

        return $media?->type->value ?: ($post?->type->value ?: MediaType::IMAGE->value);
    }

    private function previewData(?Post $post): array
    {
        $media = $post ? $post->media->first() : $this->keptAdMedia($this->adMedia)->first();
        $upload = $this->directCreative();
        if ($upload?->status === 'ready') $media = new \App\Models\Media($upload->items->first()->output);
        $temporary = !$post ? ($this->creativeFiles()[0] ?? null) : null;
        $title = $post ? $this->postPreviewTitle($post) : ($this->formData['title'] ?? '');
        $content = $post ? $post->content : ($this->formData['content'] ?? '');
        $images = $this->imagePreviewUrls($post);
        $reels = $this->removeReels || $temporary || $upload ? null : $this->adData->reelsMedia;
        $previewAd = clone $this->adData;
        $previewAd->fill(collect($this->formData)->only(['cta_type', 'destination_type', 'target_url', 'cta_message', 'message_greeting'])->all());
        $previewAd->setRelation('sourcePost', $post);
        $destination = app(AdDestinationResolver::class)->resolve($previewAd);
        $nativeMessage = $previewAd->destination_type === 'zulors_message' && $previewAd->cta_type !== 'NO_BUTTON';
        return [
            'images' => $images,
            'media_presentation' => $this->formData['media_presentation'] ?? null,
            'media_metadata' => $media?->metadata ?? [],
            'reels_metadata' => ($reels ?: $media)?->metadata ?? [],
            'title' => $title,
            'headline' => html_entity_decode((string) ($this->adData->headline ?: $title), ENT_QUOTES, 'UTF-8'),
            'primary_text' => html_entity_decode((string) ($this->adData->primary_text ?: $content), ENT_QUOTES, 'UTF-8'),
            'cta_type' => $this->formData['cta_type'],
            'cta_text' => $this->formData['cta_text'],
            'target_url' => $destination,
            'cta_enabled' => $nativeMessage || ($this->formData['cta_type'] !== 'NO_BUTTON' && filled($destination)),
            'native_message' => $nativeMessage,
            'message_greeting' => $nativeMessage ? trim((string) ($this->formData['message_greeting'] ?? '')) : '',
            'message_card_source' => $post ? 'post' : 'ad',
            'media_type' => $temporary ? $this->formData['media_type'] : ($media?->type->value ?: 'text'),
            'media_url' => $images[0] ?? ($temporary ? $temporary->temporaryUrl() : $media?->source_url),
            'thumbnail_url' => $temporary ? null : $media?->thumbnail_url,
            'reels_media_type' => ($reels?->type->value ?: ($media?->type->value ?: 'text')),
            'reels_media_url' => ($reels?->source_url ?: ($temporary ? $temporary->temporaryUrl() : $media?->source_url)),
            'reels_thumbnail_url' => ($reels?->thumbnail_url ?: $media?->thumbnail_url),
        ];
    }

    public function imagePreviewUrls(?Post $post = null): array
    {
        if (!$post) return array_column($this->creativeImageItems(), 'url');

        return $post->media->filter(fn ($item) => $item->type === MediaType::IMAGE)
            ->map(fn ($item) => $item->source_url)->filter()->values()->all();
    }

    public function creativeImageItems(): array
    {
        if (($this->formData['media_type'] ?? null) !== 'image') return [];

        $items = $this->keptAdMedia($this->adMedia)->filter(fn ($item) => $item->type === MediaType::IMAGE)
            ->map(fn ($item) => ['key' => 'saved-' . $item->id, 'url' => $item->source_url])->values()->all();
        foreach ($this->creativeFiles() as $file) {
            $items[] = ['key' => $this->uploadImageKey($file), 'url' => $file->temporaryUrl(), 'name' => $file->getClientOriginalName()];
        }

        return $items;
    }

    private function freshAdMedia()
    {
        $this->adData->unsetRelation('media');

        return $this->adData->media()->orderBy('id')->get()
            ->reject(fn($mediaItem) => (int) $mediaItem->id === (int) $this->adData->reels_media_id)
            ->values();
    }

    private function refreshAdMedia(): void
    {
        $this->adMedia = $this->freshAdMedia();
    }
}
