<?php

namespace Tests\Feature;

use App\Constants\Filesystem;
use App\Enums\Media\MediaStatus;
use App\Enums\Story\StoryPrivacy;
use App\Enums\Story\StoryStatus;
use App\Enums\Story\StoryType;
use App\Enums\User\UserStatus;
use App\Jobs\User\Story\ProcessStoryVideo;
use App\Jobs\User\Timeline\GeneratePostVideoHls;
use App\Models\Story;
use App\Models\User;
use App\Services\Filesystem\Upload\ImageUploadService;
use App\Services\Filesystem\Upload\VideoThumbnailService;
use App\Services\Filesystem\Upload\VideoUploadService;
use App\Services\Filesystem\Base64Image\Base64ImageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class StoryVideoPipelineTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Support\CreatesVideoFixture;

    public function test_direct_only_story_blocks_fallback_and_unavailable_direct_creation(): void
    {
        config(['media.uploads.video.direct_only' => true, 'media.cloudflare.r2.direct_upload_enabled' => false]);
        $this->actingAs($this->createUser('strict-story-owner'))->withoutMiddleware();
        $this->postJson('/api/story/editor/media/upload', [
            'media_file' => UploadedFile::fake()->create('clip.mp4', 10, 'video/mp4'),
        ])->assertStatus(409)->assertJsonPath('code', 'direct_upload_required');
        $this->postJson('/api/story/editor/media/video/direct/create', ['size' => 1024])
            ->assertStatus(503)->assertJsonPath('code', 'direct_upload_unavailable');
        $this->assertDatabaseCount('media', 0);
    }

    public function test_story_worker_transcodes_r2_source_and_deletes_original(): void
    {
        Queue::fake();
        config(['media.stories_hls.enabled' => true]);
        $original = $this->createVideoFixture();
        $story = $this->createStory($this->createUser('story-worker-owner'));
        $frame = $story->frames()->create([
            'status' => StoryStatus::PROCESSING, 'type' => StoryType::VIDEO, 'privacy' => StoryPrivacy::ALL,
            'duration_seconds' => 2, 'meta' => ['video' => ['duration_seconds' => 2, 'clip_start_seconds' => 1]],
        ]);
        $media = $frame->media()->create($original);
        (new ProcessStoryVideo($frame))->handle();
        $this->assertOptimizedVideo($media, $original);
        $this->assertSame(['width' => 320, 'height' => 180], data_get($media->refresh()->metadata, 'dimensions'));
        $this->assertSame('mp4', data_get($media->refresh()->metadata, 'container'));
        $this->assertSame('h264', data_get($media->refresh()->metadata, 'video_codec'));
        $this->assertTrue(app(\App\Services\Media\CanonicalVideoPlaybackPolicy::class)->isReady($media->refresh()));
        $thumbnailInfo = getimagesize(\Illuminate\Support\Facades\Storage::disk('r2_final')->path($media->thumbnail_path));
        $this->assertSame([320, 180], [$thumbnailInfo[0], $thumbnailInfo[1]]);
        $this->assertSame(StoryStatus::ACTIVE, $frame->refresh()->status);
        Queue::assertPushed(GeneratePostVideoHls::class, fn (GeneratePostVideoHls $job): bool =>
            $job->mediaId === (int) $media->id
        );
        $path = $media->source_path;
        (new ProcessStoryVideo($frame))->handle();
        $this->assertSame($path, $media->refresh()->source_path);
    }

    public function test_legacy_story_upload_rejects_video_bytes_at_the_api_server(): void
    {
        $owner = $this->createUser('story-r2-owner');
        $this->actingAs($owner)->withoutMiddleware()->post('/api/story/editor/media/upload', [
            'media_file' => UploadedFile::fake()->create('story-video.mp4', 1024, 'video/mp4'),
        ])->assertStatus(409)->assertJsonPath('code', 'direct_upload_required');

        $this->assertDatabaseCount('media', 0);
    }

    public function test_failed_story_upload_without_thumbnail_can_be_replaced_and_deleted(): void
    {
        \Illuminate\Support\Facades\Storage::fake('r2_temp');
        \Illuminate\Support\Facades\Storage::fake('r2_final');
        $service = new class extends \Tests\Support\FakeR2DirectUploadService {
            public array $aborted = [];

            public function abortMultipartUpload(string $path, string $uploadId, ?string $disk = null): void
            {
                $this->aborted[] = $path;
            }
        };
        app()->instance(\App\Services\Media\Cloudflare\R2DirectUploadService::class, $service);
        $this->actingAs($this->createUser('story-retry-owner'))->withoutMiddleware();
        $payload = ['name' => 'sample.mp4', 'size' => 1024, 'duration_seconds' => 10, 'mime' => 'video/mp4', 'extension' => 'mp4'];
        $first = $this->postJson('/api/story/editor/media/video/direct/create', $payload)->assertOk()->json('data');
        $this->postJson('/api/story/editor/media/video/direct/progress', [
            'media_id' => $first['media_id'], 'uid' => $first['uid'], 'upload_progress' => 0, 'upload_state' => 'failed',
        ])->assertOk();

        $second = $this->postJson('/api/story/editor/media/video/direct/create', $payload)->assertOk()->json('data');
        $this->assertNotSame($first['media_id'], $second['media_id']);
        $this->assertDatabaseMissing('media', ['id' => $first['media_id']]);
        $this->assertSame([$first['uid']], $service->aborted);

        $this->deleteJson('/api/story/editor/media/delete')->assertOk();
        $this->deleteJson('/api/story/editor/media/delete')->assertOk();
        $this->assertDatabaseMissing('media', ['id' => $second['media_id']]);
        $this->assertSame([$first['uid'], $second['uid']], $service->aborted);
    }

    public function test_story_video_create_retry_resumes_the_same_upload_session(): void
    {
        \Illuminate\Support\Facades\Storage::fake('r2_temp');
        \Illuminate\Support\Facades\Storage::fake('r2_final');
        $service = new class extends \Tests\Support\FakeR2DirectUploadService {
            public int $created = 0;

            public function createVideoUpload(array $fileData = []): array
            {
                $this->created++;
                return parent::createVideoUpload($fileData);
            }

            public function refreshPublicationUpload(array $upload): array
            {
                foreach($upload['parts'] as &$part) $part['upload_url'] = 'https://r2.example.test/refreshed-part';
                unset($part);
                $upload['expires_at'] = now()->addHour()->toIso8601String();
                $upload['upload_concurrency'] = 3;
                return $upload;
            }
        };
        app()->instance(\App\Services\Media\Cloudflare\R2DirectUploadService::class, $service);
        $this->actingAs($this->createUser('story-session-retry-owner'))->withoutMiddleware();
        $payload = [
            'name' => 'sample.mp4', 'size' => 1024, 'duration_seconds' => 10,
            'mime' => 'video/mp4', 'extension' => 'mp4',
            'upload_request_id' => (string) Str::uuid(),
        ];

        $first = $this->postJson('/api/story/editor/media/video/direct/create', $payload)->assertOk()->json('data');
        $retry = $this->postJson('/api/story/editor/media/video/direct/create', $payload)->assertOk()->json('data');

        $this->assertSame($first['media_id'], $retry['media_id']);
        $this->assertSame($first['uid'], $retry['uid']);
        $this->assertSame('https://r2.example.test/refreshed-part', $retry['parts'][0]['upload_url']);
        $this->assertSame(1, $service->created);
        $this->assertDatabaseCount('media', 1);
        $media = \App\Models\Media::findOrFail($first['media_id']);
        $metadata = $media->metadata;
        unset($metadata['upload_request_id']);
        $media->metadata = $metadata;
        $media->save();
        $legacyRetry = $this->postJson('/api/story/editor/media/video/direct/create', [
            ...$payload, 'upload_request_id' => (string) Str::uuid(),
        ])->assertOk()->json('data');
        $this->assertSame($first['media_id'], $legacyRetry['media_id']);
        $this->postJson('/api/story/editor/media/video/direct/create', [
            ...$payload, 'upload_request_id' => (string) Str::uuid(),
        ])->assertUnprocessable();
    }

    public function test_story_publish_keeps_uploaded_r2_video_private_until_verified_processing_finishes(): void
    {
        Queue::fake();

        config([
            'filesystems.disks.r2_temp' => ['driver' => 'local', 'root' => storage_path('app/testing/r2-temp'), 'enabled' => true],
            'filesystems.disks.r2_final' => ['driver' => 'local', 'root' => storage_path('app/testing/r2-final'), 'enabled' => true],
        ]);

        $owner = $this->createUser('story-publish-r2-owner');
        $story = $this->createStory($owner);
        $frame = $story->frames()->create([
            'content' => null,
            'status' => StoryStatus::DRAFT,
            'type' => StoryType::VIDEO,
            'privacy' => StoryPrivacy::ALL,
            'views_count' => 0,
            'is_highlight' => false,
            'duration_seconds' => 10,
            'meta' => [
                'video' => [
                    'duration_seconds' => 10,
                    'original_duration_seconds' => 18,
                    'clip_start_seconds' => 0,
                    'clip_end_seconds' => 10,
                ],
            ],
            'created_at' => now(),
            'expires_at' => null,
        ]);

        $frame->media()->create([
            'source_path' => 'uploads/stories/raw_videos/story-upload.mp4',
            'thumbnail_path' => 'uploads/stories/video_thumbnails/story-thumb.webp',
            'type' => \App\Enums\Media\MediaType::VIDEO,
            'status' => MediaStatus::PROCESSED,
            'disk' => 'r2_final',
            'thumbnail_disk' => 'r2_final',
            'extension' => 'mp4',
            'mime' => 'video/mp4',
            'size' => 345678,
            'thumbnail_size' => 12345,
            'metadata' => [
                'provider' => 'r2',
                'upload_state' => 'uploaded',
                'processing_state' => 'processed',
                'processing_mode' => 'original_direct',
                'background_processing_state' => 'skipped',
                'temp_disk' => 'r2_temp',
                'final_disk' => 'r2_final',
            ],
        ]);

        $this->actingAs($owner)
            ->withoutMiddleware()
            ->postJson('/api/story/editor/create', [
                'content' => 'Queued story video',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', StoryStatus::PROCESSING->value);

        $frame->refresh();
        $media = $frame->media()->firstOrFail();

        $this->assertSame(StoryStatus::PROCESSING, $frame->status);
        $this->assertSame(MediaStatus::PROCESSED, $media->status);
        $this->assertSame('queued', data_get($media->metadata, 'processing_state'));
        $this->assertSame(1, data_get($media->metadata, 'processing_progress'));
        $this->assertSame('queued', data_get($media->metadata, 'background_processing_state'));
        $this->assertSame('original_direct', data_get($media->metadata, 'processing_mode'));
        $this->assertSame(1, data_get($media->metadata, 'background_processing_progress'));
        $this->assertFalse(data_get($media->metadata, 'instant_publish'));

        Queue::assertPushed(ProcessStoryVideo::class);
    }

    public function test_story_direct_upload_stays_processing_and_hides_raw_video_until_verified_mp4_is_ready(): void
    {
        Queue::fake();
        \Illuminate\Support\Facades\Storage::fake('r2_temp');
        \Illuminate\Support\Facades\Storage::fake('r2_final');
        config(['filesystems.disks.r2_final.enabled' => true]);
        app()->instance(\App\Services\Media\Cloudflare\R2DirectUploadService::class, new \Tests\Support\FakeR2DirectUploadService());
        $owner = $this->createUser('story-direct-owner');
        $this->actingAs($owner)->withoutMiddleware();
        $created = $this->postJson('/api/story/editor/media/video/direct/create', [
            'name' => 'sample.mp4', 'size' => 1024, 'duration_seconds' => 10,
            'mime' => 'video/mp4', 'extension' => 'mp4',
            'story_music_category' => 'reel',
        ])->assertOk()->assertJsonPath('data.direct_upload', true);
        $this->assertNull($created->json('data.source_url'));
        $this->assertNull($created->json('data.preview_url'));
        $upload = $created->json('data');
        $identity = ['media_id' => $upload['media_id'], 'uid' => $upload['uid'], 'upload_id' => $upload['upload_id']];
        $this->postJson('/api/story/editor/create', [])->assertUnprocessable();
        $this->postJson('/api/story/editor/media/video/direct/complete', $identity)->assertUnprocessable();
        \Illuminate\Support\Facades\Storage::disk('r2_temp')->put($upload['uid'], str_repeat('x', 1024));
        $poster = imagecreatetruecolor(32, 32);
        ob_start();
        imagejpeg($poster, null, 68);
        $posterBytes = ob_get_clean();
        imagedestroy($poster);
        $completion = $identity + [
            'parts' => [['part_number' => 1, 'etag' => 'test']],
            'thumbnail_data_url' => 'data:image/jpeg;base64,'.base64_encode($posterBytes),
        ];
        $failNextSave = true;
        \App\Models\Media::updating(static function ($media) use ($upload, &$failNextSave): void {
            if ($failNextSave && $media->id === $upload['media_id'] && data_get($media->metadata, 'upload_state') === 'uploaded') {
                $failNextSave = false;
                throw new \RuntimeException('Simulated failure recording the completed upload');
            }
        });

        $this->postJson('/api/story/editor/media/video/direct/complete', $completion)->assertServerError();
        \Illuminate\Support\Facades\Storage::disk('r2_temp')->assertExists($upload['uid']);

        $completed = $this->postJson('/api/story/editor/media/video/direct/complete', $completion)->assertOk()
            ->assertJsonPath('data.metadata.upload_state', 'uploaded')
            ->assertJsonPath('data.metadata.processing_state', 'queued');
        $this->assertNull($completed->json('data.source_url'));
        $this->assertFalse($completed->json('data.playback_ready'));
        \Illuminate\Support\Facades\Storage::disk('r2_temp')->assertMissing($upload['uid']);
        $this->postJson('/api/story/editor/media/video/direct/complete', $completion)
            ->assertOk()->assertJsonPath('data.id', $upload['media_id']);
        $this->postJson('/api/story/editor/media/video/direct/progress', $identity + ['upload_progress' => 50, 'upload_state' => 'uploading'])
            ->assertOk()->assertJsonPath('data.metadata.upload_state', 'uploaded');
        Queue::assertNothingPushed();
        $this->postJson('/api/story/editor/create', ['content' => 'Ready to process'])
            ->assertOk()
            ->assertJsonPath('data.status', StoryStatus::PROCESSING->value)
            ->assertJsonPath('data.can_open', true)
            ->assertJsonPath('data.progress.stage', 'uploaded');
        Queue::assertPushed(ProcessStoryVideo::class);
        $story = $owner->fresh()->story;
        $media = $story->frames()->with('media')->firstOrFail()->media->firstOrFail();
        \Illuminate\Support\Facades\Storage::disk('r2_final')->assertExists($media->source_path);
        \Illuminate\Support\Facades\Storage::disk('r2_final')->assertExists($media->thumbnail_path);
        $this->assertSame('image/jpeg', getimagesizefromstring(\Illuminate\Support\Facades\Storage::disk('r2_final')->get($media->thumbnail_path))['mime']);

        $viewerPayload = $this->getJson("/api/stories/stories/{$story->story_uuid}")
            ->assertOk()
            ->assertJsonPath('data.0.relations.frames.0.status', StoryStatus::PROCESSING->value)
            ->assertJsonPath('data.0.relations.frames.0.media.status', MediaStatus::PROCESSED->value)
            ->json('data.0.relations.frames.0');

        $this->assertNull($viewerPayload['media']['source_url']);
        $this->assertFalse($viewerPayload['media']['playback_ready']);
        $this->assertSame('processing', data_get($viewerPayload, 'media.metadata.playback_state'));
        $this->assertSame('queued', data_get($viewerPayload, 'media.metadata.background_processing_state'));
        $this->assertFalse(data_get($viewerPayload, 'media.metadata.instant_publish'));
    }

    private function createStory(User $user): Story
    {
        return Story::query()->create([
            'story_uuid' => (string) Str::uuid(),
            'user_id' => $user->id,
            'updated_at' => now(),
        ]);
    }

    private function createUser(string $username): User
    {
        return User::query()->create([
            'first_name' => 'Story',
            'last_name' => 'Pipeline',
            'username' => $username,
            'caption' => '@' . $username,
            'email' => "{$username}@example.test",
            'phone' => '',
            'website' => '',
            'bio' => '',
            'country' => null,
            'city' => null,
            'birth_day' => null,
            'birth_month' => null,
            'birth_year' => null,
            'age' => null,
            'gender' => 'male',
            'last_active' => now()->timestamp,
            'language' => 'en',
            'avatar' => null,
            'cover' => null,
            'verified' => false,
            'tips' => [],
            'email_verified_at' => now(),
            'password' => Hash::make('password'),
            'role' => 'user',
            'theme' => 'light',
            'publications_count' => 0,
            'followers_count' => 0,
            'following_count' => 0,
            'status' => UserStatus::ACTIVE,
            'type' => 'author',
        ]);
    }

    private function makeTempFile(string $name, string $contents): string
    {
        $path = sys_get_temp_dir() . '/' . Str::uuid() . '-' . $name;
        file_put_contents($path, $contents);

        return $path;
    }
}
