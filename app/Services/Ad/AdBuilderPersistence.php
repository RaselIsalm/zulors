<?php

namespace App\Services\Ad;

use App\Actions\Media\DeleteMediaAction;
use App\Enums\Ad\AdApproval;
use App\Enums\Ad\AdStatus;
use App\Events\Media\MediaDeletedEvent;
use App\Models\Ad;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Throwable;

class AdBuilderPersistence
{
    public const STEP_FIELDS = [
        1 => ['source_type', 'objective', 'product_mode', 'placement_flags'],
        2 => ['source_post_id', 'product_id', 'media_type', 'media_presentation'],
        3 => ['title', 'content', 'cta_type', 'cta_text', 'destination_type', 'target_url', 'cta_message', 'message_greeting', 'utm_parameters'],
        4 => ['total_budget', 'price_per_view', 'billing_mode', 'target_category', 'target_topics', 'daily_budget', 'campaign_audience'],
        5 => ['duration_days', 'start_at', 'end_at', 'frequency_cap', 'schedule_mode', 'start_date', 'start_time', 'renew_once', 'delivery_schedule'],
    ];

    public function patchDraft(Ad $ad, array $patch): Ad
    {
        return DB::transaction(function () use ($ad, $patch) {
            abort_unless(config('ads.campaign_draft_writes_enabled'), 503);
            $current = Ad::query()->where('user_id', me()->id)->lockForUpdate()->findOrFail($ad->id);
            abort_unless($current->status === AdStatus::DRAFT && ! $current->creative_submitted_at && ! $current->draft_deleted_at, 409);
            abort_if($current->campaignRevision && (! config('ads.campaign_revisions_enabled')
                || $current->campaignRevision->state !== 'draft'), 409);

            $payload = $current->builder_payload ?? [];
            if (($payload['last_mutation'] ?? null) === $patch['mutation']) return $current;
            if (! hash_equals($this->version($current), $patch['version'])) {
                logger()->info('Campaign draft version conflict', ['ad_id' => $current->id]);
                throw ValidationException::withMessages(['save' => __('business/ads.builder.conflict')]);
            }

            $incomingForm = $patch['form'];
            unset($incomingForm['headline'], $incomingForm['primary_text']);
            $form = $this->validateDraftPatch($incomingForm, $current);
            $savedForm = $payload['form'] ?? [];
            unset($savedForm['headline'], $savedForm['primary_text']);
            $topics = $patch['topics'] ?? $payload['topics'] ?? $current->target_topics ?? [];
            $values = [
                'builder_payload' => [
                    'form' => array_replace($savedForm, $form),
                    'topics' => array_values(array_unique(array_filter(array_map('trim', $topics)))),
                    'last_mutation' => $patch['mutation'],
                ],
                'current_step' => min($patch['step'], $patch['completed'] + 1),
                'completed_step' => $patch['completed'],
                'last_edited_at' => now(),
            ];
            if (array_key_exists('name', $patch)) $values['campaign_name'] = trim($patch['name'] ?? '') ?: null;
            $current->update($values);

            return $current->fresh();
        }, 3);
    }

    private function validateDraftPatch(array $form, Ad $ad): array
    {
        $constraints = config('ads.ad.validation');
        $allowed = implode(',', array_merge(...array_values(self::STEP_FIELDS)));
        $validated = Validator::make(['form' => $form], [
            'form' => ['array:'.$allowed],
            'form.source_type' => [Rule::in(['creative', 'post'])],
            'form.objective' => [Rule::in(['traffic', 'message', 'booking', 'offer', 'awareness', 'lead', ...((config('campaign_delivery.enabled') || $ad->objective === 'engagement') ? ['engagement'] : [])])],
            'form.media_type' => ['nullable', Rule::in(['image', 'video', 'text', 'gif'])],
            'form.source_post_id' => ['nullable', 'integer', 'min:1'],
            'form.product_mode' => ['boolean'],
            'form.product_id' => ['nullable', 'integer', 'min:1'],
            'form.placement_flags' => ['array', 'max:'.count(AdDeliveryService::placements())],
            'form.placement_flags.*' => ['distinct', Rule::in(\App\Services\Ad\AdDeliveryService::placements())],
            'form.media_presentation' => ['nullable', 'array:reels'],
            'form.media_presentation.reels' => ['array:x,y,approved,asset', 'required_array_keys:x,y,approved'],
            'form.media_presentation.reels.x' => ['numeric', 'between:0,100'],
            'form.media_presentation.reels.y' => ['numeric', 'between:0,100'],
            'form.media_presentation.reels.approved' => ['boolean'],
            'form.media_presentation.reels.asset' => ['nullable', 'regex:/\A[a-f0-9]{64}\z/'],
            'form.title' => ['nullable', 'string', 'max:'.$constraints['title']['max']],
            'form.content' => ['nullable', 'string', 'max:'.$constraints['content']['max']],
            'form.cta_type' => [Rule::in(array_keys(__('business/ads.builder.ctas')))],
            'form.destination_type' => [Rule::in(['external_url', 'internal_post', 'profile', 'message', 'product', 'offer', 'booking', 'phone', 'whatsapp',
                ...((config('ads.messenger_enabled') || $ad->destination_type === 'zulors_message') ? ['zulors_message'] : []),
                ...(($form['objective'] ?? null) === 'lead' ? ['lead_form'] : [])])],
            'form.cta_text' => ['nullable', 'string', 'max:'.$constraints['cta_text']['max']],
            'form.cta_message' => ['nullable', 'string', 'max:500'],
            'form.target_url' => ['nullable', 'string', 'max:'.$constraints['target_url']['max']],
            'form.message_greeting' => ['nullable', 'string', 'max:250'],
            'form.target_category' => ['nullable', 'string', 'max:120'],
            'form.target_topics' => ['nullable', 'string', 'max:'.config('ads.targeting.topics_max_length', 320)],
            'form.schedule_mode' => [Rule::in(['automatic', 'scheduled'])],
            'form.renew_once' => ['boolean'],
            ...CampaignDeliverySchedule::rules('form.delivery_schedule', complete: false),
            ...CampaignAudience::rules('form.campaign_audience'),
            ...AdDestinationResolver::utmRules('form.utm_parameters'),
            ...array_fill_keys(array_map(fn ($key) => 'form.'.$key,
                ['total_budget', 'price_per_view', 'start_at', 'end_at', 'frequency_cap', 'daily_budget', 'duration_days', 'start_date', 'start_time']),
                ['nullable', static function ($key, $value, $fail) {
                    if ((! is_string($value) && ! is_numeric($value)) || strlen((string) $value) > 2048) {
                        $fail(__('validation.string', ['attribute' => $key]));
                    }
                }]),
        ])->validate();

        return $validated['form'] ?? [];
    }
    public function version(Ad $ad, ?array $mediaIds = null): string
    {
        // Delivery counters can change while editing; only compare editable state.
        $attributes = collect($ad->getRawOriginal())->except([
            'updated_at', 'views_count', 'clicks_count', 'spent_budget', 'last_show_at', 'last_charge_at', 'funding_metadata',
            'creative_upload_id', 'creative_upload_ids', 'campaign_status', 'approved_by', 'approved_at', 'delivery_generation',
        ])->reject(fn ($value, $key) => $value === null && in_array($key, ['delivery_schedule', 'utm_parameters', 'campaign_audience'], true))
            ->sortKeys()->all();
        $mediaIds ??= $ad->media()->orderBy('id')->pluck('id')->all();
        return hash('sha256', json_encode([$attributes, $mediaIds]));
    }

    public function save(Ad $ad, array $values, string $version, array $assets, bool $removeMain, bool $removeReels, ?string $uploadId = null, ?string $expectedUploadId = null, bool $draft = false, bool $revisionSubmit = false, ?string $editor = null, ?array $manifest = null): Ad
    {
        $obsolete = [];
        $saved = DB::transaction(function () use ($ad, $values, $version, $assets, $removeMain, $removeReels, $uploadId, $expectedUploadId, $draft, $revisionSubmit, $editor, $manifest, &$obsolete) {
            $current = Ad::query()->where('user_id', me()->id)->lockForUpdate()->findOrFail($ad->id);
            abort_if($current->draft_deleted_at || $current->archived_at
                || $current->campaign_status === \App\Enums\Ad\CampaignStatus::IN_REVIEW, 409);
            if ($current->status === AdStatus::DRAFT) {
                abort_unless(config('ads.campaign_draft_writes_enabled'), 503);
            }
            if ($current->campaignRevision) {
                abort_unless(config('ads.campaign_revisions_enabled') && $current->campaignRevision->state === 'draft'
                    && ($draft || $revisionSubmit), 409);
            }
            if (! $draft && ! $revisionSubmit && $current->status !== AdStatus::DRAFT
                && $current->approval === AdApproval::APPROVED && config('ads.campaign_revisions_enabled')) {
                throw ValidationException::withMessages(['save' => __('Reopen this campaign to edit it as an unpublished update.')]);
            }
            if ($draft) {
                abort_unless($current->status === AdStatus::DRAFT, 409);
                if ($current->creative_submitted_at) {
                    $transfer = app(AdCreativeTransfer::class);
                    $upload = $transfer->current($current, lock: true);
                    if ($upload && in_array($upload->status, ['uploading', 'processing', 'ready'], true)) {
                        throw ValidationException::withMessages(['save' => __('Campaign submission is in progress.')]);
                    }
                    $values['creative_submitted_at'] = null;
                }
            }
            if (! $draft && $current->creative_submitted_at
                && in_array(app(AdCreativeTransfer::class)->current($current, lock: true)?->status, ['uploading', 'processing', 'ready'], true)) {
                throw ValidationException::withMessages(['save' => __('Campaign submission is in progress.')]);
            }
            if (! hash_equals($version, $this->version($current))) {
                logger()->info('Campaign editor conflict', ['ad_id' => $current->id]);
                throw ValidationException::withMessages(['save' => __('business/ads.builder.conflict')]);
            }
            if ($current->status !== AdStatus::DRAFT && array_key_exists('total_budget', $values)
                && (float) $values['total_budget'] !== (float) $current->total_budget) {
                throw ValidationException::withMessages(['formData.total_budget' => __('business/ads.form.budget_edit')]);
            }
            if ($manifest !== null) {
                app(CampaignCreativeList::class)->save($current, $editor ?? '', $manifest, $values, $draft, $revisionSubmit);

                return $current->fresh();
            }
            if ($editor && $current->status === AdStatus::DRAFT) {
                $form = $draft ? ($values['builder_payload']['form'] ?? []) : $values;
                $selected = ($form['source_type'] ?? null) === 'creative' ? $expectedUploadId : null;
                if ($selected && $selected !== $current->creative_upload_id) {
                    $type = $form[$draft ? 'media_type' : 'type'] ?? null;
                    $candidate = app(AdCreativeTransfer::class)->selected($current, $editor, $selected, lock: true);
                    if ($candidate?->items->first()?->type !== $type) {
                        throw ValidationException::withMessages(['creative' => __('business/ads.builder.creative_changed')]);
                    }
                }
                app(AdCreativeTransfer::class)->attach($current, $editor, $selected);
                $expectedUploadId = $selected;
            }
            if ((($values['status'] ?? null) === AdStatus::PUBLISHED || $revisionSubmit) && $values['source_type'] === 'creative'
                && $current->creative_upload_id !== $expectedUploadId) {
                throw ValidationException::withMessages(['creative' => __('business/ads.builder.creative_changed')]);
            }
            if ($uploadId && ! $draft) {
                $transfer = app(AdCreativeTransfer::class);
                $upload = $transfer->current($current);
                if ($current->status !== AdStatus::DRAFT || $upload?->id !== $uploadId
                    || $upload->items->first()?->type !== $values['type'] || $upload->status === 'cancelled') {
                    throw ValidationException::withMessages(['creative' => __('business/ads.builder.upload_error')]);
                }
                if ($revisionSubmit) {
                    if ($upload->status !== 'ready') {
                        throw ValidationException::withMessages(['creative' => __('Wait for the creative to finish processing.')]);
                    }
                    $current->update($values);
                    $transfer->submitReady($current, $upload, publish: false);

                    return $current->fresh();
                }
                if ($values['status'] === AdStatus::PUBLISHED) {
                    if ($upload->status !== 'ready') {
                        throw ValidationException::withMessages(['creative' => __('Wait for the creative to finish processing.')]);
                    }
                    $values['creative_submitted_at'] = null;
                    $current->update($values);
                    $transfer->submitReady($current, $upload);

                    return $current->fresh();
                }
                $values['creative_submitted_at'] = null;
            } elseif ($current->creative_upload_id && (($values['status'] ?? null) === AdStatus::PUBLISHED || $revisionSubmit)) {
                app(AdCreativeTransfer::class)->cancel($current);
            }
            $main = $current->media()->where('id', '!=', $current->reels_media_id ?: 0)->get();
            if ($removeMain || isset($assets['main'])) $obsolete = $main->all();
            if ($removeReels || isset($assets['reels'])) {
                if ($current->reelsMedia) $obsolete[] = $current->reelsMedia;
                $values['reels_media_id'] = null;
            }
            if (isset($assets['main'])) $current->media()->create($assets['main']);
            if (isset($assets['reels'])) $values['reels_media_id'] = $current->media()->create($assets['reels'])->id;
            // Detach old rows transactionally; delete their files only after commit.
            foreach ($obsolete as $media) $media->deleteQuietly();
            $current->update($values);
            return $current->fresh();
        });
        foreach ($obsolete as $media) {
            DB::afterCommit(function () use ($media) {
                try {
                    (new DeleteMediaAction($media))->execute();
                    MediaDeletedEvent::dispatch($media);
                } catch (Throwable $e) {
                    report($e);
                }
            });
        }
        return $saved;
    }
}
