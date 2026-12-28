<?php

namespace App\Jobs\User\Chat;

use App\Events\User\Chat\MessageMediaReadyEvent;
use App\Models\{Media, Message};
use App\Services\Filesystem\FFMpeg\FFMpegService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\{DB, Storage};
use Symfony\Component\Process\Process;

// A separate, bounded queue prevents a Stream/HLS backlog from delaying chat.
// Original files remain intact; only the derived playback asset is replaced.
final class PrepareChatPlayback implements ShouldQueue
{
    use Queueable;
    public int $tries = 3;
    public int $timeout = 1200;
    public function __construct(public int $mediaId)
    {
        $this->onConnection(config('chat.playback.connection', 'redis-chat'));
        $this->onQueue('chat-media');
    }
    public function backoff(): array { return [30, 120]; }
    public function middleware(): array { return [(new WithoutOverlapping('chat-playback:'.$this->mediaId))->releaseAfter(30)->expireAfter(1260)]; }

    public function handle(FFMpegService $tools): void
    {
        $media = Media::with('mediaable')->find($this->mediaId);
        if (! $media || ! $media->mediaable instanceof Message || $media->mediaable->is_deleted
            || ! in_array($media->type->value, ['video', 'audio'], true)
            || data_get($media->metadata, 'chat_compatibility.state') === 'ready') return;
        if (! app(\App\Services\Features\FeatureRolloutService::class)->enabled('messenger_playback', $media->mediaable->user_id)) {
            $this->state($media, ['state' => 'paused']);
            return;
        }
        $directory = storage_path('app/tmp/chat-playback');
        if (! is_dir($directory)) mkdir($directory, 0775, true);
        $input = tempnam($directory, 'source-');
        $video = $media->type->isVideo();
        $output = $input.($video ? '.mp4' : '.mp3');
        $remote = null;
        try {
            $maxBytes = (int) config('chat.playback.max_bytes', 1073741824);
            if ($media->size < 1 || $media->size > $maxBytes || disk_free_space($directory) < $media->size * 3 + 268435456) {
                throw new \RuntimeException('Playback preparation exceeds the available processing budget.');
            }
            $this->state($media, ['state' => 'processing', 'started_at' => now()->toIso8601String()]);
            $source = Storage::disk($media->disk)->readStream($media->source_path);
            if (! is_resource($source)) throw new \RuntimeException('Cannot read chat media.');
            $target = fopen($input, 'wb');
            try { $size = stream_copy_to_stream($source, $target, $maxBytes + 1); }
            finally { fclose($source); fclose($target); }
            if ($size !== (int) $media->size) throw new \RuntimeException('Chat media size changed.');
            $probe = new Process([$tools->binaryPath('ffprobe'), '-v', 'error', '-show_format', '-show_streams', '-of', 'json', $input]);
            $probe->setTimeout(30)->mustRun();
            $info = json_decode($probe->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            $duration = (float) data_get($info, 'format.duration', 0);
            if ($duration <= 0 || $duration > ($video ? (int) config('media.uploads.video.max_duration_seconds', 600) : 3600)) {
                throw new \RuntimeException('Chat media duration exceeds the processing limit.');
            }
            $arguments = [$tools->binaryPath('ffmpeg'), '-nostdin', '-hide_banner', '-loglevel', 'error', '-y', '-i', $input,
                '-threads', (string) max(1, min(4, (int) config('media.processing.ffmpeg_threads', 2)))];
            $arguments = array_merge($arguments, $video ? [
                '-map', '0:v:0', '-map', '0:a:0?', '-vf', "scale=w='min(1280,iw)':h='min(1280,ih)':force_original_aspect_ratio=decrease:force_divisible_by=2,setsar=1",
                '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '23', '-pix_fmt', 'yuv420p', '-c:a', 'aac', '-b:a', '128k', '-movflags', '+faststart',
            ] : ['-map', '0:a:0', '-vn', '-c:a', 'libmp3lame', '-b:a', '96k']);
            $process = new Process([...$arguments, '-map_metadata', '-1', '-fs', (string) $maxBytes, $output]);
            $process->setTimeout(1100)->mustRun();
            if (! is_file($output) || filesize($output) < 1 || filesize($output) > $maxBytes) throw new \RuntimeException('Playback preparation did not produce a valid asset.');
            $remote = 'uploads/chats/playback/'.$media->id.'/'.bin2hex(random_bytes(8)).($video ? '.mp4' : '.mp3');
            $stream = fopen($output, 'rb');
            try {
                if (! Storage::disk($media->disk)->put($remote, $stream, ['ContentType' => $video ? 'video/mp4' : 'audio/mpeg'])) throw new \RuntimeException('Cannot publish chat playback.');
            } finally { fclose($stream); }
            DB::transaction(function () use ($media, $remote, $video, $duration): void {
                $locked = Media::lockForUpdate()->find($media->id);
                if (! $locked || ! $locked->mediaable instanceof Message || $locked->mediaable->is_deleted) throw new \RuntimeException('Chat media was deleted during preparation.');
                if (!$video) {
                    $metadata = $locked->metadata ?? [];
                    $seconds = max(1, (int) round($duration));
                    $metadata['duration_seconds'] = $duration;
                    $metadata['duration'] = ['hours' => intdiv($seconds, 3600), 'minutes' => intdiv($seconds % 3600, 60), 'seconds' => $seconds % 60];
                    $locked->metadata = $metadata;
                }
                $this->state($locked, ['state' => 'ready', 'path' => $remote, 'disk' => $media->disk, 'mime' => $video ? 'video/mp4' : 'audio/mpeg', 'ready_at' => now()->toIso8601String()]);
                event(new MessageMediaReadyEvent($locked->mediaable));
            });
            $remote = null; // DB now owns the derived object.
        } catch (\Throwable $error) {
            if ($remote) Storage::disk($media->disk)->delete($remote);
            if ($fresh = $media->fresh()) $this->state($fresh, ['state' => 'retry', 'error' => 'Playback preparation will be retried.']);
            throw $error;
        } finally { @unlink($input); @unlink($output); }
    }

    private function state(Media $media, array $state): void
    {
        $metadata = $media->metadata ?? [];
        $metadata['chat_compatibility'] = array_merge($metadata['chat_compatibility'] ?? [], $state, ['updated_at' => now()->toIso8601String()]);
        $media->update(['metadata' => $metadata]);
    }

    public function failed(?\Throwable $error): void
    {
        if ($media = Media::find($this->mediaId)) $this->state($media, ['state' => 'failed', 'error' => 'This file may require downloading to play on your device.']);
    }
}
