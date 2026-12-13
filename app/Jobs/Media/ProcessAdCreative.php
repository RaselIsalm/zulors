<?php

namespace App\Jobs\Media;

use Alchemy\BinaryDriver\Exception\ExecutionFailureException;
use App\Enums\Ad\AdStatus;
use App\Enums\Media\MediaStatus;
use App\Models\Ad;
use App\Models\MediaPublication;
use App\Models\MediaPublicationItem;
use App\Services\Ad\AdCreativeTransfer;
use App\Services\Filesystem\Upload\ImageUploadService;
use App\Services\Filesystem\Upload\VideoThumbnailService;
use App\Services\Filesystem\Upload\VideoUploadService;
use App\Services\Media\Cloudflare\R2DirectUploadService;
use App\Services\Media\Publication\MediaEncodingProfile;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class ProcessAdCreative implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;
    public int $timeout = 1800;
    public array $backoff = [20, 120];

    public function __construct(public string $uploadId, public int $generation, bool $library = false, string $type = 'video')
    {
        $this->onConnection(config('media.queue_connection'));
        $this->onQueue(config(match (true) {
            $library => 'media.queues.campaign_library',
            $type === 'image' => 'media.queues.image',
            default => 'media.queues.campaign_creative',
        }));
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping('ad-creative:'.$this->uploadId))->dontRelease()->expireAfter(1900)];
    }

    public function handle(AdCreativeTransfer $transfer, R2DirectUploadService $r2): void
    {
        $upload = MediaPublication::with('items')->where('kind', 'ad_creative')->find($this->uploadId);
        $item = $upload?->items->first();
        if ($upload?->status !== 'processing' || $item?->generation !== $this->generation) return;
        $item->update(['status' => 'processing', 'dispatched_at' => now()]);

        $folder = 'tmp/ad-creatives/'.Str::uuid();
        $local = Storage::disk('local');
        $local->makeDirectory($folder);
        $input = $folder.'/input';
        $prefix = "uploads/publications/{$upload->id}/{$item->id}/{$this->generation}";
        $disk = $r2->finalDisk();
        $attached = false;

        try {
            $storage = Storage::disk($item->upload['disk']);
            $stream = $storage->readStream($item->upload['path']);
            if (! is_resource($stream)) throw new RuntimeException('Unable to read the uploaded ad creative.');
            try {
                if (! $local->writeStream($input, $stream) || $local->size($input) !== $item->size) {
                    throw new RuntimeException('Incomplete ad creative source.');
                }
            } finally {
                if (is_resource($stream)) fclose($stream);
            }
            $asset = $item->type === 'video'
                ? $this->video($input, $folder, $prefix, $disk, $upload->profile)
                : $this->image($input, $prefix, $disk);

            do {
                $adId = data_get($upload->fresh()?->payload, 'ad_id');
                $attached = DB::transaction(function () use ($upload, $item, $asset, $transfer, $adId) {
                    $ad = $adId ? Ad::query()->lockForUpdate()->find($adId) : null;
                    $current = MediaPublication::query()->lockForUpdate()->find($upload->id);
                    $currentItem = $current?->items()->first();
                    if ($current?->status !== 'processing' || $currentItem?->generation !== $this->generation) return false;

                    // Attachment can happen while encoding. Reacquire the campaign lock first.
                    if (data_get($current->payload, 'ad_id') !== $adId) return null;
                    if ($adId ? ($ad?->status !== AdStatus::DRAFT || ! in_array($upload->id, $transfer->uploadIds($ad), true))
                        : ! data_get($current->payload, 'editor')) return false;

                    $currentItem->update(['output' => $asset + ['type' => $item->type, 'status' => MediaStatus::PROCESSED->value],
                        'status' => 'processed', 'progress' => 100]);
                    if ($current->campaign_media_batch_id) {
                        $media = $current->campaignMediaBatch->media()->createQuietly($currentItem->output);
                        $current->update(['status' => 'published', 'error' => null,
                            'campaign_library_media_id' => $media->id, 'published_at' => now()]);
                        CleanupPublication::dispatch($current->id)->afterCommit();

                        return true;
                    }
                    $current->update(['status' => 'ready', 'error' => null, 'expires_at' => $ad ? now()->addDays(30) : now()->addDay()]);
                    if ($ad?->creative_submitted_at && $ad->source_type === 'creative' && $ad->type === $item->type) {
                        $transfer->submitReady($ad, $current);
                    } else {
                        CleanupPublication::dispatch($current->id)->afterCommit();
                    }

                    return true;
                }, 3);
            } while ($attached === null);
        } catch (\InvalidArgumentException $error) {
            $this->markFailed($error->getMessage());
        } finally {
            $local->deleteDirectory($folder);
            if (! $attached) {
                $storedPath = (string) data_get($item->fresh()?->output, 'source_path');
                if (! str_starts_with($storedPath, $prefix.'/')) Storage::disk($disk)->deleteDirectory($prefix);
            }
        }
    }

    public function failed(Throwable $error): void
    {
        $this->markFailed('processing_failed');
    }

    private function markFailed(string $reason): void
    {
        DB::transaction(function () use ($reason) {
            $upload = MediaPublication::whereKey($this->uploadId)->lockForUpdate()->first();
            $item = $upload?->items()->first();
            if ($upload?->status !== 'processing' || $item?->generation !== $this->generation) return;
            $item->update(['status' => 'failed']);
            $upload->update(['status' => 'failed', 'error' => $reason]);
        });
    }

    private function video(string $input, string $folder, string $prefix, string $disk, array $profile): array
    {
        $video = app(VideoUploadService::class);
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file(storage_local_path($input));
        if (! in_array($mime, ['video/mp4', 'video/quicktime', 'video/webm', 'video/x-msvideo', 'video/avi',
            'video/mpeg', 'video/x-m4v', 'video/3gpp', 'video/3gpp2', 'video/x-matroska'], true)) {
            throw new \InvalidArgumentException('invalid_media');
        }
        $durationLimit = min((float) config('media.uploads.video.max_duration_seconds', 600),
            (float) config('ads.ad.validation.video.max_duration_seconds', 30));
        try {
            $size = Storage::disk('local')->size($input);
            if (! $size || $size > (int) config('media.uploads.video.max_bytes', 1073741824)) {
                throw new \InvalidArgumentException('invalid_media');
            }
            $seconds = (float) $video->getVideoDuration($input);
            if ($seconds <= 0 && in_array($mime, ['video/webm', 'video/x-matroska'], true)) {
                // Browser recordings may omit the duration from the container header.
                $indexed = $folder.'/indexed.mkv';
                $video->getFFMpeg()->getFFMpegDriver()->command([
                    '-nostdin', '-y', '-protocol_whitelist', 'file', '-i', storage_local_path($input),
                    '-map', '0:v:0', '-map', '0:a:0?', '-c', 'copy', '-t', (string) ($durationLimit + 1),
                    storage_local_path($indexed),
                ]);
                $input = $indexed;
                $seconds = (float) $video->getVideoDuration($input);
            }
            $dimensions = $video->getVideoDimensions($input);
            $streams = $video->getFFProbe()->streams(storage_local_path($input));
        } catch (Throwable) {
            throw new \InvalidArgumentException('invalid_media');
        }
        if ($seconds <= 0 || min($dimensions) <= 0) throw new \InvalidArgumentException('invalid_media');
        if ($seconds > $durationLimit) {
            throw new \InvalidArgumentException('duration_limit');
        }

        $encoded = $folder.'/creative.mp4';
        $videoStream = $streams->videos()->first();
        $audioStream = $streams->audios()->first();
        $canRemux = $videoStream?->get('codec_name') === 'h264'
            && $videoStream->get('pix_fmt') === 'yuv420p'
            && in_array($videoStream->get('sample_aspect_ratio'), [null, 'N/A', '1:1'], true)
            && max($dimensions) <= 1920
            && $dimensions['width'] % 2 === 0 && $dimensions['height'] % 2 === 0
            && (! $audioStream || ($audioStream->get('codec_name') === 'aac' && $audioStream->get('profile') === 'LC'));
        $remuxed = false;
        if ($canRemux) {
            try {
                $video->getFFMpeg()->getFFMpegDriver()->command([
                    '-nostdin', '-y', '-protocol_whitelist', 'file', '-i', storage_local_path($input), '-map', '0:v:0', '-map', '0:a:0?',
                    '-c', 'copy', '-movflags', '+faststart', storage_local_path($encoded),
                ]);
                $remuxed = true;
            } catch (ExecutionFailureException) {
                // An incompatible container can still be decoded and converted below.
            }
        }
        if (! $remuxed) {
            $profile = MediaEncodingProfile::resolve($profile);
            $format = MediaEncodingProfile::x264($profile['video_crf'], $profile['video_preset'], $profile['audio_bitrate']);
            $source = $video->getFFMpeg()->open(storage_local_path($input));
            $source->filters()->custom('scale=w=\'min(1920,iw)\':h=\'min(1920,ih)\':force_original_aspect_ratio=decrease,scale=trunc(iw/2)*2:trunc(ih/2)*2,setsar=1');
            $source->save($format, storage_local_path($encoded));
            $dimensions = $video->getVideoDimensions($encoded);
        }
        if ($dimensions['width'] <= 0 || $dimensions['height'] <= 0) throw new \InvalidArgumentException('invalid_media');

        $thumbnail = app(VideoThumbnailService::class)->generateThumbnail($encoded);
        try {
            $this->store($disk, $prefix.'/creative.mp4', storage_local_path($encoded), 'video/mp4');
            $this->store($disk, $prefix.'/poster.jpeg', $thumbnail, 'image/jpeg');

            return [
                'disk' => $disk, 'source_path' => $prefix.'/creative.mp4', 'mime' => 'video/mp4', 'extension' => 'mp4',
                'size' => Storage::disk('local')->size($encoded), 'thumbnail_disk' => $disk,
                'thumbnail_path' => $prefix.'/poster.jpeg', 'thumbnail_size' => filesize($thumbnail),
                'metadata' => ['duration_seconds' => $seconds, 'duration' => parse_duration((int) $seconds),
                    'dimensions' => $dimensions, 'display_dimensions' => $dimensions,
                    'aspect_ratio' => $dimensions['width'] / $dimensions['height'],
                    'is_portrait' => $dimensions['width'] < $dimensions['height'], 'playback_state' => 'ready'],
            ];
        } finally {
            if (is_file($thumbnail)) unlink($thumbnail);
        }
    }

    private function image(string $input, string $prefix, string $disk): array
    {
        $path = storage_local_path($input);
        $info = @getimagesize($path);
        if (! $info || $info[0] * $info[1] > (int) config('media.publications.image_max_pixels', 40000000)
            || ! in_array($info['mime'], ['image/jpeg', 'image/png', 'image/webp'], true)) {
            throw new \InvalidArgumentException('invalid_media');
        }
        $image = app(ImageUploadService::class)->load($path)->scaleDownToFit(1920, 1920);
        $metadata = $image->presentationMetadata();
        $metadata['responsive_images'] = app(\App\Services\Ad\AdImageVariants::class)->create($path, $disk, $prefix, (int) $metadata['dimensions']['width']);
        $output = $image->setStorageDisk($disk)->setNamespace($prefix)->compress()->upload();

        return [
            'disk' => $disk, 'source_path' => $output['image_path'], 'mime' => $output['image_mime'],
            'extension' => $output['image_extension'], 'size' => $output['image_size'], 'metadata' => $metadata,
        ];
    }

    private function store(string $disk, string $path, string $localPath, string $mime): void
    {
        $stream = fopen($localPath, 'rb');
        if (! $stream) throw new RuntimeException('Could not open the processed asset.');
        try {
            if (! Storage::disk($disk)->writeStream($path, $stream, ['ContentType' => $mime])) {
                throw new RuntimeException('Could not store the processed asset.');
            }
        } finally {
            if (is_resource($stream)) fclose($stream);
        }
    }
}
