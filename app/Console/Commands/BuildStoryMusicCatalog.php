<?php

namespace App\Console\Commands;

use App\Services\Filesystem\FFMpeg\FFMpegService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class BuildStoryMusicCatalog extends Command
{
    protected $signature = 'story-music:catalog
        {--source-dir=storage/app/story-music-library/sources : Folder to scan recursively}
        {--output=storage/app/story-music-library/music_catalog.generated.csv : New CSV path}
        {--source= : Shared source name}
        {--source-url= : Shared source URL}
        {--license-type= : Shared license type if it applies to the entire folder}
        {--license-url= : Shared license URL}
        {--recognize : Send a short sample of unidentified audio to AudD}';

    protected $description = 'Read a folder of audio into a searchable Story Music import catalog';

    public function handle(): int
    {
        $sourceDir = $this->absolutePath((string) $this->option('source-dir'));
        $output = $this->absolutePath((string) $this->option('output'));
        $reviewOutput = dirname($output) . '/' . pathinfo($output, PATHINFO_FILENAME) . '.review.csv';
        $source = trim((string) $this->option('source'));
        $sourceUrl = trim((string) $this->option('source-url'));
        $licenseType = strtolower(trim((string) $this->option('license-type')));
        $licenseUrl = trim((string) $this->option('license-url'));
        $recognize = (bool) $this->option('recognize');
        $token = $recognize ? (string) config('story_music.catalog.audd_token') : '';

        if(! is_dir($sourceDir)) {
            $this->error("Source directory not found: {$sourceDir}");
            return self::FAILURE;
        }

        if(file_exists($output) || file_exists($reviewOutput)) {
            $this->error('The catalog or review CSV already exists. Choose a new --output path.');
            return self::FAILURE;
        }

        if($licenseType !== '' && ! in_array($licenseType, config('story_music.license_types'), true)) {
            $this->error("Unsupported license type: {$licenseType}");
            return self::FAILURE;
        }

        if($recognize && $token === '') {
            $this->error('Set STORY_MUSIC_AUDD_TOKEN to use --recognize.');
            return self::FAILURE;
        }

        $files = collect(File::allFiles($sourceDir))
            ->filter(fn ($file) => ! $file->isLink() && in_array(strtolower($file->getExtension()), ['mp3', 'm4a', 'aac', 'flac', 'wav', 'ogg', 'oga', 'opus', 'webm'], true))
            ->sortBy(fn ($file) => $file->getRelativePathname(), SORT_STRING);

        if($files->isEmpty()) {
            $this->error('No supported audio files found. Extract ZIP files before scanning.');
            return self::FAILURE;
        }

        try {
            $ffmpeg = app(FFMpegService::class);
        }
        catch (Throwable) {
            $this->error('FFmpeg and FFprobe are required. Install them or check the configured paths.');
            return self::FAILURE;
        }

        $headers = ['slug', 'title', 'artist', 'source', 'source_url', 'license_url', 'license_type', 'audio_file', 'duration_seconds', 'genre', 'tags', 'metadata_source'];
        $rows = [];
        $review = [];
        $seen = [];
        $duplicates = 0;
        $this->info("Scanning {$files->count()} audio files.");

        foreach($files as $file) {
            $path = $file->getPathname();
            $relativePath = $file->getRelativePathname();
            $name = $file->getBasename('.' . $file->getExtension());

            try {
                $hash = hash_file('sha256', $path);
                if($hash === false) {
                    throw new RuntimeException('Unable to read audio file.');
                }

                if(isset($seen[$hash])) {
                    $duplicates++;
                    continue;
                }

                $probe = $ffmpeg->getFFProbe();
                $stream = $probe->streams($path)->audios()->first();
                if($stream === null) {
                    throw new RuntimeException('File contains no audio stream.');
                }

                $format = $probe->format($path);
                $tags = array_merge(array_change_key_case($stream->get('tags', [])), array_change_key_case($format->get('tags', [])));
                $duration = (float) $format->get('duration', $stream->get('duration', 0));
                [$fileTitle, $fileArtist] = $this->filenameMetadata($name);
                $title = $this->usableTitle((string) ($tags['title'] ?? ''));
                $metadataSource = $title !== '' ? 'file tags' : 'filename';
                $title = $title ?: $fileTitle;
                $artist = trim((string) ($tags['artist'] ?? '')) ?: $fileArtist;
                $album = trim((string) ($tags['album'] ?? ''));

                if($title === '' && $token !== '') {
                    try {
                        $match = $this->recognize($ffmpeg, $path, $duration, $token);
                        $title = $this->usableTitle((string) ($match['title'] ?? ''));
                        $artist = trim((string) ($match['artist'] ?? '')) ?: $artist;
                        $album = trim((string) ($match['album'] ?? '')) ?: $album;
                        $metadataSource = 'AudD';
                    }
                    catch (Throwable) {
                        $this->warn('AudD lookup failed. Continuing with local metadata for the rest of the batch.');
                        $review[] = [$relativePath, 'Audio recognition request failed'];
                        $token = '';
                        continue;
                    }
                }

                if($title === '') {
                    $review[] = [$relativePath, 'No usable song title found'];
                    continue;
                }

                $keywords = array_filter([$album, $fileTitle, $fileArtist, $tags['language'] ?? '', ...explode(DIRECTORY_SEPARATOR, $file->getRelativePath())]);
                $rows[] = [
                    'audio-' . $hash, mb_substr($title, 0, 255), mb_substr($artist, 0, 255), $source,
                    $sourceUrl, $licenseUrl, $licenseType, $relativePath, $duration > 0 ? max(1, (int) round($duration)) : '',
                    mb_substr((string) ($tags['genre'] ?? ''), 0, 255), implode('|', array_unique($keywords)), $metadataSource,
                ];
                $seen[$hash] = true;
            }
            catch (Throwable) {
                $review[] = [$relativePath, 'Audio file could not be read or probed'];
            }
        }

        try {
            File::ensureDirectoryExists(dirname($output));
            $this->writeCsv($output, $headers, $rows);
            if($review !== []) {
                $this->writeCsv($reviewOutput, ['audio_file', 'reason'], $review);
                $this->warn('Review ' . count($review) . " file(s) listed in {$reviewOutput}.");
            }
        }
        catch (RuntimeException $error) {
            $this->error($error->getMessage());
            return self::FAILURE;
        }

        if(in_array('', [$source, $sourceUrl, $licenseType, $licenseUrl], true)) {
            $this->warn('Fill in the source and license columns before importing the catalog.');
        }

        $this->info('Cataloged ' . count($rows) . " track(s) and skipped {$duplicates} identical file(s): {$output}");

        return $rows === [] ? self::FAILURE : self::SUCCESS;
    }

    private function filenameMetadata(string $name): array
    {
        $name = str_replace('_', ' ', $name);
        $name = (string) preg_replace('/^\d{1,3}\s*[.\-–—]\s*(?=\pL)/u', '', $name);
        $parts = preg_split('/\s+[-–—]\s+/u', $name, 2);

        return count($parts) === 2
            ? [$this->usableTitle($parts[1]), trim($parts[0])]
            : [$this->usableTitle($name), ''];
    }

    private function usableTitle(string $value): string
    {
        $title = trim($value);

        return preg_match('/\pL/u', $title) && ! preg_match('/^(?:unknown|untitled|original audio|audio|track|song|file|recording|download|vid|aud|img)[\s_-]*\d*$/i', $title)
            ? $title
            : '';
    }

    private function recognize(FFMpegService $ffmpeg, string $path, float $duration, string $token): array
    {
        $samplePath = tempnam(sys_get_temp_dir(), 'zulors-music-');
        if($samplePath === false) {
            throw new RuntimeException('Unable to create audio sample.');
        }

        $sample = null;
        try {
            $offset = min(30, max(0, (int) $duration - 10));
            $ffmpeg->getFFMpeg()->getFFMpegDriver()->command([
                '-y', '-ss', (string) $offset, '-i', $path, '-t', '10', '-map', '0:a:0',
                '-ac', '1', '-b:a', '64k', '-f', 'mp3', $samplePath,
            ]);
            $sample = fopen($samplePath, 'rb');
            if($sample === false) {
                throw new RuntimeException('Unable to read audio sample.');
            }

            $response = Http::timeout(20)
                ->attach('file', $sample, 'sample.mp3')
                ->post('https://api.audd.io/', ['api_token' => $token]);

            if(! $response->successful() || $response->json('status') !== 'success') {
                throw new RuntimeException('AudD did not complete the request.');
            }

            return (array) $response->json('result');
        }
        finally {
            if(is_resource($sample)) {
                fclose($sample);
            }
            unlink($samplePath);
        }
    }

    private function writeCsv(string $path, array $headers, array $rows): void
    {
        $stream = @fopen($path, 'x');
        if($stream === false) {
            throw new RuntimeException("Cannot create CSV: {$path}");
        }

        try {
            foreach([$headers, ...$rows] as $row) {
                if(fputcsv($stream, $row, escape: '') === false) {
                    throw new RuntimeException("Cannot write CSV: {$path}");
                }
            }
        }
        catch (RuntimeException $error) {
            fclose($stream);
            unlink($path);
            throw $error;
        }

        fclose($stream);
    }

    private function absolutePath(string $path): string
    {
        return str_starts_with($path, DIRECTORY_SEPARATOR) ? $path : base_path($path);
    }
}
