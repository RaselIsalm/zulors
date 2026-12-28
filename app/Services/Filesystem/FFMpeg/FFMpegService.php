<?php

namespace App\Services\Filesystem\FFMpeg;

use FFMpeg\FFMpeg;
use FFMpeg\FFProbe;

class FFMpegService
{
    protected $ffmpeg;
    protected $ffprobe;

    public function __construct()
    {
        $this->initializeFFmpeg();
    }

    /**
     * Initialize FFmpeg and FFprobe instances with configuration.
     *
     * @return void
     * @throws RuntimeException
     */
    private function initializeFFmpeg()
    {

        ini_set('memory_limit', '512M');

        $ffmpegPath = $this->resolveBinaryPath(config('ffmpeg.ffmpeg_path'), 'ffmpeg');
        $ffprobePath = $this->resolveBinaryPath(config('ffmpeg.ffprobe_path'), 'ffprobe');
        $temporaryDirectory = $this->resolveTemporaryDirectory(config('ffmpeg.temporary_directory'));
        
        $this->ffmpeg = FFMpeg::create([
            'ffmpeg.binaries' => $ffmpegPath,
            'ffprobe.binaries' => $ffprobePath,
            'timeout' => config('ffmpeg.timeout') ?: 3600,
            'ffmpeg.threads' => max(1, (int) config('media.processing.ffmpeg_threads', 2)),
            'temporary_directory' => $temporaryDirectory
        ]);

        $this->ffprobe = FFProbe::create([
            'ffprobe.binaries' => $ffprobePath
        ]);

        $this->ffmpeg->setFFProbe($this->ffprobe);
    }

    private function resolveBinaryPath(?string $configuredPath, string $binaryName): string
    {
        $configuredPath = trim((string) $configuredPath);
        $pathFromEnvironment = $this->resolveBinaryFromEnvironment($binaryName);

        if(
            $configuredPath &&
            is_executable($configuredPath) &&
            ! $this->shouldPreferSystemBinary($configuredPath, $pathFromEnvironment)
        ) {
            return $configuredPath;
        }

        if($pathFromEnvironment && is_executable($pathFromEnvironment)) {
            return $pathFromEnvironment;
        }

        if($configuredPath && is_executable($configuredPath)) {
            return $configuredPath;
        }

        $bundledPaths = [
            storage_path("app/bin/ffmpeg-linux-amd64/{$binaryName}"),
            storage_path("app/bin/ffmpeg-darwin-x64/{$binaryName}"),
        ];

        foreach($bundledPaths as $bundledPath) {
            if(is_executable($bundledPath)) {
                return $bundledPath;
            }
        }

        return (string) $configuredPath;
    }

    private function resolveBinaryFromEnvironment(string $binaryName): string
    {
        return trim((string) shell_exec('command -v ' . escapeshellarg($binaryName) . ' 2>/dev/null'));
    }

    private function shouldPreferSystemBinary(string $configuredPath, string $pathFromEnvironment): bool
    {
        return $pathFromEnvironment &&
            str_contains($configuredPath, storage_path('app/bin/ffmpeg-linux-amd64'));
    }

    private function resolveTemporaryDirectory(?string $configuredDirectory): string
    {
        if($configuredDirectory && is_dir($configuredDirectory) && is_writable($configuredDirectory)) {
            return $configuredDirectory;
        }

        $fallbackDirectory = storage_path('app/tmp/ffmpeg');

        if(! is_dir($fallbackDirectory)) {
            @mkdir($fallbackDirectory, 0775, true);
        }

        if(is_dir($fallbackDirectory) && ! is_writable($fallbackDirectory)) {
            @chmod($fallbackDirectory, 0775);
        }

        return $fallbackDirectory;
    }

    /**
     * Get the FFmpeg instance.
     *
     * @return FFMpeg
     */
    public function getFFMpeg()
    {
        return $this->ffmpeg;
    }

    /**
     * Get the FFprobe instance.
     *
     * @return FFProbe
     */
    public function getFFProbe()
    {
        return $this->ffprobe;
    }

    public function binaryPath(string $name): string
    {
        if (! in_array($name, ['ffmpeg', 'ffprobe'], true)) throw new \InvalidArgumentException('Unknown media tool.');
        return $this->resolveBinaryPath(config('ffmpeg.'.$name.'_path'), $name);
    }
}
