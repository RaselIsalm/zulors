<?php

namespace App\Services\Ad;

use App\Constants\Filesystem;
use App\Enums\Media\MediaStatus;
use App\Enums\Media\MediaType;
use App\Services\Filesystem\RoundRobin\RoundRobinService;
use App\Services\Filesystem\Upload\ImageUploadService;
use App\Services\Filesystem\Upload\VideoThumbnailService;
use App\Services\Filesystem\Upload\VideoUploadService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Prepare assets without attaching them to a live campaign. */
class AdCreativeUpload
{
    public function inspectVideo(UploadedFile $file, bool $reels = false): array
    {
        $data = app(VideoUploadService::class)->tempSaveLocally($file);
        try {
            $this->validateVideo($data, $reels);
            return $data;
        } finally {
            Storage::disk('local')->delete($data['video_path']);
        }
    }

    private function validateVideo(array $data, bool $reels): void
    {
        $field = $reels ? 'reelsCreative' : 'creative';
        if (($data['seconds'] ?? 0) < 1 || empty($data['dimensions']['width']) || empty($data['dimensions']['height'])) {
            throw ValidationException::withMessages([$field => __('business/ads.builder.invalid_media')]);
        }
        if ($data['seconds'] > config('ads.ad.validation.video.max_duration_seconds', 30)) {
            throw ValidationException::withMessages([$field => __('business/ads.form.video_duration_limit', ['seconds' => config('ads.ad.validation.video.max_duration_seconds', 30)])]);
        }
        if ($reels && (empty($data['is_portrait']) || $data['aspect_ratio'] < 0.48 || $data['aspect_ratio'] > 0.68)) {
            throw ValidationException::withMessages([$field => __('business/ads.builder.reels_ratio')]);
        }
    }

    public function prepare(UploadedFile $file, string $type, bool $reels = false): array
    {
        $disk = app(RoundRobinService::class)->getNextDisk();
        $assets = [];
        $video = null;
        $thumbnail = null;
        try {
            if ($type === 'image') {
                $image = app(ImageUploadService::class)->load($file->getRealPath())->scaleDownToFit(1920, 1920);
                $metadata = $image->presentationMetadata();
                $output = $image->setStorageDisk($disk)->setNamespace(Filesystem::mediaNamespace('ads/creatives'))->compress()->upload();
                $assets = ['disk' => $disk, 'source_path' => $output['image_path']];
                return $assets + [
                    'type' => MediaType::IMAGE, 'status' => MediaStatus::PROCESSED,
                    'extension' => $output['image_extension'], 'mime' => $output['image_mime'],
                    'size' => $output['image_size'], 'metadata' => $metadata,
                ];
            }
            $uploader = app(VideoUploadService::class);
            $video = $uploader->tempSaveLocally($file);
            $this->validateVideo($video, $reels);
            $thumbnail = app(VideoThumbnailService::class)->generateThumbnail($video['video_path']);
            $image = app(ImageUploadService::class)->load($thumbnail)->setStorageDisk($disk)
                ->setNamespace(Filesystem::mediaNamespace('ads/video_thumbnails'))->compress()->upload();
            $assets = ['thumbnail_disk' => $disk, 'thumbnail_path' => $image['image_path']];
            $mime = $file->getMimeType();
            $extension = match ($mime) {
                'video/mp4' => 'mp4',
                'video/webm' => 'webm',
                'video/quicktime' => 'mov',
                default => throw ValidationException::withMessages([
                    $reels ? 'reelsCreative' : 'creative' => __('business/ads.builder.invalid_media'),
                ]),
            };
            $output = $uploader->setStorageDisk($disk)->setNamespace(Filesystem::mediaNamespace('ads/videos'))
                ->setDefaultExtension($extension)->upload(storage_local_path($video['video_path']));
            $assets += ['disk' => $disk, 'source_path' => $output['video_path']];
            return $assets + [
                'type' => MediaType::VIDEO, 'status' => MediaStatus::PROCESSED,
                'extension' => $extension, 'mime' => $mime, 'size' => $output['video_size'],
                'thumbnail_size' => $image['image_size'],
                'metadata' => [
                    'duration' => $video['duration'], 'duration_seconds' => $video['seconds'],
                    'dimensions' => $video['dimensions'], 'aspect_ratio' => $video['aspect_ratio'], 'is_portrait' => $video['is_portrait'],
                ],
            ];
        } catch (Throwable $e) {
            $this->discard($assets);
            throw $e;
        } finally {
            if ($video) Storage::disk('local')->delete($video['video_path']);
            if ($thumbnail && is_file($thumbnail)) unlink($thumbnail);
        }
    }

    public function discard(array $asset): void
    {
        foreach (['source' => 'disk', 'thumbnail' => 'thumbnail_disk'] as $prefix => $diskKey) {
            if (! empty($asset[$prefix . '_path']) && ! empty($asset[$diskKey])) {
                try { Storage::disk($asset[$diskKey])->delete($asset[$prefix . '_path']); }
                catch (Throwable $e) { report($e); }
            }
        }
    }
}
