<?php

namespace App\Jobs\User\Story;

use Exception;
use App\Models\StoryFrame;
use App\Constants\Filesystem;
use App\Services\Media\Publication\MediaEncodingProfile;
use FFMpeg\Coordinate\TimeCode;
use App\Enums\Media\MediaStatus;
use App\Enums\Story\StoryStatus;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use App\Jobs\User\Story\ExtractOriginalAudioFromMedia;
use App\Jobs\Media\IngestR2VideoToCloudflareStream;
use App\Jobs\User\Timeline\GeneratePostVideoHls;
use App\Services\Filesystem\Delete\FileDeleteService;
use App\Services\Filesystem\Upload\ImageUploadService;
use App\Services\Filesystem\Upload\VideoUploadService;
use App\Services\Filesystem\Upload\VideoThumbnailService;
use App\Support\StoryMusic\OriginalAudioEligibility;

class ProcessStoryVideo implements ShouldQueue
{
    use Queueable;

    private $frameData;

    public $deleteWhenMissingModels = true;
    public $timeout = (60 * 30); // 30 minutes

    public function __construct(StoryFrame $frameData)
    {
        $this->frameData = $frameData;
        $this->onConnection(config('media.queue_connection'));
    }

    public function handle(): void
    {
        $frameMedia = null;
        $videoTempOldPath = null;
        $videoTempNewPath = null;
        $remoteSource = false;

        try {
            $videoUploadService = app(VideoUploadService::class);
            $fileDeleteService = app(FileDeleteService::class);
            $this->frameData = StoryFrame::with('media')->find($this->frameData->id);

            if(empty($this->frameData)) {
                return;
            }

            $frameMedia = $this->frameData->media->first();

            if(empty($frameMedia)) {
                throw new Exception('Story video media was not found.');
            }

            $instantR2Optimization = $this->isInstantR2MediaAwaitingOptimization($frameMedia);

            if($frameMedia->status->isProcessed() && ! $instantR2Optimization) {
                return;
            }

            $this->updateProcessingProgress($frameMedia, 5, 'processing');

            $remoteSource = $this->isRemoteR2Source($frameMedia);
            $videoTempOldPath = $this->prepareLocalSourceVideo($frameMedia, $videoUploadService);
            $videoUploadService->validateVideoSource($videoTempOldPath);
            $oldDisk = $frameMedia->disk;
            $oldPath = $frameMedia->source_path;
            $oldSize = (int) $frameMedia->size;
            $targetDisk = $this->targetStorageDisk($frameMedia);

            $this->ensureThumbnail($frameMedia, $videoTempOldPath, $targetDisk);

            $videoTempNewPath = $videoUploadService->generateVideoTemporaryFilePath("processed.{$videoUploadService->videoDefaultExtension}");

            $videoOldAbsLocalPath = storage_local_path($videoTempOldPath);
            $videoNewAbsLocalPath = storage_local_path($videoTempNewPath);
            $sourceDurationSeconds = max(1, (int) ceil((float) $videoUploadService->getVideoDuration($videoTempOldPath)));
            $clipStartSeconds = min($this->clipStartSeconds(), max(0, $sourceDurationSeconds - 1));
            $clipDurationSeconds = $this->clipDurationSeconds($sourceDurationSeconds, $clipStartSeconds);

            $ffmpeg = $videoUploadService->getFFMpeg();
            $format = MediaEncodingProfile::x264(
                (string) config('story.processing.video.crf'),
                (string) config('story.processing.video.preset'),
                (int) config('story.processing.video.audio_bitrate')
            );

            $lastProgress = 5;

            $format->on('progress', function($video, $format, $percentage) use ($frameMedia, &$lastProgress) {
                $progress = max(10, min(90, (int) floor(10 + ($percentage * 0.8))));

                if($progress >= ($lastProgress + 5) || $progress >= 90) {
                    $lastProgress = $progress;
                    $this->updateProcessingProgress($frameMedia, $progress, 'processing');
                }
            });

            $video = $ffmpeg->open($videoOldAbsLocalPath);

            $video->filters()->clip(TimeCode::fromSeconds($clipStartSeconds), TimeCode::fromSeconds($clipDurationSeconds));

            $video->filters()->custom($this->storyVideoScaleFilter());

            $video->save($format, $videoNewAbsLocalPath);
            $canonicalPlaybackMetadata = $videoUploadService->validateCanonicalStoryMp4($videoTempNewPath);
            $this->updateProcessingProgress($frameMedia, 92, 'uploading');

            if(! $this->storyFrameStillExists($frameMedia)) {
                $fileDeleteService->setStorageDisk('local')->deleteFile($videoTempNewPath);

                return;
            }

            if(file_exists($videoNewAbsLocalPath)) {
                $processedDimensions = $videoUploadService->getVideoDimensions($videoNewAbsLocalPath);

                $videoData = $videoUploadService
                    ->setStorageDisk($targetDisk)
                    ->setNamespace(Filesystem::mediaNamespace('stories/videos'))
                    ->upload($videoNewAbsLocalPath);

                if(! $this->storyFrameStillExists($frameMedia)) {
                    $fileDeleteService->setStorageDisk($targetDisk)->deleteFile($videoData['video_path']);
                    $fileDeleteService->setStorageDisk('local')->deleteFile($videoTempNewPath);

                    return;
                }

                $metadata = $frameMedia->metadata ?? [];
                $originalStorage = $this->preserveOriginalSource($frameMedia, $oldDisk, $oldPath, $oldSize);
                $metadata = array_merge($metadata, $this->presentationMetadata($processedDimensions), [
                    ...$canonicalPlaybackMetadata,
                    'provider' => in_array(data_get($metadata, 'provider'), ['r2_temp', 'r2_direct'], true) ? 'r2' : data_get($metadata, 'provider'),
                    'processing_progress' => 100,
                    'processing_state' => 'processed',
                    'processing_mode' => 'optimized_mp4',
                    'playback_state' => 'ready',
                    'duration_seconds' => $clipDurationSeconds,
                    'original_duration_seconds' => $sourceDurationSeconds,
                    'clip_start_seconds' => $clipStartSeconds,
                    'clip_end_seconds' => $clipStartSeconds + $clipDurationSeconds,
                    'processing_updated_at' => now()->toIso8601String(),
                    'processing_error' => null,
                    'processed_at' => now()->toIso8601String(),
                    'background_processing_state' => 'processed',
                    'background_processing_progress' => 100,
                    'original_size' => $oldSize,
                    'original_storage' => $originalStorage,
                    'optimized_size' => (int) ($videoData['video_size'] ?? $oldSize),
                    'optimization_ratio' => $this->optimizationRatio($oldSize, (int) ($videoData['video_size'] ?? $oldSize)),
                ]);

                $frameMedia->source_path = $videoData['video_path'];
                $frameMedia->disk = $videoData['disk'];
                $frameMedia->status = MediaStatus::PROCESSED;
                $frameMedia->extension = $videoUploadService->videoDefaultExtension;
                $frameMedia->mime = 'video/mp4';
                $frameMedia->size = $videoData['video_size'] ?? $oldSize;
                $frameMedia->metadata = $metadata;
                $frameMedia->save();

                IngestR2VideoToCloudflareStream::dispatch((int) $frameMedia->id);

                $this->frameData->duration_seconds = $clipDurationSeconds;
                $frameMeta = $this->frameData->meta ?? [];
                data_set($frameMeta, 'video.duration_seconds', $clipDurationSeconds);
                data_set($frameMeta, 'video.original_duration_seconds', $sourceDurationSeconds);
                data_set($frameMeta, 'video.clip_start_seconds', $clipStartSeconds);
                data_set($frameMeta, 'video.clip_end_seconds', $clipStartSeconds + $clipDurationSeconds);
                $this->frameData->meta = $frameMeta;
                $this->frameData->status = StoryStatus::ACTIVE;

                $this->frameData->save();
                \App\Events\User\Story\StoryRailChangedEvent::dispatchSafely();

                $this->deleteOriginalSource($oldDisk, $oldPath, $videoTempOldPath, $fileDeleteService, $frameMedia->id);
                $fileDeleteService->setStorageDisk('local')->deleteFile($videoTempNewPath);

                if((bool) config('media.stories_hls.enabled', false)
                    && (string) data_get($frameMedia->metadata, 'provider') === 'r2') {
                    GeneratePostVideoHls::dispatch((int) $frameMedia->id)
                        ->onQueue(config('media.queues.video'));
                }

                $this->queueOriginalAudioExtraction($frameMedia);
            }
        }

        catch (Exception $e) {
            $failedProgress = max(1, min(99, (int) data_get($frameMedia?->metadata, 'processing_progress', 1)));

            $this->updateProcessingProgress($frameMedia, $failedProgress, 'failed');

            Log::error('Story video processing attempt failed. Error: ' . $e->getMessage());

            throw $e;
        }
        finally {
            if($remoteSource && $videoTempOldPath) Storage::disk('local')->delete($videoTempOldPath);
            if($videoTempNewPath) Storage::disk('local')->delete($videoTempNewPath);
        }
    }

    public function tries(): int
    {
        return 5;
    }

    public function middleware(): array
    {
        return [(new \Illuminate\Queue\Middleware\WithoutOverlapping('frameData:' . $this->frameData->id))
            ->releaseAfter(60)->expireAfter($this->timeout + 60)];
    }

    public function backoff(): array
    {
        return [30, 120, 300, 600];
    }

    public function failed(\Throwable $exception): void
    {
        $media = StoryFrame::with('media')->find($this->frameData->id)?->media?->first();
        if ($media && $media->type->isVideo() && $media->status->isProcessed()) {
            IngestR2VideoToCloudflareStream::dispatch((int) $media->id);
        }
    }

    private function clipStartSeconds(): int
    {
        return max(0, (int) data_get($this->frameData->meta, 'video.clip_start_seconds', 0));
    }

    private function clipDurationSeconds(int $sourceDurationSeconds, int $clipStartSeconds): int
    {
        $configuredClipSize = max(1, (int) config('story.video_clip_size'));
        $storedDuration = (int) data_get($this->frameData->meta, 'video.duration_seconds', $this->frameData->duration_seconds);
        $requestedDuration = $storedDuration > 0 ? $storedDuration : $configuredClipSize;
        $availableDuration = max(1, $sourceDurationSeconds - $clipStartSeconds);

        return max(1, min($configuredClipSize, $requestedDuration, $availableDuration));
    }

    private function prepareLocalSourceVideo($frameMedia, VideoUploadService $videoUploadService): string
    {
        if(! $this->isRemoteR2Source($frameMedia)) {
            return $frameMedia->source_path;
        }

        if(data_get($frameMedia->metadata, 'upload_state') !== 'uploaded') {
            throw new Exception('Story video upload has not completed yet.');
        }

        $localPath = $videoUploadService->generateVideoTemporaryFilePath($frameMedia->extension ?: 'mp4');

        Storage::disk('local')->makeDirectory(dirname($localPath));

        $readStream = Storage::disk($frameMedia->disk)->readStream($frameMedia->source_path);

        if(! is_resource($readStream)) {
            throw new Exception('Unable to read the R2 temporary story video stream.');
        }

        $localAbsolutePath = storage_local_path($localPath);
        $writeStream = fopen($localAbsolutePath, 'w+b');

        if(! is_resource($writeStream)) {
            fclose($readStream);

            throw new Exception('Unable to create a local temporary story video file.');
        }

        stream_copy_to_stream($readStream, $writeStream);

        fclose($readStream);
        fclose($writeStream);

        return $localPath;
    }

    private function isRemoteR2Source($frameMedia): bool
    {
        $provider = (string) data_get($frameMedia->metadata, 'provider');

        return in_array($provider, ['r2_temp', 'r2_direct'], true)
            || ($provider === 'r2' && data_get($frameMedia->metadata, 'processing_mode') === 'original_direct');
    }

    private function targetStorageDisk($frameMedia): string
    {
        return (string) data_get($frameMedia->metadata, 'final_disk', $frameMedia->thumbnail_disk ?: $frameMedia->disk);
    }

    private function ensureThumbnail($frameMedia, string $videoLocalPath, string $targetDisk): void
    {
        if(filled($frameMedia->thumbnail_path)) {
            return;
        }

        $thumbnailPath = null;

        try {
            $thumbnailPath = app(VideoThumbnailService::class)
                ->setSecondsOffset($this->clipStartSeconds())
                ->generateThumbnail($videoLocalPath);

            $imageData = app(ImageUploadService::class)
                ->load($thumbnailPath)
                ->setNamespace(Filesystem::mediaNamespace('stories/video_thumbnails'))
                ->setStorageDisk($targetDisk)
                ->scaleToStoryFrame()
                ->compress(config('story.processing.video_thumbnail.compress_rate'))
                ->upload();

            $frameMedia->thumbnail_path = $imageData['image_path'];
            $frameMedia->thumbnail_size = $imageData['image_size'];
            $frameMedia->thumbnail_disk = $imageData['disk'];
            $frameMedia->save();
        }
        catch (\Throwable $e) {
            Log::warning('Story video thumbnail generation failed. Error: ' . $e->getMessage(), [
                'media_id' => $frameMedia->id ?? null,
            ]);
            throw $e;
        }
        finally {
            if($thumbnailPath && is_file($thumbnailPath)) {
                unlink($thumbnailPath);
            }
        }
    }

    private function updateProcessingProgress($frameMedia, int $progress, string $state): void
    {
        if(empty($frameMedia) || ! $this->storyFrameStillExists($frameMedia)) {
            return;
        }

        $metadata = $frameMedia->metadata ?? [];
        $progress = max(0, min(100, $progress));
        $backgroundProgress = $progress;

        if($state !== 'failed') {
            $progress = max((int) data_get($metadata, 'processing_progress', 0), $progress);
        }

        $metadata['processing_progress'] = $progress;
        $metadata['processing_state'] = $state;
        $metadata['processing_updated_at'] = now()->toIso8601String();

        if(blank(data_get($metadata, 'processing_started_at'))) {
            $metadata['processing_started_at'] = now()->toIso8601String();
        }

        if($state === 'failed') {
            $metadata['playback_state'] = 'failed';
            if($this->isInstantR2MediaAwaitingOptimization($frameMedia)) {
                $metadata['processing_error'] = 'Background story video optimization failed. The story remains unavailable until it is retried.';
            }
            else {
                $metadata['processing_error'] = 'Story video processing failed.';
                $frameMedia->status = MediaStatus::FAILED;
            }
        }
        elseif(! $frameMedia->status->isProcessed()) {
            $frameMedia->status = MediaStatus::PROCESSING;
        }

        if($state !== 'failed') {
            $metadata['background_processing_state'] = $state;
            $metadata['background_processing_progress'] = $backgroundProgress;
        }

        if($state === 'failed') {
            $metadata['background_processing_state'] = 'failed';
        }

        $frameMedia->metadata = $metadata;
        $frameMedia->save();
    }

    private function isInstantR2MediaAwaitingOptimization($frameMedia): bool
    {
        if(empty($frameMedia)) {
            return false;
        }

        $metadata = $frameMedia->metadata ?? [];

        return $frameMedia->status->isProcessed()
            && $this->isRemoteR2Source($frameMedia)
            && data_get($metadata, 'upload_state') === 'uploaded'
            && blank(data_get($metadata, 'processed_at'));
    }

    private function storyFrameStillExists($frameMedia = null): bool
    {
        if(empty($this->frameData) || ! StoryFrame::whereKey($this->frameData->id)->exists()) {
            return false;
        }

        if(! empty($frameMedia) && ! $frameMedia->newQuery()->whereKey($frameMedia->id)->exists()) {
            return false;
        }

        return true;
    }

    private function deleteOriginalSource(string $oldDisk, string $oldPath, string $localPath, FileDeleteService $fileDeleteService, int $mediaId): void
    {
        $fileDeleteService->setStorageDisk('local')->deleteFile($localPath);

        // Remote originals are deliberately retained at the archived path in
        // metadata. This prevents a failed canonical encode from destroying
        // the only copy of a camera recording.
        if($oldDisk === 'local' && $oldPath !== $localPath) {
            Storage::disk($oldDisk)->delete($oldPath);
        }
    }

    private function preserveOriginalSource($media, string $sourceDisk, string $sourcePath, int $sourceSize): array
    {
        $extension = strtolower((string) ($media->extension ?: 'mp4'));
        if(! preg_match('/\A[a-z0-9]{2,8}\z/', $extension)) $extension = 'mp4';

        $archivePath = "uploads/stories/videos/originals/{$media->id}/original.{$extension}";
        $disk = Storage::disk($sourceDisk);

        if(! $disk->exists($sourcePath)) {
            throw new \RuntimeException('Original story video source is missing before canonical processing.');
        }

        if($sourcePath !== $archivePath && ! $disk->exists($archivePath) && ! $disk->copy($sourcePath, $archivePath)) {
            throw new \RuntimeException('Original story video could not be archived.');
        }

        return [
            'disk' => $sourceDisk,
            'path' => $archivePath,
            'extension' => $extension,
            'mime' => (string) ($media->mime ?: 'video/mp4'),
            'size' => $sourceSize,
        ];
    }

    private function queueOriginalAudioExtraction($frameMedia): void
    {
        if(! (bool) config('story_music.original_audio.enabled', true)) {
            return;
        }

        if(! OriginalAudioEligibility::shouldAutoExtract($frameMedia)) {
            return;
        }

        try {
            ExtractOriginalAudioFromMedia::dispatch($frameMedia->id)
                ->onQueue(config('media.queues.audio'));
        }
        catch (\Throwable $e) {
            Log::warning('Story original audio extraction could not be queued.', [
                'media_id' => $frameMedia->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function storyVideoScaleFilter(): string
    {
        return "scale=w='min(iw,1080)':h='min(ih,1920)':force_original_aspect_ratio=decrease:force_divisible_by=2,setsar=1";
    }

    private function presentationMetadata(array $dimensions): array
    {
        $width = max(0, (int) ($dimensions['width'] ?? 0));
        $height = max(0, (int) ($dimensions['height'] ?? 0));

        if($width < 1 || $height < 1) {
            return [];
        }

        return [
            'dimensions' => [
                'width' => $width,
                'height' => $height,
            ],
            'aspect_ratio' => round($width / $height, 6),
            'is_portrait' => $width < $height,
        ];
    }

    private function optimizationRatio(int $oldSize, int $newSize): int
    {
        if($oldSize <= 0 || $newSize <= 0) {
            return 0;
        }

        return max(0, min(100, (int) round((1 - ($newSize / $oldSize)) * 100)));
    }
}
