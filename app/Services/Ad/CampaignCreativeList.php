<?php

namespace App\Services\Ad;

use App\Actions\Media\DeleteMediaAction;
use App\Enums\Ad\AdStatus;
use App\Jobs\Media\CleanupPublication;
use App\Models\Ad;
use App\Models\Media;
use App\Models\MediaPublication;
use App\Models\Post;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class CampaignCreativeList
{
    public function __construct(private AdCreativeTransfer $transfer) {}

    public function initial(Ad $ad): array
    {
        if ($ad->creative_manifest !== null) return $ad->creative_manifest;

        $uploads = $this->transfer->uploadIds($ad);
        $items = [];
        $legacyReplacement = $uploads[0] ?? null;
        if ($ad->exists) {
            foreach ($ad->media->sortBy('id') as $media) {
                $reelsOnly = (int) $ad->reels_media_id === (int) $media->id;
                $entry = [
                    'id' => 'media-'.$media->id, 'media_id' => $media->id, 'reels_only' => $reelsOnly,
                ];
                if ($legacyReplacement && ! $reelsOnly) {
                    $entry['replacement_id'] = array_shift($uploads);
                    $legacyReplacement = null;
                }
                $items[] = $entry;
            }
        }
        foreach ($uploads as $id) $items[] = ['id' => $id, 'upload_id' => $id, 'reels_only' => false];

        return ['items' => $items, 'reels_id' => $ad->reels_media_id ? 'media-'.$ad->reels_media_id : null];
    }

    public function read(Ad $ad, ?string $editor, array $manifest, bool $lock = false): Collection
    {
        $media = $ad->exists ? $ad->media->keyBy('id') : collect();
        $ids = collect($manifest['items'])->flatMap(fn ($entry) => [$entry['upload_id'] ?? null, $entry['replacement_id'] ?? null])
            ->filter()->unique()->values()->all();
        $uploads = $this->transfer->selectedMany($ad, $editor ?? '', $ids, $lock)->keyBy('id');

        return collect($manifest['items'])->map(fn ($entry) => [
            'entry' => $entry,
            'media' => $media->get($entry['media_id'] ?? null),
            'upload' => $uploads->get($entry['upload_id'] ?? null),
            'replacement' => $uploads->get($entry['replacement_id'] ?? null),
        ]);
    }

    public function validate(array $manifest): array
    {
        $manifest = Validator::make(['creativeList' => $manifest], [
            'creativeList' => ['array:items,reels_id'],
            'creativeList.items' => ['present', 'array', 'list'],
            'creativeList.items.*' => ['array:id,upload_id,media_id,replacement_id,reels_only'],
            'creativeList.items.*.id' => ['required', 'string', 'distinct', 'max:50', 'regex:/\A[a-zA-Z0-9-]+\z/'],
            'creativeList.items.*.upload_id' => ['nullable', 'uuid'],
            'creativeList.items.*.replacement_id' => ['nullable', 'uuid'],
            'creativeList.items.*.media_id' => ['nullable', 'integer', 'min:1'],
            'creativeList.items.*.reels_only' => ['required', 'boolean'],
            'creativeList.reels_id' => ['nullable', 'string', 'max:50'],
        ])->validate()['creativeList'];

        return $manifest + ['reels_id' => null];
    }

    public function describe(Ad $ad, ?string $editor, array $manifest): array
    {
        return $this->read($ad, $editor, $manifest)->map(function ($row) {
            ['entry' => $entry, 'media' => $media, 'upload' => $upload, 'replacement' => $replacement] = $row;
            $status = isset($entry['upload_id']) ? $this->transfer->uploadStatus($upload) : [];
            $asset = $media ? self::presentation($media) : ($status['asset'] ?? ['type' => $status['type'] ?? null]);

            return [
                'entry' => $entry,
                'asset' => $asset,
                'upload' => $status,
                'replacement' => $replacement ? $this->transfer->uploadStatus($replacement) : null,
            ];
        })->all();
    }

    public static function readyMedia(?MediaPublication $upload): ?Media
    {
        return $upload?->status === 'ready' && ($output = $upload->items->first()?->output)
            ? new Media($output) : null;
    }

    public static function presentation(Media $media): array
    {
        return [
            'id' => $media->id, 'type' => $media->type->value, 'source_url' => $media->source_url,
            'thumbnail_url' => $media->thumbnail_url, 'metadata' => $media->metadata,
            'framing_key' => $media->type->isVideo() ? self::framingKey($media) : null,
            'srcset' => AdImageVariants::srcset($media->metadata ?? [], $media->source_url),
        ];
    }

    public static function framingKey(Media $media): string
    {
        return hash('sha256', $media->disk."\0".$media->source_path);
    }

    public static function postReelsMedia(?Post $post): ?Media
    {
        return $post?->media->first(fn (Media $media) => $media->type->isVideo() && $media->status->isProcessed());
    }

    public function reelsRow(Collection $rows, ?string $id): ?array
    {
        if ($id !== null) return $rows->firstWhere('entry.id', $id);

        return $rows->first(fn ($row) => ! $row['entry']['reels_only'] && $this->rowMedia($row)?->type->isVideo());
    }

    public function assertReady(Ad $ad, ?string $editor, array $manifest, array $placements, bool $requiresMain): void
    {
        $rows = $this->read($ad, $editor, $manifest);
        if ($requiresMain && ! $rows->contains(fn ($row) => ! $row['entry']['reels_only'])) {
            throw ValidationException::withMessages(['creative' => __('business/ads.form.creative_required')]);
        }
        foreach ($rows as $row) {
            if (! $this->rowMedia($row)) {
                throw ValidationException::withMessages(['creative' => __('Wait for every retained creative to finish, or remove the unfinished file.')]);
            }
        }
        if (in_array('reels', $placements, true) && $manifest['reels_id'] !== null
            && ! $this->rowMedia($rows->firstWhere('entry.id', $manifest['reels_id']) ?? [])?->type->isVideo()) {
            throw ValidationException::withMessages(['reelsCreative' => __('business/ads.builder.reels_required')]);
        }
    }

    public function rowMedia(array $row): ?Media
    {
        if ($row['entry']['replacement_id'] ?? null) return self::readyMedia($row['replacement']);

        $media = $row['media'] ?? null;
        return $media?->status->isProcessed() ? $media : self::readyMedia($row['upload'] ?? null);
    }

    public function removeUpload(Ad $ad, string $id): void
    {
        $manifest = $ad->creative_manifest;
        $manifest['items'] = collect($manifest['items'])->reject(fn ($entry) => ($entry['upload_id'] ?? null) === $id)
            ->map(function ($entry) use ($id) {
                if (($entry['replacement_id'] ?? null) === $id) unset($entry['replacement_id']);
                return $entry;
            })->values()->all();
        $this->save($ad, '', $manifest, [], draft: true);
    }

    /** Called under the campaign row lock. */
    public function save(Ad $ad, string $editor, array $manifest, array $values, bool $draft, bool $revision = false): void
    {
        $manifest = $this->validate($manifest);
        $rows = $this->read($ad, $editor, $manifest, lock: true);
        $references = [];
        foreach ($rows as $row) {
            foreach (['media_id' => 'media', 'upload_id' => 'upload', 'replacement_id' => 'replacement'] as $key => $field) {
                $id = $row['entry'][$key] ?? null;
                if ($id === null) continue;
                if (! $row[$field] || isset($references[$key === 'media_id' ? 'media-'.$id : $id])) {
                    throw ValidationException::withMessages(['creative' => __('business/ads.builder.creative_changed')]);
                }
                $references[$key === 'media_id' ? 'media-'.$id : $id] = true;
            }
            if ((bool) $row['media'] === (bool) $row['upload']) {
                throw ValidationException::withMessages(['creative' => __('business/ads.builder.creative_changed')]);
            }
        }
        $uploads = $rows->flatMap(fn ($row) => [$row['upload'], $row['replacement']])->filter()->values();
        $this->transfer->attachMany($ad, $editor, $uploads->pluck('id')->all());
        $obsolete = $ad->media()->get()->keyBy('id');
        if ($draft) {
            foreach ($rows as $row) {
                if ($row['media']) $obsolete->forget($row['media']->id);
            }
            $reels = $rows->firstWhere('entry.id', $manifest['reels_id']);
            $ad->update($values + ['creative_manifest' => $manifest, 'reels_media_id' => $reels['media']?->id ?? null]);
            $this->discardMedia($obsolete);
            return;
        }

        $this->assertReady($ad, $editor, $manifest, $values['placement_flags'],
            $values['source_type'] === 'creative' && empty($values['promoted_product_id']));
        $items = [];
        $reels = null;
        foreach ($rows as $row) {
            $entry = $row['entry'];
            $upload = $row['replacement'] ?? $row['upload'];
            $media = $upload ? $ad->media()->create($upload->items->first()->output) : $row['media'];
            $obsolete->forget($media->id);
            if ($entry['id'] === $manifest['reels_id']) $reels = $media;
            $items[] = ['id' => $entry['id'], 'media_id' => $media->id, 'reels_only' => $entry['reels_only']];
            if ($upload) $upload->update(['status' => 'published', 'published_at' => now()]);
        }
        foreach ($uploads as $upload) {
            if ($upload->status !== 'published') $upload->update(['status' => 'cancelled']);
            CleanupPublication::dispatch($upload->id)->afterCommit();
        }
        $ad->update(array_replace($values, [
            'creative_manifest' => ['items' => $items, 'reels_id' => $manifest['reels_id']],
            'creative_upload_id' => null, 'creative_upload_ids' => null, 'creative_submitted_at' => null,
            'reels_media_id' => $reels?->id,
            'status' => $revision ? AdStatus::DRAFT : ($values['status'] ?? $ad->status),
        ]));
        $this->discardMedia($obsolete);
    }

    private function discardMedia(Collection $mediaItems): void
    {
        foreach ($mediaItems as $media) {
            $media->deleteQuietly();
            DB::afterCommit(function () use ($media) {
                try {
                    (new DeleteMediaAction($media))->execute();
                } catch (\Throwable $error) {
                    report($error);
                }
            });
        }
    }
}
