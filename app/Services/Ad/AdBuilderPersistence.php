<?php

namespace App\Services\Ad;

use App\Actions\Media\DeleteMediaAction;
use App\Enums\Ad\AdStatus;
use App\Events\Media\MediaDeletedEvent;
use App\Models\Ad;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class AdBuilderPersistence
{
    public function version(Ad $ad): string
    {
        // Delivery counters can change while editing; only compare editable state.
        $attributes = collect($ad->getRawOriginal())->except([
            'updated_at', 'views_count', 'clicks_count', 'spent_budget', 'last_show_at', 'last_charge_at', 'funding_metadata',
            'creative_upload_id', 'creative_submitted_at',
        ])->sortKeys()->all();
        return hash('sha256', json_encode([$attributes, $ad->media()->orderBy('id')->pluck('id')->all()]));
    }

    public function save(Ad $ad, array $values, string $version, array $assets, bool $removeMain, bool $removeReels, ?string $uploadId = null, ?string $expectedUploadId = null, bool $appendImages = false, array $removedImages = []): Ad
    {
        $obsolete = [];
        $saved = DB::transaction(function () use ($ad, $values, $version, $assets, $removeMain, $removeReels, $uploadId, $expectedUploadId, $appendImages, $removedImages, &$obsolete) {
            $current = Ad::query()->where('user_id', me()->id)->lockForUpdate()->findOrFail($ad->id);
            if (! hash_equals($version, $this->version($current))) {
                throw ValidationException::withMessages(['save' => __('business/ads.builder.conflict')]);
            }
            if ($current->status !== AdStatus::DRAFT && array_key_exists('total_budget', $values)
                && (float) $values['total_budget'] !== (float) $current->total_budget) {
                throw ValidationException::withMessages(['formData.total_budget' => __('business/ads.form.budget_edit')]);
            }
            if ((($values['status'] ?? null) === AdStatus::PUBLISHED || isset($assets['main'])) && $values['source_type'] === 'creative'
                && $current->creative_upload_id !== $expectedUploadId) {
                throw ValidationException::withMessages(['creative' => __('business/ads.builder.creative_changed')]);
            }
            if ($uploadId) {
                $transfer = app(AdCreativeTransfer::class);
                $upload = $transfer->current($current);
                if ($current->status !== AdStatus::DRAFT || $upload?->id !== $uploadId
                    || $upload->items->first()?->type !== $values['type'] || $upload->status === 'cancelled') {
                    throw ValidationException::withMessages(['creative' => __('business/ads.builder.upload_error')]);
                }
                if ($values['status'] === AdStatus::PUBLISHED) {
                    if ($upload->status === 'failed') {
                        throw ValidationException::withMessages(['creative' => __('business/ads.builder.upload_error')]);
                    }
                    if ($removeReels || isset($assets['reels'])) {
                        if ($current->reelsMedia) {
                            $obsolete[] = $current->reelsMedia;
                            $current->reelsMedia->deleteQuietly();
                        }
                        $values['reels_media_id'] = isset($assets['reels']) ? $current->media()->create($assets['reels'])->id : null;
                    }
                    $values['status'] = AdStatus::DRAFT;
                    $values['creative_submitted_at'] = now();
                    $current->update($values);
                    if ($upload->status === 'ready') $transfer->submitReady($current, $upload);

                    return $current->fresh();
                }
                $values['creative_submitted_at'] = null;
            } elseif ($current->creative_upload_id && (($values['status'] ?? null) === AdStatus::PUBLISHED || isset($assets['main']))) {
                app(AdCreativeTransfer::class)->cancel($current);
            }
            $main = $current->media()->where('id', '!=', $current->reels_media_id ?: 0)->get();
            if ($removeMain || (!$appendImages && isset($assets['main']))) {
                $obsolete = $main->all();
            } elseif ($appendImages) {
                $obsolete = $main->filter(fn ($item) => $item->type->value === 'image'
                    && in_array('saved-' . $item->id, $removedImages, true))->all();
            }
            if ($removeReels || isset($assets['reels'])) {
                if ($current->reelsMedia) $obsolete[] = $current->reelsMedia;
                $values['reels_media_id'] = null;
            }
            foreach ($assets['main'] ?? [] as $asset) $current->media()->create($asset);
            if (isset($assets['reels'])) $values['reels_media_id'] = $current->media()->create($assets['reels'])->id;
            // Detach old rows transactionally; delete their files only after commit.
            foreach ($obsolete as $media) $media->deleteQuietly();
            $current->update($values);
            return $current->fresh();
        });
        foreach ($obsolete as $media) {
            try {
                (new DeleteMediaAction($media))->execute();
                MediaDeletedEvent::dispatch($media);
            } catch (Throwable $e) {
                report($e);
            }
        }
        return $saved;
    }
}
