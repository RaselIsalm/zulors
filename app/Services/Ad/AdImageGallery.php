<?php

namespace App\Services\Ad;

use App\Models\Media;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

class AdImageGallery
{
    public static function images(Collection $media): Collection
    {
        return $media->filter(fn (Media $item) => $item->type->isImage() && $item->status->isProcessed())
            ->sortBy('id')->values();
    }

    public static function presentation(Collection $media): array
    {
        return self::images($media)->map(fn (Media $item) => [
            'id' => $item->id,
            'source_url' => $item->source_url,
            'metadata' => Arr::only($item->metadata ?? [], ['dimensions', 'display_dimensions', 'aspect_ratio']),
        ])->all();
    }
}
