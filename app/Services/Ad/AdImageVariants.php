<?php

namespace App\Services\Ad;

use App\Services\Filesystem\Upload\ImageUploadService;
use Illuminate\Support\Facades\Storage;

final class AdImageVariants
{
    public function create(string $path, string $disk, string $namespace, int $width): array
    {
        $variants = [];
        try {
            foreach ([128, 480, 960] as $target) {
                if ($target >= $width) continue;
                $image = app(ImageUploadService::class)->load($path)->scaleDownToFit($target, 1920);
                $dimensions = $image->dimensions();
                $output = $image->setStorageDisk($disk)->setNamespace($namespace)->compress()->upload();
                $variants[] = ['disk' => $disk, 'path' => $output['image_path']] + $dimensions;
            }
        } catch (\Throwable $error) {
            foreach ($variants as $variant) Storage::disk($variant['disk'])->delete($variant['path']);
            throw $error;
        }
        return $variants;
    }

    public static function srcset(array $metadata, ?string $sourceUrl = null): string
    {
        $variants = collect($metadata['responsive_images'] ?? [])->filter(fn ($item) => !empty($item['disk']) && !empty($item['path']) && ($item['width'] ?? 0) > 0)
            ->map(fn ($item) => Storage::disk($item['disk'])->url($item['path']).' '.(int) $item['width'].'w')->all();
        if ($sourceUrl && data_get($metadata, 'dimensions.width')) $variants[] = $sourceUrl.' '.(int) data_get($metadata, 'dimensions.width').'w';
        return implode(', ', $variants);
    }
}
