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
        return MediaPublication::whereKey($ad->creative_upload_id)->where('user_id', $ad->user_id)
            ->where('kind', 'ad_creative')->when($lock, fn ($query) => $query->lockForUpdate())
            ->with('items')->first();
    }

    public function staged(string $editor, mixed $clientUid): ?MediaPublication
    {
        if (! is_string($clientUid) || ! Str::isUuid($clientUid)) return null;

        return $this->editorUploads($editor)->where('client_uid', $clientUid)->with('items')->first();
    }

    public function selected(Ad $ad, string $editor, ?string $id, bool $lock = false): ?MediaPublication
    {
        if (! $id) return null;
        if ($id === $ad->creative_upload_id) return $this->current($ad, $lock);

        return $this->editorUploads($editor)->whereKey($id)->whereNull('payload->ad_id')
            ->when($lock, fn ($query) => $query->lockForUpdate())->with('items')->first();
    }

    private function editorUploads(string $editor)
    {
        return MediaPublication::where('user_id', me()->id)->where('kind', 'ad_creative')->where('payload->editor', $editor);
    }

    /** Called under the campaign row lock as part of an explicit save or submission. */
    public function attach(Ad $ad, string $editor, ?string $id): void
    {
        if ($id === $ad->creative_upload_id) return;

        $upload = $this->selected($ad, $editor, $id, lock: true);
        if ($id && (! $upload || ! in_array($upload->status, ['uploading', 'processing', 'ready'], true))) {
            throw ValidationException::withMessages(['creative' => __('business/ads.builder.creative_changed')]);
        }

        $this->cancel($ad);
        if ($upload) {
            $upload->update(['payload' => $upload->payload + ['ad_id' => $ad->id], 'expires_at' => now()->addDays(30)]);
            $ad->update(['creative_upload_id' => $upload->id]);
        }
    }

    public function cancel(Ad $ad): void
    {
        $upload = $this->current($ad, lock: true);
        if ($upload && ! $upload->terminal()) {
            $upload->update(['status' => 'cancelled']);
            CleanupPublication::dispatch($upload->id)->afterCommit();
        }
        $ad->update(['creative_upload_id' => null, 'creative_submitted_at' => null]);
    }

    /** The caller holds the ad row lock and has verified the current upload. */
    public function submitReady(Ad $ad, MediaPublication $upload, bool $publish = true): void
    {
        $asset = $upload->items->first()->output;
        $obsolete = $ad->media()->where('id', '!=', $ad->reels_media_id ?: 0)->get();
        $ad->media()->create($asset);
        $ad->update([
            'status' => $publish ? AdStatus::PUBLISHED : AdStatus::DRAFT,
            'creative_upload_id' => null,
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
        return $this->uploadStatus($this->current($ad), $ad);
    }

    public function uploadStatus(?MediaPublication $upload, ?Ad $ad = null): array
    {
        $item = $upload?->items->first();

        return [
            'id' => $upload?->id, 'client_uid' => $upload?->client_uid, 'item_id' => $item?->id, 'size' => $item?->size,
            'name' => $item?->name, 'type' => $item?->type, 'status' => $upload?->status,
            'file_identity' => data_get($item?->metadata, 'file_identity'),
            'error' => $upload?->error,
            'submitted' => $ad?->creative_submitted_at !== null,
            'published' => $ad?->status === AdStatus::PUBLISHED || $upload?->status === 'published',
        ];
    }
}
