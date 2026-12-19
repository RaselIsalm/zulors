<?php

namespace App\Services\Filesystem\Upload;

use Exception;
use Illuminate\Support\Str;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use App\Services\Filesystem\FFMpeg\FFMpegService;
use App\Traits\Services\Filesystem\ThrowsFFMpegExceptions;
use App\Traits\Services\Filesystem\ThrowsUploadExceptions;
use App\Services\Filesystem\Abstract\AbstractUploadService;

class VideoUploadService extends AbstractUploadService
{
    use ThrowsUploadExceptions, ThrowsFFMpegExceptions;

    protected $ffmpegService;
    public string $videoDefaultExtension = 'mp4';
    private string $videoTemporaryLocation = 'tmp/videos';

    public function __construct(FFMpegService $ffmpegService)
    {
        $this->ffmpegService = $ffmpegService;
    }

    public function setDefaultExtension(string $extension)
    {
        $this->videoDefaultExtension = $extension;

        return $this;
    }

    public function upload(string $videoFileLocalPath)
    {
        try {
            $videoPath = $this->determineStoragePath($this->videoDefaultExtension);
            $videoStream = fopen($videoFileLocalPath, 'rb');

            if (! is_resource($videoStream)) {
                $this->makeUploadException("Processed video source ({$videoFileLocalPath}) could not be opened.");
            }

            try {
                $resultState = Storage::disk($this->storageDisk)->put($videoPath, $videoStream, $this->getUploadOptions());
            } finally {
                fclose($videoStream);
            }

            if (! $resultState) {
                $this->makeUploadException("Processed video uploading to disk ({$this->storageDisk}) failed.");
            }

            unlink($videoFileLocalPath);

            return [
                'disk' => $this->storageDisk,
                'video_path' => $videoPath,
                'video_size' => Storage::disk($this->storageDisk)->size($videoPath)
            ];
        }

        catch(Exception $e) {
            $this->makeUploadException($e->getMessage());
        }
    }

    public function getFFMpeg()
    {
        return $this->ffmpegService->getFFMpeg();
    }

    public function validateVideoSource(string $localPath): void
    {
        $size = filesize(storage_local_path($localPath));
        if(! $size || $size > (int) config('media.uploads.video.max_bytes', 1073741824)) {
            throw new Exception('Video exceeds the upload size limit or is empty.');
        }

        $duration = (float) $this->getVideoDuration($localPath);
        $dimensions = $this->getVideoDimensions($localPath);
        if($duration <= 0 || $duration > (int) config('media.uploads.video.max_duration_seconds', 600)
            || empty($dimensions['width']) || empty($dimensions['height'])) {
            throw new Exception('Invalid video or video duration exceeds the allowed limit.');
        }
    }

    public function validateCanonicalStoryMp4(string $localPath): array
    {
        $this->validateVideoSource($localPath);

        $absolutePath = storage_local_path($localPath);
        $probe = $this->getFFProbe();
        $formatName = strtolower((string) $probe->format($absolutePath)->get('format_name', ''));
        $videoStream = $probe->streams($absolutePath)->videos()->first();
        $audioStream = $probe->streams($absolutePath)->audios()->first();
        $videoCodec = strtolower((string) $videoStream?->get('codec_name', ''));
        $audioCodec = strtolower((string) $audioStream?->get('codec_name', ''));

        if(! preg_match('/(?:^|,)mp4(?:,|$)/', $formatName) || $videoCodec !== 'h264'
            || ($audioStream && $audioCodec !== 'aac')) {
            throw new Exception('The processed Story video is not a compatible H.264/AAC MP4.');
        }

        return [
            'container' => 'mp4',
            'video_codec' => $videoCodec,
            'audio_codec' => $audioStream ? $audioCodec : null,
        ];
    }

    public function getFFProbe()
    {
        return $this->ffmpegService->getFFProbe();
    }

    public function tempSaveLocally(UploadedFile $videoFile): array
    {
        $videoTempPath = null;

        try {
            $this->ensureLocalTemporaryDirectory();

            $videoTempPath = Storage::disk('local')->putFile($this->videoTemporaryLocation, $videoFile);

            if (! $videoTempPath) {
                $this->makeUploadException('Video upload on disk (local) failed.');
            }

            $videoOriginalDuration = $this->getVideoDuration($videoTempPath);
            $videoDimensions = $this->getVideoDimensions($videoTempPath);

            return [
                'disk' => $this->storageDisk,
                'video_path' => $videoTempPath,
                'duration' => parse_duration(intval($videoOriginalDuration)),
                'seconds' => intval($videoOriginalDuration),
                'dimensions' => $videoDimensions,
                'aspect_ratio' => $this->aspectRatio($videoDimensions),
                'is_portrait' => $this->isPortrait($videoDimensions),
            ];
        }

        catch(Exception $e) {
            if($videoTempPath && Storage::disk('local')->exists($videoTempPath)) {
                Storage::disk('local')->delete($videoTempPath);
            }

            $this->makeUploadException($e->getMessage());
        }
    }

    public function getVideoDuration(string $videoLocalPath)
    {
        $retries = 5;

        try {
            return retry($retries, function() use ($videoLocalPath) {
                $ffprobe = $this->getFFProbe();
                $videoLocalAbsolutePath = storage_local_path($videoLocalPath);

                if (! file_exists($videoLocalAbsolutePath)) {
                    $this->makeFFMpegException("The video file does not exist at location: {$videoLocalAbsolutePath}");
                }

                $durationInSeconds = $ffprobe->format($videoLocalAbsolutePath)->get('duration');
                $durationInSeconds = (is_numeric($durationInSeconds)) ? $durationInSeconds : 0;

                return $durationInSeconds;

            }, 1000);
        }

        catch (Exception $e) {
            $this->makeFFMpegException("FFprobe failed to get video duration after {$retries} attempts. {$e->getMessage()}");
        }
    }

    public function getVideoDimensions(string $videoLocalPath): array
    {
        $retries = 5;

        try {
            return retry($retries, function() use ($videoLocalPath) {
                $videoLocalAbsolutePath = is_file($videoLocalPath)
                    ? $videoLocalPath
                    : storage_local_path($videoLocalPath);

                if(! file_exists($videoLocalAbsolutePath)) {
                    $this->makeFFMpegException("The video file does not exist at location: {$videoLocalAbsolutePath}");
                }

                $stream = $this->getFFProbe()->streams($videoLocalAbsolutePath)->videos()->first();

                if(empty($stream)) {
                    return [
                        'width' => 0,
                        'height' => 0,
                    ];
                }

                $dimensions = $stream->getDimensions();
                $width = max(0, (int) $dimensions->getWidth());
                $height = max(0, (int) $dimensions->getHeight());
                $rotation = null;

                foreach ((array) $stream->get('side_data_list', []) as $sideData) {
                    if (is_array($sideData) && is_numeric($sideData['rotation'] ?? null)) {
                        $rotation = (float) $sideData['rotation'];
                        break;
                    }
                }

                if ($rotation === null) {
                    $tags = (array) $stream->get('tags', []);
                    $rotation = is_numeric($tags['rotate'] ?? null) ? (float) $tags['rotate'] : 0.0;
                }

                if (((int) round($rotation / 90)) % 2 !== 0) {
                    [$width, $height] = [$height, $width];
                }

                return [
                    'width' => $width,
                    'height' => $height,
                ];
            }, 1000);
        }
        catch (Exception $e) {
            $this->makeFFMpegException("FFprobe failed to get video dimensions after {$retries} attempts. {$e->getMessage()}");
        }
    }

    public function generateVideoTemporaryFilePath($videoExtension = null)
    {
        $this->ensureLocalTemporaryDirectory();

        $uuid = Str::uuid();

        return "$this->videoTemporaryLocation/{$uuid}.{$videoExtension}";
    }

    private function ensureLocalTemporaryDirectory(): void
    {
        $directory = storage_local_path($this->videoTemporaryLocation);

        if(! is_dir($directory)) {
            @mkdir($directory, 0775, true);
        }

        if(is_dir($directory) && ! is_writable($directory)) {
            @chmod($directory, 0775);
        }

        if(! is_dir($directory) || ! is_writable($directory)) {
            $this->makeUploadException("Video temporary directory is not writable: {$directory}");
        }
    }

    private function getUploadOptions(): array
    {
        $options = [
            'visibility' => 'public',
            'ContentType' => 'video/mp4',
        ];

        if($cacheControl = config('media.cache.control')) {
            $options['CacheControl'] = $cacheControl;
        }

        return $options;
    }

    private function aspectRatio(array $dimensions): ?float
    {
        $width = (int) ($dimensions['width'] ?? 0);
        $height = (int) ($dimensions['height'] ?? 0);

        return ($width > 0 && $height > 0) ? round($width / $height, 6) : null;
    }

    private function isPortrait(array $dimensions): bool
    {
        $width = (int) ($dimensions['width'] ?? 0);
        $height = (int) ($dimensions['height'] ?? 0);

        return $width > 0 && $height > 0 && $width < $height;
    }
}
