<?php

namespace App\Services\Marketplace;

use App\Constants\Filesystem;
use App\Enums\Media\MediaStatus;
use App\Enums\Media\MediaType;
use App\Enums\Product\ProductStatus;
use App\Jobs\Media\CleanupMarketplaceImage;
use App\Models\MarketplaceImageEditor;
use App\Models\MarketplaceImageItem;
use App\Models\Product;
use App\Services\Filesystem\RoundRobin\RoundRobinService;
use App\Services\Filesystem\Upload\ImageUploadService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class MarketplaceImageService
{
    public function open(Product $product): MarketplaceImageEditor
    {
        return DB::transaction(function () use ($product) {
            $product = Product::query()->lockForUpdate()->findOrFail($product->id);
            $media = $product->media()->orderBy('order')->orderBy('id')->get();
            $editor = MarketplaceImageEditor::query()->where('product_id', $product->id)
                ->where('user_id', $product->user_id)->where('state', 'open')->first();
            if ($editor && $editor->baseline === $media->pluck('id')->all()) {
                $editor->touch();
                return $editor;
            }
            if ($editor) {
                $this->discard($editor);
            }
            $editor = MarketplaceImageEditor::create([
                'token' => Str::uuid()->toString(), 'product_id' => $product->id,
                'user_id' => $product->user_id, 'state' => 'open', 'baseline' => $media->pluck('id')->all(),
            ]);
            foreach ($media as $position => $image) {
                $editor->items()->create([
                    'key' => 'media-'.$image->id, 'media_id' => $image->id,
                    'state' => 'ready', 'position' => $position,
                ]);
            }
            return $editor;
        });
    }

    public function editor(Product $product, string $token): MarketplaceImageEditor
    {
        return MarketplaceImageEditor::query()->where('product_id', $product->id)
            ->where('user_id', $product->user_id)->where('token', $token)->firstOrFail();
    }

    public function snapshot(MarketplaceImageEditor $editor, Product $product): array
    {
        $media = $product->media()->get()->keyBy('id');
        return [
            'token' => $editor->token, 'state' => $editor->state,
            'items' => $editor->items()->where('state', '!=', 'removed')->orderBy('position')->orderBy('id')->get()
                ->map(function ($item) use ($media) {
                    $original = $media->get($item->media_id);
                    return $this->describe($item, $original?->source_url);
                })->values()->all(),
        ];
    }

    public function describe(MarketplaceImageItem $item, ?string $existingUrl = null): array
    {
        return [
            'key' => $item->key, 'state' => $item->state, 'position' => $item->position,
            'url' => $existingUrl ?? ($item->state === 'ready' && $item->asset
                ? storage_url($item->asset['source_path'], $item->asset['disk']) : null),
        ];
    }

    public function upload(MarketplaceImageEditor $editor, string $key, UploadedFile $file, int $position): MarketplaceImageItem
    {
        $attempt = Str::uuid()->toString();
        $item = DB::transaction(function () use ($editor, $key, $position, $attempt) {
            $locked = MarketplaceImageEditor::query()->lockForUpdate()->findOrFail($editor->id);
            abort_unless($locked->state === 'open', 409, 'This image editor has closed.');
            $item = $locked->items()->firstOrNew(['key' => $key]);
            if (in_array($item->state, ['ready', 'removed'], true)
                || ($item->state === 'processing' && $item->updated_at->gt(now()->subMinutes(15)))) {
                return $item;
            }
            $this->cleanupStaged($item);
            $item->fill([
                'position' => $item->exists ? $item->position : $position,
                'state' => 'processing', 'attempt' => $attempt,
                'disk' => app(RoundRobinService::class)->getNextDisk(),
                'prefix' => Filesystem::mediaNamespace('products/images').'/'.$locked->token.'/'.$key.'/'.$attempt,
                'asset' => null,
            ])->save();
            $locked->touch();
            return $item;
        });
        if ($item->attempt !== $attempt || $item->state !== 'processing') {
            return $item;
        }

        try {
            $output = app(ImageUploadService::class)->load($file->getRealPath())
                ->setNamespace($item->prefix)->setStorageDisk($item->disk)
                ->watermark()->crop(config('marketplace.product.image_width'), config('marketplace.product.image_height'))
                ->compress()->upload();
            $asset = [
                'source_path' => $output['image_path'], 'disk' => $output['disk'],
                'size' => $output['image_size'], 'extension' => $output['image_extension'] ?? pathinfo($output['image_path'], PATHINFO_EXTENSION),
                'mime' => $output['image_mime'] ?? 'image/webp',
                'type' => MediaType::IMAGE->value, 'status' => MediaStatus::PROCESSED->value, 'metadata' => [],
            ];
            return DB::transaction(function () use ($editor, $item, $attempt, $asset) {
                $locked = MarketplaceImageEditor::query()->lockForUpdate()->findOrFail($editor->id);
                $current = $locked->items()->findOrFail($item->id);
                if ($locked->state !== 'open' || $current->state !== 'processing' || $current->attempt !== $attempt) {
                    $this->cleanupStaged($item);
                    return $current;
                }
                $current->update(['state' => 'ready', 'asset' => $asset]);
                $locked->touch();
                return $current;
            });
        } catch (Throwable $error) {
            DB::transaction(function () use ($editor, $item, $attempt) {
                MarketplaceImageEditor::query()->lockForUpdate()->findOrFail($editor->id);
                MarketplaceImageItem::query()->whereKey($item->id)->where('attempt', $attempt)
                    ->where('state', 'processing')->update(['state' => 'failed']);
                $this->cleanupStaged($item);
            });
            report($error);
            throw ValidationException::withMessages(['image' => __('business/market.validation.image.upload_failed')]);
        }
    }

    public function remove(MarketplaceImageEditor $editor, string $key): void
    {
        DB::transaction(function () use ($editor, $key) {
            $locked = MarketplaceImageEditor::query()->lockForUpdate()->findOrFail($editor->id);
            abort_unless($locked->state === 'open', 409, 'This image editor has closed.');
            $item = $locked->items()->firstOrNew(['key' => $key]);
            if ($item->state === 'removed') {
                return;
            }
            if (! $item->exists && ! Str::isUuid($key)) {
                abort(404);
            }
            $this->cleanupStaged($item);
            $item->state = 'removed';
            $item->save();
            $locked->touch();
        });
    }

    public function commit(Product $product, string $token, array $keys, array $attributes, bool $create): void
    {
        DB::transaction(function () use ($product, $token, $keys, $attributes, $create) {
            $product = Product::query()->lockForUpdate()->findOrFail($product->id);
            $editor = MarketplaceImageEditor::query()->where('product_id', $product->id)
                ->where('user_id', $product->user_id)->where('token', $token)->lockForUpdate()->firstOrFail();
            $media = $product->media()->orderBy('order')->orderBy('id')->get();
            if ($editor->state !== 'open' || ($create && $product->status !== ProductStatus::DRAFT)
                || $media->pluck('id')->all() !== $editor->baseline) {
                throw ValidationException::withMessages(['images' => __('This product changed in another editor. Reload it and try again.')]);
            }
            $items = $editor->items()->where('state', '!=', 'removed')->get()->keyBy('key');
            if (! $keys || count($keys) !== count(array_unique($keys)) || $items->count() !== count($keys)
                || $items->contains(fn ($item) => $item->state !== 'ready') || array_diff($keys, $items->keys()->all())) {
                throw ValidationException::withMessages(['images' => __('Wait for all photos to upload, or remove failed photos before saving.')]);
            }
            $kept = [];
            foreach ($keys as $position => $key) {
                $item = $items->get($key);
                if ($item->media_id) {
                    $product->media()->whereKey($item->media_id)->update(['order' => $position]);
                    $kept[] = $item->media_id;
                } else {
                    $product->media()->create($item->asset + ['order' => $position]);
                }
            }
            foreach ($media as $image) {
                if (in_array($image->id, $kept)) {
                    continue;
                }
                $image->delete();
                $assets = [[$image->disk, $image->source_path], [$image->thumbnail_disk, $image->thumbnail_path]];
                foreach (data_get($image->metadata, 'responsive_images', []) as $variant) {
                    $assets[] = [$variant['disk'] ?? null, $variant['path'] ?? null];
                }
                foreach ($assets as [$disk, $path]) {
                    if ($disk && $path && $disk !== Filesystem::EXTERNAL_DISK_NAME) {
                        CleanupMarketplaceImage::dispatch($disk, $path)->afterCommit();
                    }
                }
            }
            $product->update($attributes);
            $editor->update(['state' => 'saved']);
        });
    }

    public function discard(MarketplaceImageEditor $editor, bool $expiredOnly = false): void
    {
        DB::transaction(function () use ($editor, $expiredOnly) {
            $locked = MarketplaceImageEditor::query()->lockForUpdate()->findOrFail($editor->id);
            if ($locked->state !== 'open' || ($expiredOnly && $locked->updated_at->gt(now()->subDays(30)))) {
                return;
            }
            $locked->update(['state' => 'cancelled']);
            foreach ($locked->items()->whereNull('media_id')->get() as $item) {
                $this->cleanupStaged($item);
                $item->update(['state' => 'removed']);
            }
        });
    }

    public function expire(): void
    {
        MarketplaceImageEditor::query()->where('state', 'open')->where('updated_at', '<', now()->subDays(30))
            ->eachById(fn ($editor) => $this->discard($editor, true));
        MarketplaceImageEditor::query()->whereIn('state', ['saved', 'cancelled'])->where('updated_at', '<', now()->subDays(7))->delete();
    }

    private function cleanupStaged(MarketplaceImageItem $item): void
    {
        if (! $item->media_id && $item->disk && $item->prefix) {
            CleanupMarketplaceImage::dispatch($item->disk, $item->prefix, true)->afterCommit();
        }
    }
}
