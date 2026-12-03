<?php

namespace App\Jobs\Media;

use App\Models\Media;
use App\Services\Filesystem\Upload\ImageUploadService;
use App\Services\Filesystem\Upload\VideoUploadService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;

final class BackfillAdMediaDimensions implements ShouldQueue
{
    use Queueable;
    public int $tries = 2;
    public int $timeout = 300;

    public function __construct(public int $mediaId)
    {
        $this->onConnection(config('media.queue_connection'));
        $this->onQueue(config('media.queues.video_high'));
    }

    public function handle(): void
    {
        $media = Media::find($this->mediaId);
        if (!$media || !$media->status->isProcessed() || data_get($media->metadata, 'dimensions.width') > 0) return;
        if (!in_array($media->type->value, ['image', 'video'], true)) return;
        $path = tempnam(sys_get_temp_dir(), 'ad-metadata-');
        try {
            $stream = Storage::disk($media->disk)->readStream($media->source_path);
            if (!is_resource($stream)) return;
            $output = fopen($path, 'wb');
            try { stream_copy_to_stream($stream, $output); }
            finally { fclose($stream); fclose($output); }
            $dimensions = $media->type->isVideo()
                ? app(VideoUploadService::class)->getVideoDimensions($path)
                : app(ImageUploadService::class)->load($path)->dimensions();
            if ($dimensions['width'] <= 0 || $dimensions['height'] <= 0) return;
            \Illuminate\Support\Facades\DB::transaction(function () use ($media, $dimensions) {
                $current = Media::whereKey($media->id)->lockForUpdate()->first();
                if (!$current || $current->source_path !== $media->source_path || data_get($current->metadata, 'dimensions.width') > 0) return;
                $current->update(['metadata' => array_merge($current->metadata ?? [], [
                    'dimensions' => $dimensions, 'display_dimensions' => $dimensions,
                    'aspect_ratio' => $dimensions['width'] / $dimensions['height'],
                    'is_portrait' => $dimensions['width'] < $dimensions['height'],
                ])]);
            });
        } finally { if (is_file($path)) unlink($path); }
    }
}
