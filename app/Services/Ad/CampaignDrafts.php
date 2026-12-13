<?php

namespace App\Services\Ad;

use App\Actions\Media\DeleteMediaAction;
use App\Enums\Ad\AdStatus;
use App\Models\Ad;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class CampaignDrafts
{
    public const SETTINGS = [
        'source_type', 'source_post_id', 'objective', 'placement_flags', 'cta_type',
        'destination_type', 'frequency_cap', 'target_category', 'type', 'title',
        'headline', 'primary_text', 'content', 'cta_text', 'cta_message', 'message_greeting',
        'total_budget', 'price_per_view', 'price_per_click', 'target_topics', 'target_url', 'media_presentation',
        'daily_budget', 'duration_days', 'billing_policy_version', 'country_code', 'renew_once',
        'promoted_product_id', 'promoted_media_id',
        'delivery_schedule', 'utm_parameters', 'campaign_audience',
    ];

    public function duplicate(int $ownerId, int $sourceId, string $token, ?array $draftValues = null, array $assets = [], bool $removeMain = false, bool $removeReels = false, ?string $editor = null, ?string $stagedUpload = null, ?array $manifest = null): Ad
    {
        $files = [];
        try {
            return DB::transaction(function () use ($ownerId, $sourceId, $token, $draftValues, $assets, $removeMain, $removeReels, $editor, $stagedUpload, $manifest, &$files) {
                $owner = User::query()->lockForUpdate()->findOrFail($ownerId);
                $source = $owner->advertising()->campaigns()->whereNull('draft_deleted_at')->lockForUpdate()->findOrFail($sourceId);
                $existing = $owner->advertising()->where('creation_token', $token)->first();
                if ($existing) {
                    return $existing;
                }

                $defaults = $source->only(self::SETTINGS) + [
                    'status' => AdStatus::DRAFT,
                    'campaign_name' => Str::limit($source->campaign_label, 113, '').' — Copy',
                    'creation_token' => $token,
                    'last_edited_at' => now(),
                    'duplicated_from_id' => $source->id,
                ];
                $copy = $owner->advertising()->create(array_replace($defaults, $draftValues ?? []));

                if ($draftValues === null && $source->builder_payload && $source->status === AdStatus::DRAFT) {
                    $payload = $source->builder_payload;
                    unset($payload['last_mutation'], $payload['submission_receipt']);
                    $payload['form']['start_at'] = null;
                    $payload['form']['end_at'] = null;
                    $copy->update(['builder_payload' => $payload]);
                }

                if (($manifest ?? $source->creative_manifest) !== null) {
                    $this->copyCreativeList($source, $copy, $editor, $manifest ?? $source->creative_manifest, $files);

                    return $copy;
                }

                $transfer = app(AdCreativeTransfer::class);
                if ($editor && $stagedUpload) $transfer->attach($copy, $editor, $stagedUpload);
                $sourceUpload = $stagedUpload ? null : $transfer->current($source, lock: true);
                $readyAsset = $sourceUpload?->status === 'ready' ? $sourceUpload->items->first()?->output : null;
                $creative = data_get($copy->builder_payload, 'form.source_type', $copy->source_type) === 'creative';
                $type = data_get($copy->builder_payload, 'form.media_type', $copy->type);
                $copiedMain = (bool) $stagedUpload;
                if (isset($assets['main'])) {
                    $copy->media()->create($assets['main']);
                    $copiedMain = true;
                } elseif (! $removeMain && $readyAsset && $creative && $type === $readyAsset['type']) {
                    $copy->media()->create($this->copyAsset($readyAsset, $files));
                    $copiedMain = true;
                }
                if (isset($assets['reels'])) $copy->update(['reels_media_id' => $copy->media()->create($assets['reels'])->id]);

                foreach ($source->media as $media) {
                    $isReels = (int) $source->reels_media_id === $media->id;
                    if (! $media->status->isProcessed() || ($isReels && ($removeReels || isset($assets['reels'])))
                        || (! $isReels && ($removeMain || $copiedMain || ($draftValues !== null && (! $creative || $media->type->value !== $type))))) {
                        continue;
                    }

                    $asset = $media->replicate(['mediaable_id', 'mediaable_type'])->getAttributes();
                    $asset['metadata'] = $media->metadata;
                    $newMedia = $copy->media()->create($this->copyAsset($asset, $files));
                    if ($isReels) {
                        $copy->update(['reels_media_id' => $newMedia->id]);
                    }
                }

                return $copy;
            });
        } catch (Throwable $error) {
            foreach ($files as [$disk, $path]) {
                try {
                    Storage::disk($disk)->delete($path);
                } catch (Throwable $cleanupError) {
                    report($cleanupError);
                }
            }
            throw $error;
        }
    }

    private function copyCreativeList(Ad $source, Ad $copy, ?string $editor, array $manifest, array &$files): void
    {
        $creatives = app(CampaignCreativeList::class);
        $manifest = $creatives->validate($manifest);
        $items = $staged = [];
        $reelsId = null;
        foreach ($creatives->read($source, $editor, $manifest, lock: true) as $row) {
            $entry = $row['entry'];
            if ($source->reviewed_post_snapshot && ! $entry['reels_only']) continue;
            $id = (string) Str::uuid();
            $upload = $row['replacement'] ?? $row['upload'];
            $media = CampaignCreativeList::readyMedia($upload) ?? $row['media'];
            if ($row['library'] && ! $upload) {
                $items[] = ['id' => $id, 'library_id' => $entry['library_id'], 'reels_only' => $entry['reels_only']];
            } elseif ($media) {
                $asset = $media->replicate(['mediaable_id', 'mediaable_type'])->getAttributes();
                $asset['metadata'] = $media->metadata;
                $mediaId = $copy->media()->create($this->copyAsset($asset, $files))->id;
                $items[] = ['id' => $id, 'media_id' => $mediaId, 'reels_only' => $entry['reels_only']];
            } elseif ($editor && $upload && ! $upload->terminal() && ! data_get($upload->payload, 'ad_id')) {
                $staged[] = $upload->id;
                $items[] = ['id' => $id, 'upload_id' => $upload->id, 'reels_only' => $entry['reels_only']];
            } else {
                continue;
            }
            if (isset($entry['placements'])) $items[array_key_last($items)]['placements'] = $entry['placements'];
            if ($manifest['reels_id'] === $entry['id']) $reelsId = $id;
        }
        if ($staged) app(AdCreativeTransfer::class)->attachMany($copy, $editor, $staged);
        $copy->update(['creative_manifest' => ['items' => $items, 'reels_id' => $reelsId]]);
    }

    public function delete(int $ownerId, int $adId, bool $expiredOnly = false): void
    {
        DB::transaction(function () use ($ownerId, $adId, $expiredOnly) {
            $query = Ad::query()->where('user_id', $ownerId)->where('status', AdStatus::DRAFT)->lockForUpdate();
            $ad = $expiredOnly
                ? $query->where('draft_deleted_at', '<=', now()->subDays(7))->find($adId)
                : $query->findOrFail($adId);
            if (! $ad) return;
            app(AdCreativeTransfer::class)->cancel($ad);

            foreach ($ad->media as $media) {
                $media->deleteQuietly();
                DB::afterCommit(fn () => (new DeleteMediaAction($media))->execute());
            }
            $ad->delete();
        });
    }

    public function copyAsset(array $asset, array &$files): array
    {
        if ($asset['disk'] === \App\Constants\Filesystem::EXTERNAL_DISK_NAME) return $asset;

        $metadata = $asset['metadata'] ?? [];
        if (data_get($metadata, 'stream.uid')) return $asset;
        $prefix = 'uploads/ad-copies/'.Str::uuid().'/';
        $asset['source_path'] = $this->copyFile($asset['disk'], $asset['source_path'], $prefix.'source-', $files);

        if (! empty($asset['thumbnail_path'])) {
            $asset['thumbnail_path'] = $this->copyFile($asset['thumbnail_disk'], $asset['thumbnail_path'], $prefix.'thumbnail-', $files);
        }

        foreach ($metadata['responsive_images'] ?? [] as $variant => $image) {
            $metadata['responsive_images'][$variant]['path'] = $this->copyFile($image['disk'], $image['path'], $prefix.'variant-'.$variant.'-', $files);
        }

        $asset['metadata'] = $metadata;

        return $asset;
    }

    private function copyFile(string $disk, string $source, string $prefix, array &$files): string
    {
        $path = $prefix.basename($source);
        $files[] = [$disk, $path];
        if (! Storage::disk($disk)->copy($source, $path)) {
            throw new RuntimeException('Could not copy campaign media.');
        }

        return $path;
    }
}
