<?php

namespace App\Services\Media\Publication;

use App\Models\MediaPublicationItem;
use App\Services\Media\Cloudflare\R2DirectUploadService;
use App\Services\Media\VideoPosterStorageService;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class PublicationMediaProcessor
{
    public function __construct(private readonly R2DirectUploadService $r2)
    {
    }

    /**
     * Complete a publication by validating R2 metadata and copying the object
     * inside R2. Chat attachments are checked using a bounded header read.
     */
    public function process(MediaPublicationItem $item): array
    {
        $publication = $item->publication;
        $kind = $publication?->kind;
        if (! in_array($kind, ['post', 'story', 'chat', 'comment'], true) || ! in_array($item->type, ['image', 'video', 'audio', 'document'], true)) {
            throw new RuntimeException('Unsupported publication media kind or type.');
        }
        if ($kind === 'story' && ! in_array($item->type, ['image', 'video'], true)) {
            throw new RuntimeException('Stories support photo and video attachments only.');
        }
        if ($kind === 'comment' && $item->type !== 'image') {
            throw new RuntimeException('Comments support one photo attachment only.');
        }

        $upload = $item->upload ?? [];
        $sourceDisk = $upload['disk'] ?? null;
        $sourcePath = $upload['path'] ?? null;
        $declaredSize = (int) $item->size;
        $maxBytes = match ($item->type) {
            'image' => min(
                (int) config('media.publications.image_max_bytes', 20 * 1024 * 1024),
                $kind === 'comment' ? 1024 * (int) config('post.validation.image.max') : PHP_INT_MAX,
            ),
            'video' => (int) config('media.uploads.video.max_bytes', 8 * 1024 * 1024 * 1024),
            'audio' => 1024 * (int) config($kind === 'chat' ? 'chat.validation.message.media.max' : 'post.validation.audio.max', 24576),
            'document' => 1024 * (int) config($kind === 'chat' ? 'chat.validation.message.media.max' : 'post.validation.document.max', 24576),
        };

        if (! is_string($sourceDisk) || $sourceDisk === '' || ! is_string($sourcePath) || $sourcePath === '') {
            throw new RuntimeException('Publication media storage descriptor is incomplete.');
        }
        if ($declaredSize < 1 || $declaredSize > $maxBytes) {
            throw new RuntimeException('Publication media exceeds the upload size limit or is empty.');
        }
        if ((int) Storage::disk($sourceDisk)->size($sourcePath) !== $declaredSize) {
            throw new RuntimeException('Uploaded media size does not match the declared size.');
        }

        $mime = strtolower(trim((string) $item->mime));
        $allowedMime = match ($item->type) {
            'image' => in_array($mime, $kind === 'comment'
                ? ['image/jpeg', 'image/png', 'image/webp']
                : ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true),
            'video' => in_array($mime, ['video/mp4', 'video/quicktime', 'video/webm', 'video/avi', 'video/x-msvideo', 'video/mpeg', 'video/x-m4v', 'video/3gpp', 'video/3gpp2', 'video/x-matroska'], true),
            'audio' => in_array($mime, ['audio/aac', 'audio/mp4', 'audio/mpeg', 'audio/mp3', 'audio/ogg', 'audio/webm', 'audio/wav', 'audio/x-m4a', 'audio/x-wav', 'video/webm'], true),
            'document' => in_array($mime, ['application/pdf', 'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/vnd.ms-powerpoint', 'application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'text/plain', 'application/zip', 'application/x-zip-compressed', 'application/x-rar-compressed', 'application/vnd.rar'], true),
        };
        if (! $allowedMime) {
            throw new RuntimeException('Unsupported publication media type.');
        }

        $extension = strtolower(pathinfo((string) $item->name, PATHINFO_EXTENSION) ?: ($item->type === 'image' ? 'jpg' : 'mp4'));
        if (! preg_match('/\A[a-z0-9]{2,8}\z/', $extension)) {
            $extension = $item->type === 'image' ? 'jpg' : 'mp4';
        }

        $imageDimensions = null;
        if ($kind === 'chat' && in_array($item->type, ['image', 'video', 'document'], true)) {
            $header = $this->attachmentHeader($sourceDisk, $sourcePath);
            $detected = (new \finfo(FILEINFO_MIME_TYPE))->buffer($header);
            $compatible = match ($extension) {
                'mp4', 'm4v', 'mov', '3gp', '3g2' => ['video/mp4', 'video/x-m4v', 'video/quicktime', 'video/3gpp', 'video/3gpp2'],
                'avi' => ['video/x-msvideo', 'video/avi'],
                'mkv', 'webm' => ['video/x-matroska', 'video/webm'],
                'doc', 'xls', 'ppt' => [$mime, 'application/x-ole-storage', 'application/CDFV2'],
                'docx', 'xlsx', 'pptx' => [$mime, 'application/zip'],
                'zip' => ['application/zip', 'application/x-zip-compressed'],
                'rar' => ['application/vnd.rar', 'application/x-rar', 'application/x-rar-compressed'],
                default => [$mime],
            };
            if (!in_array($detected, $compatible, true)) {
                throw new InvalidChatAttachment(InvalidChatAttachment::MESSAGE);
            }
            if ($item->type === 'image') {
                $imageDimensions = @getimagesizefromstring($header);
                if (!$imageDimensions) throw new InvalidChatAttachment(InvalidChatAttachment::MESSAGE);
            }
        }

        $prefix = $this->finalPrefix($publication->getKey(), $item->getKey(), $item->generation);
        $output = $this->r2->publishUploadedObject($sourcePath, $prefix, $extension, $mime, $sourceDisk);
        $metadata = [
            'provider' => 'r2',
            'temp_disk' => $sourceDisk,
            'temp_path' => $sourcePath,
            'final_disk' => $output['disk'],
            'upload_state' => 'uploaded',
            'upload_progress' => 100,
            'upload_completed_at' => now()->toIso8601String(),
            'processing_state' => 'processed',
            'processing_progress' => 100,
            'processing_mode' => 'original_direct',
            'background_processing_state' => 'skipped',
            'background_processing_progress' => 100,
            'original_size' => $declaredSize,
            'optimized_size' => null,
            'optimization_ratio' => null,
        ];

        $duration = (float) data_get($item->metadata, 'duration_seconds', data_get($item->metadata, 'seconds', 0));
        $width = (int) data_get($item->metadata, 'width', data_get($item->metadata, 'dimensions.width', 0));
        $height = (int) data_get($item->metadata, 'height', data_get($item->metadata, 'dimensions.height', 0));
        // The picker can report display dimensions after applying EXIF rotation.
        if ($imageDimensions && !($width === $imageDimensions[1] && $height === $imageDimensions[0])) {
            [$width, $height] = $imageDimensions;
        }
        if ($duration > 0) {
            $metadata['duration'] = parse_duration((int) floor($duration));
            $metadata['duration_seconds'] = $duration;
        }
        if ($width > 0 && $height > 0) {
            $metadata['dimensions'] = ['width' => $width, 'height' => $height];
            $metadata['aspect_ratio'] = round($width / $height, 6);
            $metadata['is_portrait'] = $width < $height;
            if ($item->type === 'image') {
                $metadata['orientation'] = $width === $height ? 'square' : ($width < $height ? 'portrait' : 'landscape');
            }
        }

        if ($item->type === 'video') {
            $metadata['playback_state'] = 'processing';
            foreach (['container_mime', 'video_codec', 'audio_codec', 'rotation', 'coded_width', 'coded_height', 'display_width', 'display_height'] as $key) {
                if (array_key_exists($key, (array) $item->metadata)) $metadata[$key] = data_get($item->metadata, $key);
            }
        }

        $output = [
            'source_path' => $output['path'],
            'disk' => $output['disk'],
            'extension' => $extension,
            'mime' => $mime,
            'size' => $output['size'],
            'metadata' => $metadata,
        ];

        if ($item->type === 'video' || ($kind === 'chat' && $item->type === 'image')) {
            $poster = app(VideoPosterStorageService::class)->store(
                data_get($item->metadata, 'thumbnail_data_url'),
                $output['disk'],
                $prefix,
                ['publication_item_id' => $item->id],
            );
            if ($poster) {
                $output = array_merge($output, $poster);
            }
        }

        return $output;
    }

    private function attachmentHeader(string $diskName, string $path): string
    {
        $disk = Storage::disk($diskName);
        $limit = 256 * 1024;
        if ($disk instanceof AwsS3V3Adapter) {
            $object = $disk->getClient()->getObject([
                'Bucket' => config("filesystems.disks.$diskName.bucket"),
                'Key' => $disk->path($path),
                'Range' => 'bytes=0-'.($limit - 1),
            ]);

            try {
                return $object['Body']->read($limit);
            } finally {
                $object['Body']->close();
            }
        }

        $stream = $disk->readStream($path);
        if (!is_resource($stream)) throw new RuntimeException('Unable to read uploaded attachment.');
        try {
            return stream_get_contents($stream, $limit) ?: '';
        } finally {
            fclose($stream);
        }
    }

    private function finalPrefix(mixed $publicationId, mixed $itemId, mixed $generation): string
    {
        foreach ([$publicationId, $itemId, $generation] as $segment) {
            if (! is_scalar($segment) || ! preg_match('/\A[a-zA-Z0-9_-]+\z/', (string) $segment)) {
                throw new RuntimeException('Invalid publication media output identity.');
            }
        }

        return "uploads/publications/{$publicationId}/{$itemId}/{$generation}";
    }
}
