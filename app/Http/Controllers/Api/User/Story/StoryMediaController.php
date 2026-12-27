<?php
/*
|--------------------------------------------------------------------------
| Zulors - The Zulors Web Application.
|--------------------------------------------------------------------------
| Author: Mansur Terla. Full-Stack Web Developer, UI/UX Designer.
| Website: www.terla.me
| E-mail: mansurtl.contact@gmail.com
| Instagram: @mansur_terla
| Telegram: @mansurtl_contact
|--------------------------------------------------------------------------
| Copyright (c)  Zulors. All rights reserved.
|--------------------------------------------------------------------------
*/

namespace App\Http\Controllers\Api\User\Story;

use Exception;
use App\Models\Media;
use Illuminate\Support\Str;
use Illuminate\Http\Request;
use App\Constants\Filesystem;
use App\Enums\Media\MediaType;
use App\Enums\Story\StoryType;
use App\Enums\Media\MediaStatus;
use Illuminate\Http\UploadedFile;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Cache;
use App\Traits\Http\Api\SupportsApiResponses;
use App\Services\Filesystem\Delete\FileDeleteService;
use App\Services\Filesystem\Upload\ImageUploadService;
use App\Services\Filesystem\Upload\VideoUploadService;
use App\Services\Filesystem\RoundRobin\RoundRobinService;
use App\Services\Filesystem\Upload\VideoThumbnailService;
use App\Services\Media\Cloudflare\R2DirectUploadService;
use App\Services\Media\VideoPosterStorageService;
use App\Services\Filesystem\Base64Image\Base64ImageService;
use App\Support\StoryMusic\OriginalAudioEligibility;
use App\Traits\Http\Controllers\Api\User\Story\ValidatesStoryMedia;
use App\Traits\Http\Controllers\Api\User\Story\InteractsWithDraftStoryFrame;

class StoryMediaController extends Controller
{
    use \App\Traits\Http\Controllers\Api\RequiresDirectVideoUploads;
    use \App\Traits\Http\Controllers\Api\SerializesMediaCompletion;
    use InteractsWithDraftStoryFrame,
        ValidatesStoryMedia,
        SupportsApiResponses;

    private $roundRobinService;

    public function __construct(RoundRobinService $roundRobinService)
    {
        $this->roundRobinService = $roundRobinService;
        $this->fetchOrInitializeDraftStoryFrame();
    }

    public function uploadMedia(Request $request)
    {
        if(! $this->canAddStoryFrame()) {
            return $this->responseValidationError([
                'message' => __('story.validation.frame_count.max', ['max' => config('story.max_frames_per_story')]),
                'errors' => [
                    'media_file' => [
                        __('story.validation.frame_count.max', ['max' => config('story.max_frames_per_story')])
                    ]
                ]
            ]);
        }

        $request->validate([
            'media_file' => ['required', 'file'],
            'editor_provider' => ['nullable', 'string', 'max:64'],
            'editor_export_format' => ['nullable', 'string', 'max:16'],
            'editor_export_resolution' => ['nullable', 'string', 'max:32'],
            'editor_export_width' => ['nullable', 'integer', 'min:1', 'max:20000'],
            'editor_export_height' => ['nullable', 'integer', 'min:1', 'max:20000'],
            'editor_export_fps' => ['nullable', 'numeric', 'min:1', 'max:120'],
            'editor_export_source_mime' => ['nullable', 'string', 'max:120'],
            ...OriginalAudioEligibility::metadataValidationRules(),
        ]);

        $this->removeFailedDraftMedia();
        if($this->draftStoryFrame->media()->exists()) {
            return $this->responseValidationError([
                'message' => 'Please remove the current story media before uploading a new file.',
                'errors' => [
                    'media_file' => [
                        'Please remove the current story media before uploading a new file.'
                    ]
                ]
            ]);
        }

        $mediaFile = $request->file('media_file');

        if($mediaFile && str_starts_with((string) $mediaFile->getMimeType(), 'image/')) {
            $this->validateStoryImage($mediaFile);

            return $this->uploadStoryImage($mediaFile);
        }

        $this->rejectServerVideoUpload();
    }

    public function createDirectVideoUpload(Request $request, R2DirectUploadService $r2DirectUploadService)
    {
        $this->requireDirectVideoService($r2DirectUploadService);
        if(! $this->canAddStoryFrame()) {
            return $this->responseValidationError([
                'message' => __('story.validation.frame_count.max', ['max' => config('story.max_frames_per_story')]),
                'errors' => [
                    'media_file' => [
                        __('story.validation.frame_count.max', ['max' => config('story.max_frames_per_story')])
                    ]
                ]
            ]);
        }

        $request->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'size' => ['required', 'integer', 'min:1', 'max:' . $this->maxDirectVideoBytes()],
            'mime' => ['required', 'string', 'in:video/mp4,video/quicktime,video/webm,video/avi,video/x-msvideo,video/mpeg,video/x-m4v,video/3gpp,video/3gpp2,video/x-matroska'],
            'extension' => ['required', 'string', 'regex:/\A[a-zA-Z0-9]{2,8}\z/'],
            'upload_request_id' => ['nullable', 'uuid'],
            'width' => ['nullable', 'integer', 'min:1', 'max:20000'],
            'height' => ['nullable', 'integer', 'min:1', 'max:20000'],
            'duration_seconds' => ['nullable', 'numeric', 'min:0', 'max:' . $this->maxDirectVideoDurationSeconds()],
            'clip_start_seconds' => ['nullable', 'numeric', 'min:0', 'max:' . $this->maxDirectVideoDurationSeconds()],
            'clip_duration_seconds' => ['nullable', 'numeric', 'min:1', 'max:' . config('story.video_clip_size')],
            'editor_provider' => ['nullable', 'string', 'max:64'],
            'editor_export_format' => ['nullable', 'string', 'max:16'],
            'editor_export_resolution' => ['nullable', 'string', 'max:32'],
            'editor_export_width' => ['nullable', 'integer', 'min:1', 'max:20000'],
            'editor_export_height' => ['nullable', 'integer', 'min:1', 'max:20000'],
            'editor_export_fps' => ['nullable', 'numeric', 'min:1', 'max:120'],
            'editor_export_source_mime' => ['nullable', 'string', 'max:120'],
            ...OriginalAudioEligibility::metadataValidationRules(),
        ]);

        if(! $r2DirectUploadService->isConfigured()) {
            return $this->responseSuccess([
                'data' => [
                    'direct_upload' => false,
                    'reason' => 'direct_upload_not_configured',
                ]
            ]);
        }

        if($request->filled('upload_request_id')) {
            try {
                return Cache::lock('story-video-create:'.me()->id, 300)->block(105, function () use ($request, $r2DirectUploadService) {
                    return $this->createDirectVideoUploadSession($request, $r2DirectUploadService);
                });
            } catch (\Illuminate\Contracts\Cache\LockTimeoutException $error) {
                return $this->responseError(['message' => 'The previous video upload is still starting. Please retry shortly.'], 503);
            }
        }

        return $this->createDirectVideoUploadSession($request, $r2DirectUploadService);
    }

    private function createDirectVideoUploadSession(Request $request, R2DirectUploadService $r2DirectUploadService)
    {
        $this->draftStoryFrame->refresh();
        $existingMedia = $this->draftStoryFrame->media()->first();
        $sameVideo = $existingMedia
            && (int) $existingMedia->size === $request->integer('size')
            && (string) $existingMedia->mime === $request->input('mime')
            && (string) data_get($existingMedia->metadata, 'original_name') === (string) $request->input('name');
        // Sessions created by an older client had no request ID. Reclaim the
        // matching draft so a timed-out response does not strand the video.
        if($sameVideo && $request->filled('upload_request_id')
            && blank(data_get($existingMedia->metadata, 'upload_request_id'))
            && data_get($existingMedia->metadata, 'upload_state') !== 'failed') {
            $metadata = $existingMedia->metadata;
            $metadata['upload_request_id'] = $request->input('upload_request_id');
            $existingMedia->metadata = $metadata;
            $existingMedia->save();
        }
        if($existingMedia && $request->filled('upload_request_id')
            && data_get($existingMedia->metadata, 'upload_request_id') === $request->input('upload_request_id')) {
            if((int) $existingMedia->size !== $request->integer('size') || (string) $existingMedia->mime !== $request->input('mime')) {
                return $this->responseValidationError(['message' => 'This upload session belongs to a different video.']);
            }
            if(data_get($existingMedia->metadata, 'upload_state') === 'uploaded') {
                return $this->responseSuccess(['data' => [
                    'direct_upload' => false,
                    'already_received' => true,
                    'result' => $this->buildStoryVideoPreviewPayload($existingMedia, $this->clipDataFromMetadata($existingMedia)),
                ]]);
            }
            if(data_get($existingMedia->metadata, 'upload_state') !== 'failed') {
                return $this->resumeDirectVideoUpload($existingMedia, $r2DirectUploadService);
            }
        }

        $this->removeFailedDraftMedia();
        if($this->draftStoryFrame->media()->exists()) {
            return $this->responseValidationError([
                'message' => 'Please remove the current story media before uploading a new video.',
                'errors' => [
                    'media_file' => [
                        'Please remove the current story media before uploading a new video.'
                    ]
                ]
            ]);
        }

        try {
            $uploadData = $r2DirectUploadService->createVideoUpload([
                'name' => (string) $request->input('name'),
                'size' => $request->integer('size', 0),
                'mime' => (string) $request->input('mime', 'video/mp4'),
                'extension' => (string) $request->input('extension', 'mp4'),
            ]);

            $clipData = $this->getStoryVideoClipData($request, (int) round((float) $request->input('duration_seconds', 0)));
            $presentationMetadata = $this->videoPresentationMetadata($request);

            $this->draftStoryFrame->type = StoryType::VIDEO;
            $this->draftStoryFrame->duration_seconds = $clipData['duration_seconds'];
            $this->draftStoryFrame->meta = array_merge($this->draftStoryFrame->meta ?? [], [
                'video' => [
                    'duration_seconds' => $clipData['duration_seconds'],
                    'original_duration_seconds' => $clipData['original_duration_seconds'],
                    'clip_start_seconds' => $clipData['start_seconds'],
                    'clip_end_seconds' => $clipData['end_seconds'],
                ]
            ]);
            $this->draftStoryFrame->save();

            $storyMedia = $this->draftStoryFrame->media()->create([
                'source_path' => $uploadData['path'],
                'type' => MediaType::VIDEO,
                'status' => MediaStatus::UNPROCESSED,
                'disk' => $uploadData['disk'],
                'extension' => $request->input('extension', 'mp4'),
                'mime' => $request->input('mime', 'video/mp4'),
                'size' => $request->integer('size', 0),
                'metadata' => array_merge($presentationMetadata, [
                    'duration_seconds' => $clipData['duration_seconds'],
                    'duration' => parse_duration($clipData['duration_seconds']),
                    'original_duration_seconds' => $clipData['original_duration_seconds'],
                    'clip_start_seconds' => $clipData['start_seconds'],
                    'clip_end_seconds' => $clipData['end_seconds'],
                    'provider' => $uploadData['provider'],
                    'upload_state' => 'waiting_for_upload',
                    'upload_progress' => 0,
                    'upload_disk' => $uploadData['upload_disk'] ?? $uploadData['disk'],
                    'temp_disk' => $uploadData['disk'],
                    'temp_path' => $uploadData['path'],
                    'final_disk' => $uploadData['final_disk'],
                    'upload_url_expires_at' => $uploadData['expires_at'],
                    'upload_method' => $uploadData['upload_method'],
                    'upload_type' => $uploadData['upload_type'],
                    'upload_id' => $uploadData['upload_id'] ?? null,
                    'part_size' => $uploadData['part_size'] ?? null,
                    'parts_count' => count($uploadData['parts'] ?? []),
                    'processing_state' => 'waiting_for_upload',
                    'processing_progress' => 0,
                    'original_name' => (string) $request->input('name'),
                    'original_size' => $request->integer('size', 0),
                    'upload_request_id' => $request->input('upload_request_id'),
                ], OriginalAudioEligibility::storyMusicMetadataFromRequest($request), $this->storyEditorMetadataFromRequest($request))
            ]);

            $this->draftStoryFrame->story->update([
                'updated_at' => now()
            ]);

            return $this->responseSuccess([
                'data' => array_merge($this->buildStoryVideoPreviewPayload($storyMedia, $clipData), [
                    'direct_upload' => true,
                    'media_id' => $storyMedia->id,
                    'provider' => $uploadData['provider'],
                    'uid' => $uploadData['uid'],
                    'upload_url' => $uploadData['upload_url'],
                    'upload_method' => $uploadData['upload_method'],
                    'upload_type' => $uploadData['upload_type'],
                    'upload_headers' => $uploadData['upload_headers'],
                    'upload_id' => $uploadData['upload_id'] ?? null,
                    'part_size' => $uploadData['part_size'] ?? null,
                    'parts' => $uploadData['parts'] ?? [],
                    'upload_concurrency' => $uploadData['upload_concurrency'] ?? null,
                    'expires_at' => $uploadData['expires_at'],
                ])
            ]);
        }
        catch (\Aws\Exception\AwsException $error) {
            return $this->responseError(['message' => 'Video storage is temporarily unavailable. Please retry shortly.'], 503);
        }
        catch (Exception $e) {
            return $this->responseValidationError([
                'message' => $e->getMessage(),
                'errors' => [
                    'media_file' => [
                        $e->getMessage()
                    ]
                ]
            ]);
        }
    }

    private function resumeDirectVideoUpload(Media $storyMedia, R2DirectUploadService $r2DirectUploadService)
    {
        $metadata = $storyMedia->metadata ?? [];
        $partSize = (int) ($metadata['part_size'] ?? 0);
        $partCount = (int) ($metadata['parts_count'] ?? 0);
        $parts = [];
        if(($metadata['upload_type'] ?? '') === 'multipart') {
            if($partSize < 1 || $partCount < 1 || blank($metadata['upload_id'] ?? null)) {
                return $this->responseValidationError(['message' => 'The video upload session expired. Please retry with a new video.']);
            }
            for($number = 1; $number <= $partCount; $number++) {
                $parts[] = [
                    'part_number' => $number,
                    'start' => ($number - 1) * $partSize,
                    'end' => min($storyMedia->size, $number * $partSize),
                    'upload_method' => 'PUT',
                    'upload_headers' => [],
                ];
            }
        }
        try {
            $upload = $r2DirectUploadService->refreshPublicationUpload([
                'disk' => $metadata['upload_disk'] ?? $storyMedia->disk,
                'path' => $metadata['temp_path'] ?? $storyMedia->source_path,
                'content_type' => $storyMedia->mime,
                'upload_type' => $metadata['upload_type'] ?? 'raw',
                'upload_id' => $metadata['upload_id'] ?? null,
                'upload_method' => $metadata['upload_method'] ?? 'PUT',
                'part_size' => $partSize ?: null,
                'parts' => $parts,
            ]);
        } catch (\Aws\Exception\AwsException $error) {
            return $this->responseError(['message' => 'Video storage is temporarily unavailable. Please retry shortly.'], 503);
        } catch (Exception $error) {
            return $this->responseValidationError(['message' => $error->getMessage()]);
        }

        return $this->responseSuccess(['data' => array_merge(
            $this->buildStoryVideoPreviewPayload($storyMedia, $this->clipDataFromMetadata($storyMedia)),
            [
                'direct_upload' => true,
                'media_id' => $storyMedia->id,
                'provider' => $metadata['provider'] ?? 'r2_direct',
                'uid' => $metadata['temp_path'] ?? $storyMedia->source_path,
                'upload_url' => $upload['upload_url'] ?? null,
                'upload_method' => $upload['upload_method'] ?? 'PUT',
                'upload_type' => $upload['upload_type'],
                'upload_headers' => $upload['upload_headers'] ?? [],
                'upload_id' => $upload['upload_id'] ?? null,
                'part_size' => $upload['part_size'] ?? null,
                'parts' => $upload['parts'] ?? [],
                'upload_concurrency' => $upload['upload_concurrency'] ?? null,
                'expires_at' => $upload['expires_at'],
            ]
        )]);
    }

    public function updateDirectVideoUploadProgress(Request $request)
    {
        $request->validate([
            'media_id' => ['required', 'integer'],
            'uid' => ['required', 'string', 'max:255'],
            'upload_progress' => ['required', 'integer', 'min:0', 'max:100'],
            'upload_state' => ['nullable', 'string', 'in:waiting_for_upload,uploading,failed'],
        ]);

        $storyMedia = $this->findOwnedDraftStoryVideoMedia($request->integer('media_id'), (string) $request->input('uid'));

        if(empty($storyMedia)) {
            return $this->responseNotFoundError();
        }

        $metadata = $storyMedia->metadata ?? [];

        if(data_get($metadata, 'upload_state') === 'uploaded') {
            return $this->responseSuccess([
                'data' => $this->buildStoryVideoPreviewPayload($storyMedia, $this->clipDataFromMetadata($storyMedia))
            ]);
        }

        $progress = $request->integer('upload_progress');

        if($request->input('upload_state') === 'failed') {
            $metadata['upload_state'] = 'failed';
            $metadata['upload_failed_at'] = now()->toIso8601String();
            $metadata['processing_state'] = 'failed';
            $storyMedia->status = MediaStatus::FAILED;
        }
        else {
            $metadata['upload_state'] = $progress > 0 ? 'uploading' : data_get($metadata, 'upload_state', 'waiting_for_upload');
            $storyMedia->status = MediaStatus::UNPROCESSED;
        }

        $metadata['upload_progress'] = $progress;
        $metadata['upload_progress_updated_at'] = now()->toIso8601String();

        $storyMedia->metadata = $metadata;
        $storyMedia->save();

        return $this->responseSuccess([
            'data' => $this->buildStoryVideoPreviewPayload($storyMedia->refresh(), $this->clipDataFromMetadata($storyMedia))
        ]);
    }

    public function completeDirectVideoUpload(Request $request, R2DirectUploadService $r2DirectUploadService)
    {
        return $this->serializeMediaCompletion($request, fn () => $this->finishVideoUpload($request, $r2DirectUploadService));
    }

    private function finishVideoUpload(Request $request, R2DirectUploadService $r2DirectUploadService)
    {
        $request->validate([
            'media_id' => ['required', 'integer'],
            'uid' => ['required', 'string', 'max:255'],
            'upload_id' => ['nullable', 'string', 'max:2048'],
            'parts' => ['nullable', 'array'],
            'parts.*.part_number' => ['required_with:parts', 'integer', 'min:1', 'max:10000'],
            'parts.*.etag' => ['nullable', 'string', 'max:255'],
            'thumbnail_data_url' => ['nullable', 'string', 'max:100000', 'regex:~\\Adata:image/jpeg;base64,[A-Za-z0-9+/=]+\\z~'],
        ]);

        $storyMedia = $this->findOwnedDraftStoryVideoMedia($request->integer('media_id'), (string) $request->input('uid'));

        if(empty($storyMedia)) {
            return $this->responseNotFoundError();
        }

        $metadata = $storyMedia->metadata ?? [];

        if(data_get($metadata, 'upload_state') === 'uploaded') {
            return $this->responseSuccess(['data' => $this->buildStoryVideoPreviewPayload($storyMedia, $this->clipDataFromMetadata($storyMedia))]);
        }

        try {
            if(data_get($metadata, 'upload_type') === 'multipart' && data_get($metadata, 'upload_state') !== 'uploaded') {
                $r2DirectUploadService->completeMultipartUpload(
                    $storyMedia->source_path,
                    (string) ($request->input('upload_id') ?: data_get($metadata, 'upload_id')),
                    $request->array('parts'),
                    $storyMedia->disk,
                    (int) data_get($metadata, 'parts_count', 0)
                );
            }

            $r2DirectUploadService->verifyUploadedVideo($storyMedia->source_path, $storyMedia->disk, (int) $storyMedia->size);
            $temporaryPath = $storyMedia->source_path;
            $temporaryDisk = $storyMedia->disk;
            $published = $r2DirectUploadService->publishUploadedObject(
                $temporaryPath,
                'uploads/stories/videos',
                $storyMedia->extension ?: 'mp4',
                $storyMedia->mime ?: 'video/mp4',
                $temporaryDisk,
                deleteSource: false
            );
        }
        catch (Exception $e) {
            return $this->responseValidationError([
                'message' => $e->getMessage(),
                'errors' => [
                    'media_file' => [
                        $e->getMessage()
                    ]
                ]
            ]);
        }

        $metadata = array_merge($metadata, [
            'provider' => 'r2',
            'upload_state' => 'uploaded',
            'upload_progress' => 100,
            'upload_completed_at' => now()->toIso8601String(),
            'processing_state' => 'queued',
            'processing_progress' => 1,
            'processing_updated_at' => now()->toIso8601String(),
            'original_size' => (int) ($storyMedia->size ?: data_get($metadata, 'original_size', 0)),
            'processing_mode' => 'original_direct',
            'playback_state' => 'processing',
            'background_processing_state' => 'queued',
            'background_processing_progress' => 1,
            'temp_path' => data_get($metadata, 'temp_path', $temporaryPath),
            'temp_disk' => data_get($metadata, 'temp_disk', $temporaryDisk),
            'final_disk' => $published['disk'],
        ]);

        $poster = app(VideoPosterStorageService::class)->store(
            $request->input('thumbnail_data_url'),
            (string) $published['disk'],
            dirname((string) $published['path']),
            ['media_id' => $storyMedia->id],
        );
        if ($poster) {
            $storyMedia->thumbnail_path = $poster['thumbnail_path'];
            $storyMedia->thumbnail_disk = $poster['thumbnail_disk'];
            $storyMedia->thumbnail_size = $poster['thumbnail_size'];
        }

        $storyMedia->source_path = $published['path'];
        $storyMedia->disk = $published['disk'];
        $storyMedia->size = $published['size'];
        $storyMedia->metadata = $metadata;
        $storyMedia->status = MediaStatus::PROCESSED;
        $storyMedia->save();

        // Keep the uploaded bytes available if saving the completed media fails.
        try {
            Storage::disk($temporaryDisk)->delete($temporaryPath);
        }
        catch (\Throwable $error) {
            logger()->warning('story.video.temp_cleanup_deferred', ['media_id' => $storyMedia->id, 'exception' => $error::class]);
        }

        return $this->responseSuccess([
            'data' => $this->buildStoryVideoPreviewPayload($storyMedia->refresh(), $this->clipDataFromMetadata($storyMedia))
        ]);
    }

    public function deleteMedia()
    {
        $storyMedia = $this->draftStoryFrame->media()->first();

        if($storyMedia) {
            $this->deleteDraftMedia($storyMedia);
        }

        return $this->responseSuccess([
            'data' => null
        ]);
    }

    private function removeFailedDraftMedia(): void
    {
        $storyMedia = $this->draftStoryFrame->media()->first();
        if($storyMedia && data_get($storyMedia->metadata, 'upload_state') === 'failed') {
            $this->deleteDraftMedia($storyMedia);
        }
    }

    private function deleteDraftMedia(Media $storyMedia): void
    {
        $uploadId = data_get($storyMedia->metadata, 'upload_id');
        if(filled($uploadId) && data_get($storyMedia->metadata, 'upload_state') !== 'uploaded') {
            try {
                app(R2DirectUploadService::class)->abortMultipartUpload(
                    $storyMedia->source_path, $uploadId, data_get($storyMedia->metadata, 'upload_disk', $storyMedia->disk)
                );
            } catch (\Throwable $error) {
                // A failed or expired upload might already have been aborted.
                report($error);
            }
        }

        $fileDeleteService = app(FileDeleteService::class);

        if(filled($storyMedia->source_path)) {
            if($this->draftStoryFrame->type->isImage()) {
                $fileDeleteService->setStorageDisk($storyMedia->disk)->deleteFile($storyMedia->source_path);
            }

            else if($this->draftStoryFrame->type->isVideo()) {
                $videoStorageDisk = $storyMedia->disk;

                if($this->draftStoryFrame->status->isDraft()) {
                    $videoStorageDisk = in_array(data_get($storyMedia->metadata, 'provider'), ['r2', 'r2_temp', 'r2_direct'], true)
                        ? $storyMedia->disk
                        : 'local';
                }

                $fileDeleteService->setStorageDisk($videoStorageDisk)->deleteFile($storyMedia->source_path);

                // Since the thumbnail is always uploaded to public disk when the story is created,
                // we can use its public name on disk to delete it.

                if(filled($storyMedia->thumbnail_disk) && filled($storyMedia->thumbnail_path)) {
                    $fileDeleteService->setStorageDisk($storyMedia->thumbnail_disk)->deleteFile($storyMedia->thumbnail_path);
                }
            }
        }

        $storyMedia->delete();
    }

    private function uploadStoryImage(UploadedFile $mediaFile)
    {
        try {
            $imageUploadService = app(ImageUploadService::class);
            $base64ImageService = app(Base64ImageService::class);

            $imageUploadService
                ->setStorageDisk($this->roundRobinService->getNextDisk())
                ->load($mediaFile->getRealPath())
                ->setNamespace(Filesystem::mediaNamespace('stories/images'));

            $originalDimensions = $imageUploadService->dimensions();

            $imageUploadService
                ->scaleToStoryFrame()
                ->watermark();

            $metadata = array_merge($imageUploadService->presentationMetadata(), [
                'original_dimensions' => $originalDimensions,
            ], $this->storyEditorMetadataFromRequest(request()));

            $imageData = $imageUploadService
                ->compress(config('story.processing.image.compress_rate'))
                ->upload();

            $LQIPBase64 = $base64ImageService->load($mediaFile->getRealPath())
                ->setScaleWidth(256)
                ->setBlurRadius(0)
                ->getBase64();

            $this->draftStoryFrame->type = StoryType::IMAGE;

            $storyMedia = $this->draftStoryFrame->media()->create([
                'source_path' => $imageData['image_path'],
                'type' => MediaType::IMAGE,
                'status' => MediaStatus::PROCESSED,
                'disk' => $imageData['disk'],
                'extension' => $imageData['image_extension'] ?? pathinfo($imageData['image_path'], PATHINFO_EXTENSION),
                'mime' => $imageData['image_mime'] ?? 'image/webp',
                'size' => $imageData['image_size'],
                'lqip_base64' => $LQIPBase64,
                'metadata' => $metadata
            ]);

            $this->draftStoryFrame->save();

            $this->draftStoryFrame->story->update([
                'updated_at' => now()
            ]);

            return $this->responseSuccess([
                'data' => [
                    'id' => $storyMedia->id,
                    'status' => $storyMedia->status->value,
                    'type' => 'image',
                    'source_url' => storage_url($imageData['image_path'], $imageData['disk']),
                    'metadata' => $metadata
                ]
            ]);
        } catch (Exception $e) {
            return $this->responseValidationError([
                'message' => $e->getMessage(),
                'errors' => [
                    'media_file' => [
                        $e->getMessage()
                    ]
                ]
            ]);
        }
    }

    private function uploadStoryVideo(Request $request, UploadedFile $mediaFile)
    {
        try {
            $videoUploadService = app(VideoUploadService::class);
            $videoThumbnailService = app(VideoThumbnailService::class);
            $imageUploadService = app(ImageUploadService::class);
            $base64ImageService = app(Base64ImageService::class);

            $videoPublicDisk = $this->storyVideoPublicDisk();

            $videoData = $videoUploadService->tempSaveLocally($mediaFile);

            $clipData = $this->getStoryVideoClipData($request, (int) $videoData['seconds']);
            $videoThumbnailPath = $videoThumbnailService
                ->setSecondsOffset($clipData['start_seconds'])
                ->generateThumbnail($videoData['video_path']);

            $imageData = $imageUploadService
                ->load($videoThumbnailPath)
                ->setNamespace(Filesystem::mediaNamespace('stories/video_thumbnails'))
                ->setStorageDisk($videoPublicDisk)
                ->scaleToStoryFrame()
                ->compress(config('story.processing.video_thumbnail.compress_rate'))
                ->upload();

            $thumbnailLQIPBase64 = $base64ImageService->load($videoThumbnailPath)->getBase64();
            $storyVideoStorage = $this->persistStoryVideoSource($videoUploadService, $mediaFile, $videoData['video_path']);

            $this->draftStoryFrame->type = StoryType::VIDEO;

            $storyMedia = $this->draftStoryFrame->media()->create([
                'source_path' => $storyVideoStorage['video_path'],
                'thumbnail_path' => $imageData['image_path'],
                'type' => MediaType::VIDEO,
                'status' => MediaStatus::UNPROCESSED,
                'disk' => $storyVideoStorage['disk'],
                'extension' => $mediaFile->getClientOriginalExtension(),
                'mime' => $mediaFile->getClientMimeType(),
                'size' => $storyVideoStorage['video_size'] ?: $mediaFile->getSize(),
                'thumbnail_size' => $imageData['image_size'],
                'thumbnail_disk' => $imageData['disk'],
                'lqip_base64' => $thumbnailLQIPBase64,
                'metadata' => array_merge([
                    'duration_seconds' => $clipData['duration_seconds'],
                    'original_duration_seconds' => $clipData['original_duration_seconds'],
                    'clip_start_seconds' => $clipData['start_seconds'],
                    'clip_end_seconds' => $clipData['end_seconds'],
                    'dimensions' => $videoData['dimensions'] ?? [],
                    'aspect_ratio' => $videoData['aspect_ratio'] ?? null,
                    'is_portrait' => $videoData['is_portrait'] ?? false,
                    'provider' => $storyVideoStorage['provider'],
                    'upload_state' => $storyVideoStorage['upload_state'],
                    'upload_completed_at' => now()->toIso8601String(),
                    'temp_disk' => $storyVideoStorage['temp_disk'],
                    'final_disk' => $storyVideoStorage['final_disk'],
                    'original_size' => $storyVideoStorage['video_size'] ?: $mediaFile->getSize(),
                ], OriginalAudioEligibility::storyMusicMetadataFromRequest($request), $this->storyEditorMetadataFromRequest($request))
            ]);

            $this->draftStoryFrame->duration_seconds = $clipData['duration_seconds'];
            $this->draftStoryFrame->meta = array_merge($this->draftStoryFrame->meta ?? [], [
                'video' => [
                    'duration_seconds' => $clipData['duration_seconds'],
                    'original_duration_seconds' => $clipData['original_duration_seconds'],
                    'clip_start_seconds' => $clipData['start_seconds'],
                    'clip_end_seconds' => $clipData['end_seconds'],
                ]
            ]);
            $this->draftStoryFrame->save();

            $this->draftStoryFrame->story->update([
                'updated_at' => now()
            ]);

            // Remove video thumbnail local temp file after it's uploaded
            // public disk.

            if(is_file($videoThumbnailPath)) {
                unlink($videoThumbnailPath);
            }

            return $this->responseSuccess([
                'data' => $this->buildStoryVideoPreviewPayload($storyMedia, $clipData)
            ]);
        } catch (Exception $e) {
            return $this->responseValidationError([
                'message' => $e->getMessage(),
                'errors' => [
                    'media_file' => [
                        $e->getMessage()
                    ]
                ]
            ]);
        }
    }

    private function storyEditorMetadataFromRequest(Request $request): array
    {
        $metadata = [];

        foreach([
            'editor_provider',
            'editor_export_format',
            'editor_export_resolution',
            'editor_export_width',
            'editor_export_height',
            'editor_export_fps',
            'editor_export_source_mime',
        ] as $key) {
            if($request->filled($key)) {
                $metadata[$key] = $request->input($key);
            }
        }

        return $metadata;
    }

    public function previewVideo(int $mediaId)
    {
        $storyMedia = Media::with('storyFrame.story')->findOrFail($mediaId);

        abort_unless($storyMedia->type->isVideo(), 404);
        abort_unless($storyMedia->storyFrame && $storyMedia->storyFrame->story && ($storyMedia->storyFrame->story->user_id === me()->id), 403);

        if(in_array(data_get($storyMedia->metadata, 'provider'), ['r2', 'r2_temp', 'r2_direct'], true)) {
            return redirect()->away(Storage::disk($storyMedia->disk)->temporaryUrl(
                $storyMedia->source_path,
                now()->addMinutes(config('media.cloudflare.r2.temp_preview_expiry_minutes', 30))
            ));
        }

        $videoPath = $storyMedia->status->isProcessed()
            ? Storage::disk($storyMedia->disk)->path($storyMedia->source_path)
            : storage_local_path($storyMedia->source_path);

        abort_unless(is_file($videoPath), 404);

        $contentType = str_starts_with((string) $storyMedia->mime, 'video/')
            ? $storyMedia->mime
            : 'video/mp4';

        return response()->file($videoPath, [
            'Content-Type' => $contentType,
            'Accept-Ranges' => 'bytes',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function canAddStoryFrame()
    {
        return $this->draftStoryFrame->story->activeFramesCount() < config('story.max_frames_per_story');
    }

    private function getStoryVideoClipData(Request $request, int $originalDurationSeconds): array
    {
        $maxClipSeconds = max(1, (int) config('story.video_clip_size'));
        $originalDurationSeconds = max(0, $originalDurationSeconds);
        $requestedStart = max(0, (float) $request->input('clip_start_seconds', 0));
        $requestedDuration = max(1, (float) $request->input('clip_duration_seconds', $maxClipSeconds));
        $clipDurationSeconds = min($maxClipSeconds, (int) ceil($requestedDuration));

        if($originalDurationSeconds > 0) {
            $maxStart = max(0, $originalDurationSeconds - min($clipDurationSeconds, $originalDurationSeconds));
            $clipStartSeconds = min((int) floor($requestedStart), $maxStart);
            $clipDurationSeconds = min($clipDurationSeconds, max(1, $originalDurationSeconds - $clipStartSeconds));
        }
        else {
            $clipStartSeconds = 0;
        }

        return [
            'original_duration_seconds' => $originalDurationSeconds,
            'start_seconds' => $clipStartSeconds,
            'duration_seconds' => $clipDurationSeconds,
            'end_seconds' => $clipStartSeconds + $clipDurationSeconds,
        ];
    }

    private function clipDataFromMetadata(Media $storyMedia): array
    {
        $metadata = $storyMedia->metadata ?? [];

        return [
            'original_duration_seconds' => (int) data_get($metadata, 'original_duration_seconds', data_get($metadata, 'duration_seconds', 0)),
            'start_seconds' => (int) data_get($metadata, 'clip_start_seconds', 0),
            'duration_seconds' => (int) data_get($metadata, 'duration_seconds', $this->draftStoryFrame->duration_seconds ?: config('story.video_clip_size')),
            'end_seconds' => (int) data_get($metadata, 'clip_end_seconds', data_get($metadata, 'duration_seconds', config('story.video_clip_size'))),
        ];
    }

    private function videoPresentationMetadata(Request $request): array
    {
        $width = $request->integer('width', 0);
        $height = $request->integer('height', 0);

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

    private function findOwnedDraftStoryVideoMedia(int $mediaId, string $uid): ?Media
    {
        $storyMedia = Media::with('storyFrame.story')->find($mediaId);
        // The browser keeps the original upload UID after the source moves to R2 final.
        $uploadUid = data_get($storyMedia?->metadata, 'temp_path') ?? $storyMedia?->source_path;

        if(
            empty($storyMedia)
            || $uploadUid !== $uid
            || ! $storyMedia->type->isVideo()
            || empty($storyMedia->storyFrame)
            || empty($storyMedia->storyFrame->story)
            || $storyMedia->storyFrame->story->user_id !== me()->id
        ) {
            return null;
        }

        return $storyMedia;
    }

    private function maxDirectVideoBytes(): int
    {
        return max(1, (int) config('media.uploads.video.max_bytes', 8 * 1024 * 1024 * 1024));
    }

    private function maxDirectVideoDurationSeconds(): int
    {
        return max(1, (int) config('media.uploads.video.max_duration_seconds', 3600));
    }

    private function buildStoryVideoPreviewPayload(Media $storyMedia, array $clipData): array
    {
        $playbackPolicy = app(\App\Services\Media\CanonicalVideoPlaybackPolicy::class);
        $playbackUrl = $this->storyMediaCanPreviewOriginal($storyMedia)
            ? $this->storyMediaPlaybackUrl($storyMedia)
            : null;

        return [
            'id' => $storyMedia->id,
            'status' => $storyMedia->status->value,
            'type' => 'video',
            'source_url' => $playbackUrl,
            'playback_ready' => $playbackPolicy->isReady($storyMedia) && filled($playbackUrl),
            'preview_url' => $playbackUrl,
            'thumbnail_url' => filled($storyMedia->thumbnail_path) ? storage_url($storyMedia->thumbnail_path, $storyMedia->thumbnail_disk) : null,
            'poster_url' => filled($storyMedia->thumbnail_path) ? storage_url($storyMedia->thumbnail_path, $storyMedia->thumbnail_disk) : null,
            'duration' => parse_duration($clipData['duration_seconds']),
            'duration_seconds' => $clipData['duration_seconds'],
            'clip_start_seconds' => $clipData['start_seconds'],
            'clip_end_seconds' => $clipData['end_seconds'],
            'metadata' => [
                'provider' => data_get($storyMedia->metadata, 'provider'),
                'upload_state' => data_get($storyMedia->metadata, 'upload_state'),
                'processing_state' => data_get($storyMedia->metadata, 'processing_state'),
                'processing_progress' => data_get($storyMedia->metadata, 'processing_progress', 0),
                'playback_state' => data_get($storyMedia->metadata, 'playback_state', 'processing'),
                'temp_disk' => data_get($storyMedia->metadata, 'temp_disk'),
                'final_disk' => data_get($storyMedia->metadata, 'final_disk'),
                'original_size' => data_get($storyMedia->metadata, 'original_size', $storyMedia->size),
                'optimized_size' => data_get($storyMedia->metadata, 'optimized_size'),
                'optimization_ratio' => data_get($storyMedia->metadata, 'optimization_ratio'),
                'duration' => parse_duration($clipData['duration_seconds']),
                'duration_seconds' => $clipData['duration_seconds'],
                'original_duration_seconds' => $clipData['original_duration_seconds'],
                'clip_start_seconds' => $clipData['start_seconds'],
                'clip_end_seconds' => $clipData['end_seconds'],
                'dimensions' => data_get($storyMedia->metadata, 'dimensions', []),
                'aspect_ratio' => data_get($storyMedia->metadata, 'aspect_ratio'),
                'is_portrait' => data_get($storyMedia->metadata, 'is_portrait', false),
                'story_music' => data_get($storyMedia->metadata, 'story_music'),
            ],
        ];
    }

    private function storyMediaCanPreviewOriginal(Media $storyMedia): bool
    {
        $playbackPolicy = app(\App\Services\Media\CanonicalVideoPlaybackPolicy::class);
        if($playbackPolicy->requiredFor($storyMedia)) {
            return $playbackPolicy->isReady($storyMedia);
        }

        if($storyMedia->hasCanonicalDirectPlayback()) {
            return true;
        }

        return data_get($storyMedia->metadata, 'processing_state') === 'processed'
            && ! in_array(data_get($storyMedia->metadata, 'provider'), ['r2_temp', 'r2_direct'], true);
    }

    private function storyEditorVideoPreviewUrl(int $mediaId): string
    {
        return url("/api/story/editor/media/video/preview/{$mediaId}");
    }

    private function storyMediaPlaybackUrl(Media $storyMedia): string
    {
        if (data_get($storyMedia->metadata, 'provider') === 'r2'
            && filled($storyMedia->source_path)
            && filled($storyMedia->disk)) {
            return storage_url($storyMedia->source_path, $storyMedia->disk);
        }

        return $this->storyEditorVideoPreviewUrl($storyMedia->id);
    }

    private function persistStoryVideoSource(
        VideoUploadService $videoUploadService,
        UploadedFile $mediaFile,
        string $localVideoPath
    ): array {
        if(! $this->shouldUseR2StoryVideoPipeline()) {
            return [
                'provider' => 'local',
                'upload_state' => 'uploaded',
                'disk' => 'local',
                'video_path' => $localVideoPath,
                'video_size' => (int) ($mediaFile->getSize() ?: 0),
                'temp_disk' => 'local',
                'final_disk' => $this->storyVideoPublicDisk(),
            ];
        }

        $uploadedVideo = $videoUploadService
            ->setStorageDisk($this->storyVideoTempDisk())
            ->setNamespace(Filesystem::mediaNamespace('stories/raw_videos'))
            ->setDefaultExtension($mediaFile->getClientOriginalExtension())
            ->upload(storage_local_path($localVideoPath));

        return [
            'provider' => 'r2_temp',
            'upload_state' => 'uploaded',
            'disk' => $uploadedVideo['disk'],
            'video_path' => $uploadedVideo['video_path'],
            'video_size' => (int) ($uploadedVideo['video_size'] ?? 0),
            'temp_disk' => $uploadedVideo['disk'],
            'final_disk' => $this->storyVideoPublicDisk(),
        ];
    }

    private function shouldUseR2StoryVideoPipeline(): bool
    {
        return $this->diskEnabled($this->storyVideoTempDisk())
            && $this->diskEnabled((string) config('media.cloudflare.r2.final_disk', 'r2_final'));
    }

    private function storyVideoTempDisk(): string
    {
        return (string) config('media.cloudflare.r2.temp_disk', 'r2_temp');
    }

    private function storyVideoPublicDisk(): string
    {
        $finalDisk = (string) config('media.cloudflare.r2.final_disk', 'r2_final');

        if($this->diskEnabled($finalDisk)) {
            return $finalDisk;
        }

        return $this->roundRobinService->getNextDisk();
    }

    private function diskEnabled(string $disk): bool
    {
        return (bool) data_get(config("filesystems.disks.{$disk}"), 'enabled', true);
    }
}
