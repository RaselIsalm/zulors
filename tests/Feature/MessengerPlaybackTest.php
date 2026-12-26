<?php

namespace Tests\Feature;

use App\Actions\Chat\MessageGlobalDeleteAction;
use App\Http\Resources\User\Media\MediaResource;
use App\Jobs\User\Chat\PrepareChatPlayback;
use App\Models\ChatChange;
use App\Services\Filesystem\FFMpeg\FFMpegService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;
use Tests\Concerns\CreatesMessengerFixtures;
use Tests\TestCase;

class MessengerPlaybackTest extends TestCase
{
    use RefreshDatabase, CreatesMessengerFixtures;

    private function tools(): FFMpegService
    {
        $ffmpeg = trim((string) shell_exec('command -v ffmpeg'));
        $ffprobe = trim((string) shell_exec('command -v ffprobe'));
        if (! is_executable($ffmpeg) || ! is_executable($ffprobe)) $this->markTestSkipped('FFmpeg and FFprobe are required for real codec verification.');
        config(['ffmpeg.ffmpeg_path' => $ffmpeg, 'ffmpeg.ffprobe_path' => $ffprobe]);
        app()->forgetInstance(FFMpegService::class);
        return app(FFMpegService::class);
    }

    public function test_webm_becomes_compatible_mp4_preserves_portrait_and_keeps_original_and_forwarded_references(): void
    {
        $tools = $this->tools();
        [$owner, , $chat] = $this->messengerConversation();
        Storage::fake('public');
        $local = tempnam(sys_get_temp_dir(), 'chat-webm-').'.webm';
        try {
            (new Process([$tools->binaryPath('ffmpeg'), '-y', '-v', 'error', '-f', 'lavfi', '-i', 'testsrc2=size=180x320:rate=12',
                '-f', 'lavfi', '-i', 'sine=frequency=440', '-t', '0.5', '-c:v', 'libvpx-vp9', '-c:a', 'libopus', '-threads', '1', $local]))->setTimeout(30)->mustRun();
            Storage::disk('public')->put('original.webm', file_get_contents($local));
            $message = $chat->messages()->create(['user_id' => $owner->id, 'chat_uuid' => $chat->chat_id, 'type' => 'video',
                'participant_id' => $chat->participants()->where('user_id', $owner->id)->value('id')]);
            $media = $message->media()->create(['source_path' => 'original.webm', 'disk' => 'public', 'mime' => 'video/webm',
                'extension' => 'webm', 'type' => 'video', 'status' => 'processed', 'size' => filesize($local),
                'metadata' => ['provider' => 'r2', 'dimensions' => ['width' => 180, 'height' => 320], 'chat_compatibility' => ['state' => 'queued']]]);
            (new PrepareChatPlayback($media->id))->handle($tools);
            $media->refresh();
            $derived = data_get($media->metadata, 'chat_compatibility.path');
            $this->assertSame('ready', data_get($media->metadata, 'chat_compatibility.state'));
            $this->assertSame('original.webm', $media->source_path);
            $this->assertSame(file_get_contents($local), Storage::disk('public')->get('original.webm'));
            $this->assertSame(1, ChatChange::where('kind', 'chat.media.ready')->count());
            $probe = $tools->getFFProbe()->streams(Storage::disk('public')->path($derived));
            $this->assertSame('h264', $probe->videos()->first()->get('codec_name'));
            $this->assertSame('aac', $probe->audios()->first()->get('codec_name'));
            $this->assertSame(180, $probe->videos()->first()->get('width'));
            $this->assertSame(320, $probe->videos()->first()->get('height'));
            $resource = MediaResource::make($media)->resolve();
            $this->assertStringContainsString($derived, $resource['playback_url']);
            $this->assertStringContainsString('original.webm', $resource['source_url']);
            $forward = $chat->messages()->create(['user_id' => $owner->id, 'chat_uuid' => $chat->chat_id, 'type' => 'video',
                'participant_id' => $message->participant_id]);
            $forward->media()->create($media->only(['source_path', 'disk', 'mime', 'extension', 'type', 'status', 'size', 'metadata']));
            (new MessageGlobalDeleteAction($message->fresh('media')))->execute();
            Storage::disk('public')->assertExists($derived);
            (new MessageGlobalDeleteAction($forward->fresh('media')))->execute();
            Storage::disk('public')->assertMissing($derived);
        } finally { @unlink($local); }
    }

    public function test_audio_has_mp3_fallback_and_processing_failure_retains_downloadable_original(): void
    {
        $tools = $this->tools();
        [$owner, , $chat] = $this->messengerConversation();
        Storage::fake('public');
        $local = tempnam(sys_get_temp_dir(), 'chat-audio-').'.ogg';
        try {
            (new Process([$tools->binaryPath('ffmpeg'), '-y', '-v', 'error', '-f', 'lavfi', '-i', 'sine=frequency=440',
                '-t', '0.5', '-c:a', 'libopus', $local]))->setTimeout(30)->mustRun();
            Storage::disk('public')->put('original.ogg', file_get_contents($local));
            $message = $chat->messages()->create(['user_id' => $owner->id, 'chat_uuid' => $chat->chat_id, 'type' => 'audio',
                'participant_id' => $chat->participants()->where('user_id', $owner->id)->value('id')]);
            $media = $message->media()->create(['source_path' => 'original.ogg', 'disk' => 'public', 'mime' => 'audio/ogg',
                'extension' => 'ogg', 'type' => 'audio', 'status' => 'processed', 'size' => filesize($local), 'metadata' => ['chat_compatibility' => ['state' => 'queued']]]);
            (new PrepareChatPlayback($media->id))->handle($tools);
            $media->refresh();
            $derived = data_get($media->metadata, 'chat_compatibility.path');
            $this->assertSame('mp3', $tools->getFFProbe()->streams(Storage::disk('public')->path($derived))->audios()->first()->get('codec_name'));
            $this->assertGreaterThan(0, $media->metadata['duration_seconds']);
            $this->assertSame(1, $media->metadata['duration']['seconds']);
            $this->assertStringContainsString('.mp3', MediaResource::make($media)->resolve()['preview_url']);
            config(['chat.playback.max_bytes' => 1]);
            $media->update(['metadata' => ['chat_compatibility' => ['state' => 'queued']]]);
            $job = new PrepareChatPlayback($media->id);
            try { $job->handle($tools); $this->fail('Processing budget must be enforced.'); }
            catch (\RuntimeException $error) { $job->failed($error); }
            Storage::disk('public')->assertExists('original.ogg');
            $this->assertSame('failed', MediaResource::make($media->fresh())->resolve()['compatibility_state']);
        } finally { @unlink($local); }
    }
}
