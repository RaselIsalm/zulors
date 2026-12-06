<?php

namespace App\Services\Ad;

use App\Enums\Ad\AdStatus;
use App\Jobs\Media\CleanupPublication;
use App\Models\Ad;
use App\Models\MediaPublication;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class AdCreativeTransfer
{
    public static function imageLimit(): int
    {
        return min((int) config('media.publications.image_max_bytes'), 1024 * (int) config('post.validation.image.max'));
    }

    public function current(Ad $ad, bool $lock = false): ?MediaPublication
    {
        return MediaPublication::whereKey($this->uploadIds($ad)[0] ?? null)->where('user_id', $ad->user_id)
            ->where('kind', 'ad_creative')->when($lock, fn ($query) => $query->lockForUpdate())
            ->with('items')->first();
    }

    /** @return array<int, string> */
    public function uploadIds(Ad $ad): array
    {
        $ids = array_values(array_filter($ad->creative_upload_ids ?: []));
        if ($ad->creative_upload_id && ! in_array($ad->creative_upload_id, $ids, true)) {
            array_unshift($ids, $ad->creative_upload_id);
        }

        return array_values(array_unique($ids));
    }

    public function currentMany(Ad $ad, bool $lock = false)
    {
        $ids = $this->uploadIds($ad);
        if (! $ids) return collect();

        return MediaPublication::whereIn('id', $ids)->where('user_id', $ad->user_id)
            ->where('kind', 'ad_creative')->when($lock, fn ($query) => $query->lockForUpdate())
            ->with('items')->get()->sortBy(fn ($upload) => array_search($upload->id, $ids, true))->values();
    }

    public function staged(string $editor, mixed $clientUid): ?MediaPublication
    {
        if (! is_string($clientUid) || ! Str::isUuid($clientUid)) return null;

        return $this->editorUploads($editor)->where('client_uid', $clientUid)->with('items')->first();
    }

    public function selected(Ad $ad, string $editor, ?string $id, bool $lock = false): ?MediaPublication
    {
        if (! $id) return null;
        if (in_array($id, $this->uploadIds($ad), true)) {
            return $this->attached($ad, $id, $lock);
        }

        return $this->editorUploads($editor)->whereKey($id)->whereNull('payload->ad_id')
            ->when($lock, fn ($query) => $query->lockForUpdate())->with('items')->first();
    }

    public function attached(Ad $ad, string $id, bool $lock = false): ?MediaPublication
    {
        if (! in_array($id, $this->uploadIds($ad), true)) return null;

        return MediaPublication::whereKey($id)->where('user_id', $ad->user_id)->where('kind', 'ad_creative')
            ->when($lock, fn ($query) => $query->lockForUpdate())->with('items')->first();
    }

    public function selectedMany(Ad $ad, string $editor, array $ids, bool $lock = false)
    {
        if (! $ids) return collect();
        $attached = $this->uploadIds($ad);
        $uploads = MediaPublication::where('user_id', $ad->user_id)->where('kind', 'ad_creative')->whereNull('campaign_media_batch_id')->whereIn('id', $ids)
            ->where(function ($query) use ($attached, $editor) {
                $query->whereIn('id', $attached);
                if ($editor !== '') {
                    $query->orWhere(fn ($staged) => $staged->where('payload->editor', $editor)->whereNull('payload->ad_id'));
                }
            })->when($lock, fn ($query) => $query->lockForUpdate())->with('items')->get()->keyBy('id');

        return collect($ids)->map(fn ($id) => $uploads->get($id))->filter()->values();
    }

    private function editorUploads(string $editor)
    {
        return MediaPublication::where('user_id', me()->id)->where('kind', 'ad_creative')
            ->whereNull('campaign_media_batch_id')->where('payload->editor', $editor);
    }

    /** Called under the campaign row lock as part of an explicit save or submission. */
    public function attach(Ad $ad, string $editor, ?string $id): void
    {
        $this->attachMany($ad, $editor, $id ? [$id] : []);
    }

    public function attachMany(Ad $ad, string $editor, array $ids): void
    {
        $ids = array_values(array_unique(array_filter($ids)));
        $currentIds = $this->uploadIds($ad);
        if ($ids === $currentIds) return;

        $uploads = $this->selectedMany($ad, $editor, $ids, lock: true);
        if (count($uploads) !== count($ids) || $uploads->contains(fn ($upload) => $upload->terminal()
            && ! in_array($upload->id, $currentIds, true))) {
            throw ValidationException::withMessages(['creative' => __('business/ads.builder.creative_changed')]);
        }

        foreach ($this->currentMany($ad, lock: true) as $old) {
            if (! in_array($old->id, $ids, true) && ! $old->terminal()) {
                $old->update(['status' => 'cancelled']);
                CleanupPublication::dispatch($old->id)->afterCommit();
            }
        }
        foreach ($uploads as $upload) {
            $upload->update(['payload' => $upload->payload + ['ad_id' => $ad->id], 'expires_at' => now()->addDays(30)]);
        }
        $ad->update(['creative_upload_id' => $ids[0] ?? null, 'creative_upload_ids' => $ids ?: null]);
    }

    public function cancel(Ad $ad): void
    {
        foreach ($this->currentMany($ad, lock: true) as $upload) {
            if (! $upload->terminal()) {
                $upload->update(['status' => 'cancelled']);
                CleanupPublication::dispatch($upload->id)->afterCommit();
            }
        }
        $ad->update(['creative_upload_id' => null, 'creative_upload_ids' => null, 'creative_submitted_at' => null]);
    }

    /** The caller holds the ad row lock and has verified the current upload. */
    public function submitReady(Ad $ad, MediaPublication $upload, bool $publish = true): void
    {
        $asset = $upload->items->first()?->output;
        if (! $asset) {
            throw ValidationException::withMessages(['creative' => __('Wait for the creative to finish processing.')]);
        }
        $obsolete = $ad->media()->where('id', '!=', $ad->reels_media_id ?: 0)->get();
        $ad->media()->create($asset);
        $ad->update([
            'status' => $publish ? AdStatus::PUBLISHED : AdStatus::DRAFT,
            'creative_upload_id' => null,
            'creative_upload_ids' => null,
            'creative_submitted_at' => null,
        ]);
        $upload->update(['status' => 'published', 'published_at' => now()]);
        foreach ($obsolete as $media) {
            $media->deleteQuietly();
            \Illuminate\Support\Facades\DB::afterCommit(function () use ($media) {
                try {
                    (new \App\Actions\Media\DeleteMediaAction($media))->execute();
                } catch (\Throwable $error) {
                    report($error);
                }
            });
        }
        CleanupPublication::dispatch($upload->id)->afterCommit();
    }

    public function status(Ad $ad): array
    {
        $uploads = $this->currentMany($ad);
        $state = $this->uploadStatus($uploads->first(), $ad);
        $state['ids'] = $uploads->pluck('id')->values()->all();
        $state['uploads'] = $uploads->map(fn ($upload) => $this->uploadStatus($upload, $ad))->values()->all();
        return $state;
    }

    public function uploadStatus(?MediaPublication $upload, ?Ad $ad = null): array
    {
        $item = $upload?->items->first();

        $ready = CampaignCreativeList::readyMedia($upload);
        return [
            'id' => $upload?->id, 'client_uid' => $upload?->client_uid, 'item_id' => $item?->id, 'size' => $item?->size,
            'name' => $item?->name, 'type' => $item?->type, 'status' => $upload?->status,
            'file_identity' => data_get($item?->metadata, 'file_identity'),
            'error' => $upload?->error,
            'progress' => $item?->progress ?? 0,
            'asset' => $ready ? CampaignCreativeList::presentation($ready) : null,
            'submitted' => $ad?->creative_submitted_at !== null,
            'published' => $ad?->status === AdStatus::PUBLISHED || $upload?->status === 'published',
        ];
    }
}
