<?php

namespace Tests\Feature;

use App\Enums\Media\MediaStatus;
use App\Enums\Media\MediaType as MediaKind;
use App\Enums\Media\MediaVisibility;
use App\Enums\Post\PostStatus;
use App\Enums\Post\PostType;
use App\Enums\User\FollowStatus;
use App\Enums\User\UserRole;
use App\Enums\User\UserStatus;
use App\Enums\User\UserType;
use App\Events\User\Timeline\MediaUpdatedEvent;
use App\Events\User\Timeline\MediaProcessedEvent;
use App\Events\User\Timeline\PublicTimelinePostCreatedEvent;
use App\Jobs\User\Timeline\ConvertAndCompressPostVideo;
use App\Models\Block;
use App\Models\Follow;
use App\Models\Mute;
use App\Models\Post;
use App\Models\User;
use App\Services\Filesystem\Stats\StorageMetricsService;
use App\Services\Media\Cloudflare\CloudflareStreamService;
use App\Services\Media\Cloudflare\R2DirectUploadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TimelineDataIntegrityTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Support\CreatesVideoFixture;

    public function test_video_uploads_are_direct_only_by_default(): void
    {
        $this->assertTrue(config('media.uploads.video.direct_only'));
        $this->assertTrue(config('media.publications.enabled'));
    }

    public function test_direct_only_post_rejects_server_uploads_and_fails_closed_when_unavailable(): void
    {
        config(['media.uploads.video.direct_only' => true, 'media.cloudflare.r2.direct_upload_enabled' => false]);
        $this->instance(\App\Services\Filesystem\FFMpeg\FFMpegService::class, \Mockery::mock(\App\Services\Filesystem\FFMpeg\FFMpegService::class));
        $this->instance(\App\Services\Filesystem\Upload\VideoUploadService::class, \Mockery::mock(\App\Services\Filesystem\Upload\VideoUploadService::class));
        $this->instance(\App\Services\Filesystem\Upload\VideoThumbnailService::class, \Mockery::mock(\App\Services\Filesystem\Upload\VideoThumbnailService::class));
        $this->actingAs($this->createUser('direct-only-owner'))->withoutMiddleware();
        foreach(['upload', 'direct/raw', 'direct/part'] as $endpoint) {
            $response = $this->postJson('/api/post/editor/media/video/' . $endpoint);
            $this->assertContains($response->status(), [409, 410]);
            $response->assertJsonPath('code', 'direct_upload_required');
        }
        $this->postJson('/api/post/editor/media/video/direct/create', ['size' => 1024])
            ->assertStatus(503)->assertJsonPath('code', 'direct_upload_unavailable');
        $this->assertDatabaseCount('media', 0);
        $this->assertDatabaseCount('posts', 0);
    }

    public function test_direct_only_mode_removes_raw_and_part_proxy_budgets(): void
    {
        config(['media.uploads.video.direct_only' => true, 'media.cloudflare.r2.raw_fallback_max_mb' => 64,
            'media.cloudflare.r2.part_fallback_max_mb' => 16]);
        $service = new R2DirectUploadService();
        foreach(['rawFallbackMaxBytes', 'partFallbackMaxBytes'] as $name) {
            $method = new \ReflectionMethod($service, $name);
            $method->setAccessible(true);
            $this->assertSame(0, $method->invoke($service));
        }
        config(['media.uploads.video.direct_only' => false]);
        $this->assertSame(0, $method->invoke($service));
    }

    public function test_direct_only_mode_still_accepts_post_direct_creation(): void
    {
        config(['media.uploads.video.direct_only' => true, 'media.cloudflare.stream.enabled' => false]);
        app()->instance(R2DirectUploadService::class, new \Tests\Support\FakeR2DirectUploadService());
        $this->actingAs($this->createUser('direct-ready-owner'))->withoutMiddleware();
        $this->postJson('/api/post/editor/media/video/direct/create', [
            'size' => 1024, 'duration_seconds' => 1, 'mime' => 'video/mp4', 'extension' => 'mp4',
            'story_music_category' => 'reel',
        ])
            ->assertOk()->assertJsonPath('data.direct_upload', true);
        $this->assertDatabaseHas('media', ['disk' => 'r2_temp']);
    }

    public function test_ffmpeg_failure_retains_original_and_retry_can_publish(): void
    {
        Event::fake([MediaUpdatedEvent::class, MediaProcessedEvent::class, PublicTimelinePostCreatedEvent::class]);
        $original = $this->createVideoFixture();
        app()->instance(R2DirectUploadService::class, new \Tests\Support\FakeR2DirectUploadService());
        $owner = $this->createUser('ffmpeg-retry-owner');
        $post = $this->createPost($owner, 'Retry video', null, ['status' => PostStatus::PROCESSING_VIDEO, 'type' => PostType::VIDEO]);
        $media = $post->media()->create($original);
        $serviceClass = \App\Services\Filesystem\Upload\VideoUploadService::class;
        $realService = app($serviceClass);
        $brokenService = \Mockery::mock($serviceClass, [app(\App\Services\Filesystem\FFMpeg\FFMpegService::class)])->makePartial();
        $brokenService->shouldReceive('getFFMpeg')->once()->andThrow(new \RuntimeException('Simulated FFmpeg failure'));
        app()->instance($serviceClass, $brokenService);
        try {
            (new ConvertAndCompressPostVideo($post))->handle(app(R2DirectUploadService::class));
            $this->fail('The FFmpeg error must reach the queue worker.');
        }
        catch (\RuntimeException $e) {
            $this->assertSame('Simulated FFmpeg failure', $e->getMessage());
        }
        $this->assertSame(MediaStatus::FAILED, $media->refresh()->status);
        $this->assertNull($media->source_url);
        \Illuminate\Support\Facades\Storage::disk('r2_temp')->assertExists($original['source_path']);
        \Illuminate\Support\Facades\Storage::disk('r2_final')->assertDirectoryEmpty('/');
        app()->instance($serviceClass, $realService);
        (new ConvertAndCompressPostVideo($post))->handle(app(R2DirectUploadService::class));
        $this->assertOptimizedVideo($media, $original);
    }

    public function test_legacy_post_image_upload_rejects_vps_media_body(): void
    {
        $owner = $this->createUser('legacy-image-upload-owner');
        $this->actingAs($owner)->withoutMiddleware();
        foreach(['jpg', 'png'] as $extension) {
            $this->post('/api/post/editor/media/image/upload', [
                'image' => \Illuminate\Http\UploadedFile::fake()->image('sample.' . $extension, 320, 240),
            ])->assertStatus(409)->assertJsonPath('code', 'direct_upload_required');
        }
        $this->assertDatabaseCount('media', 0);
        $this->assertDatabaseCount('posts', 0);
    }

    public function test_real_ffmpeg_worker_keeps_an_exact_original_archive_and_optimizes_playback_video(): void
    {
        $binary = (new \Symfony\Component\Process\ExecutableFinder())->find('ffmpeg');
        if(! $binary) $this->markTestSkipped('FFmpeg is required for the media integration test.');
        Event::fake([MediaUpdatedEvent::class, MediaProcessedEvent::class, PublicTimelinePostCreatedEvent::class]);
        \Illuminate\Support\Facades\Storage::fake('r2_temp');
        \Illuminate\Support\Facades\Storage::fake('r2_final');
        app()->instance(R2DirectUploadService::class, new \Tests\Support\FakeR2DirectUploadService());
        $large = getenv('MEDIA_LARGE_FIXTURE_TEST') === '1';
        $source = 'tmp/direct/videos/integration.avi';
        $disk = \Illuminate\Support\Facades\Storage::disk('r2_temp');
        $disk->makeDirectory(dirname($source));
        $process = new \Symfony\Component\Process\Process([
            $binary, '-v', 'error', '-y', '-f', 'lavfi', '-i',
            $large ? 'testsrc2=size=1280x720:rate=60' : 'testsrc2=size=320x180:rate=24',
            '-t', $large ? '7' : '3', '-c:v', 'rawvideo', '-pix_fmt', 'yuv420p', $disk->path($source),
        ]);
        $process->setTimeout(120)->mustRun();
        $originalSize = $disk->size($source);
        $originalSha256 = hash_file('sha256', $disk->path($source));
        if($large) $this->assertGreaterThan(500 * 1024 * 1024, $originalSize);
        $owner = $this->createUser('real-ffmpeg-owner');
        $post = $this->createPost($owner, 'FFmpeg integration', null, ['status' => PostStatus::PROCESSING_VIDEO, 'type' => PostType::VIDEO]);
        $media = $post->media()->create([
            'source_path' => $source, 'type' => MediaKind::VIDEO, 'status' => MediaStatus::PROCESSING,
            'disk' => 'r2_temp', 'thumbnail_disk' => 'r2_final', 'extension' => 'avi', 'mime' => 'video/x-msvideo',
            'size' => $originalSize, 'metadata' => ['provider' => 'r2_direct', 'upload_state' => 'uploaded',
                'temp_disk' => 'r2_temp', 'temp_path' => $source, 'final_disk' => 'r2_final'],
        ]);
        (new ConvertAndCompressPostVideo($post))->handle(app(R2DirectUploadService::class));
        $media->refresh();
        $this->assertSame(MediaStatus::PROCESSED, $media->status);
        $this->assertSame(PostStatus::ACTIVE, $post->refresh()->status);
        $this->assertSame('r2_final', $media->disk);
        $this->assertSame('video/mp4', $media->mime);
        $this->assertStringEndsWith('.webp', $media->thumbnail_path);
        $final = \Illuminate\Support\Facades\Storage::disk('r2_final');
        $final->assertExists([$media->source_path, $media->thumbnail_path]);
        $originalStorage = data_get($media->metadata, 'original_storage');
        $this->assertSame($originalSize, (int) ($originalStorage['size'] ?? 0));
        $final->assertExists($originalStorage['path'] ?? '');
        $this->assertSame($originalSha256, hash_file('sha256', $final->path($originalStorage['path'])));
        $disk->assertMissing($source);
        $this->assertLessThan($originalSize, $final->size($media->source_path));
        $this->assertSame($originalSize, data_get($media->metadata, 'original_size'));
        $this->assertSame($final->size($media->source_path), data_get($media->metadata, 'optimized_size'));
        $beforeRetry = $media->source_path;
        (new ConvertAndCompressPostVideo($post))->handle(app(R2DirectUploadService::class));
        $this->assertSame($beforeRetry, $media->refresh()->source_path);
        if($large) fwrite(STDERR, sprintf("\nLocal large-video verification: original=%d bytes, optimized=%d bytes, temp_deleted=yes\n", $originalSize, $media->size));
    }

    public function test_real_ffmpeg_worker_optimizes_an_instant_published_r2_original(): void
    {
        $binary = (new \Symfony\Component\Process\ExecutableFinder())->find('ffmpeg');
        if(! $binary) $this->markTestSkipped('FFmpeg is required for the media integration test.');
        Event::fake([MediaUpdatedEvent::class, MediaProcessedEvent::class, PublicTimelinePostCreatedEvent::class]);
        $original = $this->createVideoFixture();
        $sourceDisk = \Illuminate\Support\Facades\Storage::disk('r2_temp');
        $finalDisk = \Illuminate\Support\Facades\Storage::disk('r2_final');
        $publishedPath = 'uploads/publications/test/instant-original.avi';
        $finalDisk->put($publishedPath, $sourceDisk->get($original['source_path']));
        $sourceDisk->delete($original['source_path']);
        app()->instance(R2DirectUploadService::class, new \Tests\Support\FakeR2DirectUploadService());
        $owner = $this->createUser('instant-r2-optimization-owner');
        $post = $this->createPost($owner, 'Instant published R2 video', null, [
            'status' => PostStatus::ACTIVE,
            'type' => PostType::VIDEO,
        ]);
        $media = $post->media()->create([
            'source_path' => $publishedPath,
            'type' => MediaKind::VIDEO,
            'status' => MediaStatus::PROCESSED,
            'disk' => 'r2_final',
            'thumbnail_disk' => 'r2_final',
            'extension' => 'avi',
            'mime' => 'video/x-msvideo',
            'size' => $original['size'],
            'metadata' => [
                'provider' => 'r2',
                'upload_state' => 'uploaded',
                'playback_readiness' => 'canonical_mp4',
                'processing_mode' => 'original_direct',
                'final_disk' => 'r2_final',
                'original_size' => $original['size'],
                'background_processing_state' => 'queued',
            ],
        ]);

        (new ConvertAndCompressPostVideo($post))->handle(app(R2DirectUploadService::class));

        $media->refresh();
        $this->assertSame(MediaStatus::PROCESSED, $media->status);
        $this->assertSame('r2', data_get($media->metadata, 'provider'));
        $this->assertSame('optimized_mp4', data_get($media->metadata, 'processing_mode'));
        $this->assertSame('ready', data_get($media->metadata, 'playback_state'));
        $this->assertNotEmpty(data_get($media->metadata, 'processed_at'));
        $this->assertSame('video/mp4', $media->mime);
        $finalDisk->assertMissing($publishedPath);
        $finalDisk->assertExists($media->source_path);
        $originalStorage = data_get($media->metadata, 'original_storage');
        $finalDisk->assertExists($originalStorage['path']);
        $this->assertSame($original['size'], (int) $originalStorage['size']);
        $this->assertSame(
            data_get($original, 'metadata.fixture_sha256'),
            hash_file('sha256', $finalDisk->path($originalStorage['path']))
        );
        $this->assertLessThan($original['size'], $finalDisk->size($media->source_path));
    }

    public function test_eight_gib_direct_upload_metadata_and_duration_limit_validation(): void
    {
        \Illuminate\Support\Facades\Bus::fake();
        config([
            'media.uploads.video.max_bytes' => 8 * 1024 * 1024 * 1024,
            'media.uploads.video.max_duration_seconds' => 3600,
        ]);
        app()->instance(R2DirectUploadService::class, new \Tests\Support\FakeR2DirectUploadService());
        $owner = $this->createUser('one-gib-direct-owner');
        $this->actingAs($owner)->withoutMiddleware();
        $endpoint = '/api/post/editor/media/video/direct/create';
        $this->postJson($endpoint, ['size' => 8589934593, 'mime' => 'video/mp4', 'extension' => 'mp4'])->assertUnprocessable();
        $this->postJson($endpoint, ['size' => 8589934592, 'duration_seconds' => 3601, 'mime' => 'video/mp4', 'extension' => 'mp4'])->assertUnprocessable();
        $response = $this->postJson($endpoint, [
            'name' => 'large.mp4', 'size' => 8589934592, 'duration_seconds' => 3600,
            'mime' => 'video/mp4', 'extension' => 'mp4',
        ]);
        $response->assertOk()->assertJsonPath('data.direct_upload', true)->assertJsonPath('data.upload_type', 'multipart');
        $this->assertCount(128, $response->json('data.parts'));
        $media = $owner->posts()->where('status', PostStatus::DRAFT)->firstOrFail()->media()->firstOrFail();
        $this->assertSame('r2_temp', $media->disk);
        $this->assertFalse($media->status->isProcessed());
        $this->assertNull($media->source_url);
    }

    public function test_text_post_creation_still_publishes_an_active_post(): void
    {
        $author = $this->createUser('post-create-author');

        $this->actingAs($author)
            ->withoutMiddleware()
            ->postJson('/api/post/editor/create', [
                'content' => 'Phase zero smoke post',
            ])
            ->assertOk()
            ->assertJsonPath('data.content', 'Phase zero smoke post');

        $this->assertDatabaseHas('posts', [
            'user_id' => $author->id,
            'content' => 'Phase zero smoke post',
            'status' => PostStatus::ACTIVE->value,
            'type' => PostType::TEXT->value,
        ]);

        $this->assertDatabaseHas('users', [
            'id' => $author->id,
            'publications_count' => 1,
        ]);
    }

    public function test_video_direct_upload_recovers_empty_stale_media_draft(): void
    {
        $author = $this->createUser('stale-video-draft-author');

        $staleDraft = $this->createPost($author, 'Caption kept during retry', null, [
            'status' => PostStatus::DRAFT,
            'type' => PostType::IMAGE,
        ]);

        app()->instance(R2DirectUploadService::class, new class extends R2DirectUploadService {
            public function isConfigured(): bool
            {
                return true;
            }

            public function createVideoUpload(array $fileData = []): array
            {
                return [
                    'provider' => 'r2_temp',
                    'uid' => 'tmp/direct/videos/test-video.mp4',
                    'path' => 'tmp/direct/videos/test-video.mp4',
                    'disk' => 'local',
                    'final_disk' => 'public',
                    'upload_url' => 'https://uploads.example.test/test-video.mp4',
                    'upload_method' => 'PUT',
                    'upload_type' => 'raw',
                    'upload_headers' => [],
                    'upload_concurrency' => 4,
                    'upload_stall_timeout_ms' => 300000,
                    'raw_fallback_max_bytes' => 8388608,
                    'part_fallback_max_bytes' => 16777216,
                    'expires_at' => now()->addMinutes(30)->toIso8601String(),
                ];
            }
        });

        $this->actingAs($author)
            ->withoutMiddleware()
            ->postJson('/api/post/editor/media/video/direct/create', [
                'name' => 'clip.mp4',
                'size' => 1024,
                'mime' => 'video/mp4',
                'extension' => 'mp4',
                'width' => 1080,
                'height' => 1920,
                'duration_seconds' => 28,
            ])
            ->assertOk()
            ->assertJsonPath('data.direct_upload', true)
            ->assertJsonPath('data.upload_stall_timeout_ms', 300000)
            ->assertJsonPath('data.raw_fallback_max_bytes', 8388608)
            ->assertJsonPath('data.part_fallback_max_bytes', 16777216)
            ->assertJsonPath('data.media.metadata.dimensions.width', 1080)
            ->assertJsonPath('data.media.metadata.dimensions.height', 1920)
            ->assertJsonPath('data.media.metadata.aspect_ratio', 0.5625)
            ->assertJsonPath('data.media.metadata.is_portrait', true)
            ->assertJsonPath('data.media.metadata.duration_seconds', 28)
            ->assertJsonPath('data.media.type', MediaKind::VIDEO->value);

        $this->assertDatabaseHas('posts', [
            'id' => $staleDraft->id,
            'user_id' => $author->id,
            'content' => 'Caption kept during retry',
            'status' => PostStatus::DRAFT->value,
            'type' => PostType::VIDEO->value,
        ]);

        $this->assertDatabaseHas('media', [
            'mediaable_id' => $staleDraft->id,
            'type' => MediaKind::VIDEO->value,
            'status' => MediaStatus::PROCESSING->value,
            'source_path' => 'tmp/direct/videos/test-video.mp4',
        ]);
    }

    public function test_failed_direct_video_draft_is_cleared_before_retrying_upload(): void
    {
        $author = $this->createUser('failed-video-draft-retry-author');

        $draft = $this->createPost($author, 'Keep this retry caption', null, [
            'status' => PostStatus::DRAFT,
            'type' => PostType::VIDEO,
        ]);

        $failedMedia = $draft->media()->create([
            'source_path' => 'uploads/posts/videos/failed-direct.mp4',
            'type' => MediaKind::VIDEO,
            'status' => MediaStatus::FAILED,
            'disk' => 'r2_final',
            'extension' => 'mp4',
            'mime' => 'video/mp4',
            'size' => 1024,
            'metadata' => [
                'provider' => 'r2_direct',
                'upload_state' => 'failed',
                'upload_progress' => 40,
                'processing_state' => 'failed',
            ],
        ]);

        app()->instance(R2DirectUploadService::class, new class extends R2DirectUploadService {
            public function isConfigured(): bool
            {
                return true;
            }

            public function createVideoUpload(array $fileData = []): array
            {
                return [
                    'provider' => 'r2_direct',
                    'uid' => 'uploads/posts/videos/retry-direct.mp4',
                    'path' => 'uploads/posts/videos/retry-direct.mp4',
                    'disk' => 'r2_final',
                    'final_disk' => 'r2_final',
                    'upload_url' => 'https://uploads.example.test/retry-direct.mp4',
                    'upload_method' => 'PUT',
                    'upload_type' => 'raw',
                    'upload_headers' => [],
                    'upload_concurrency' => 4,
                    'upload_stall_timeout_ms' => 300000,
                    'raw_fallback_max_bytes' => 0,
                    'part_fallback_max_bytes' => 0,
                    'expires_at' => now()->addMinutes(30)->toIso8601String(),
                ];
            }
        });

        $this->actingAs($author)
            ->withoutMiddleware()
            ->postJson('/api/post/editor/media/video/direct/create', [
                'name' => 'retry.mp4',
                'size' => 4096,
                'mime' => 'video/mp4',
                'extension' => 'mp4',
                'duration_seconds' => 15,
            ])
            ->assertOk()
            ->assertJsonPath('data.direct_upload', true)
            ->assertJsonPath('data.part_fallback_max_bytes', 0);

        $this->assertDatabaseMissing('media', [
            'id' => $failedMedia->id,
        ]);

        $draft->refresh();

        $this->assertSame('Keep this retry caption', $draft->content);
        $this->assertSame(PostType::VIDEO, $draft->type);
        $this->assertSame(1, $draft->media()->count());

        $this->assertDatabaseHas('media', [
            'mediaable_id' => $draft->id,
            'type' => MediaKind::VIDEO->value,
            'status' => MediaStatus::PROCESSING->value,
            'source_path' => 'uploads/posts/videos/retry-direct.mp4',
        ]);
    }

    public function test_new_video_uploads_remain_on_r2_even_when_cloudflare_stream_is_enabled(): void
    {
        config()->set('media.cloudflare.stream.prefer_video_direct_uploads', true);
        config()->set('media.cloudflare.stream.basic_upload_max_bytes', 200 * 1024 * 1024);

        $author = $this->createUser('cloudflare-stream-author');

        app()->instance(R2DirectUploadService::class, new class extends R2DirectUploadService {
            public function isConfigured(): bool
            {
                return true;
            }

            public function createVideoUpload(array $fileData = []): array
            {
                return [
                    'provider' => 'r2_direct',
                    'uid' => 'uploads/posts/videos/r2-should-not-win.mp4',
                    'path' => 'uploads/posts/videos/r2-should-not-win.mp4',
                    'disk' => 'r2_final',
                    'final_disk' => 'r2_final',
                    'upload_url' => 'https://uploads.example.test/r2-should-not-win.mp4',
                    'upload_method' => 'PUT',
                    'upload_type' => 'raw',
                    'upload_headers' => [],
                    'expires_at' => now()->addMinutes(30)->toIso8601String(),
                ];
            }
        });

        $streamCounter = (object) ['calls' => 0];
        app()->instance(CloudflareStreamService::class, new class($streamCounter) extends CloudflareStreamService {
            public function __construct(private object $counter) {}

            public function isConfigured(): bool
            {
                return true;
            }

            public function createDirectUpload(array $metadata = []): array
            {
                $this->counter->calls++;
                throw new \RuntimeException('New user video uploads must remain on R2.');
            }
        });

        $this->actingAs($author)
            ->withoutMiddleware()
            ->postJson('/api/post/editor/media/video/direct/create', [
                'name' => 'stream.mp4',
                'size' => 20 * 1024 * 1024,
                'mime' => 'video/mp4',
                'extension' => 'mp4',
            ])
            ->assertOk()
            ->assertJsonPath('data.direct_upload', true)
            ->assertJsonPath('data.provider', 'r2_direct')
            ->assertJsonPath('data.uid', 'uploads/posts/videos/r2-should-not-win.mp4')
            ->assertJsonPath('data.upload_method', 'PUT')
            ->assertJsonPath('data.upload_type', 'raw');

        $this->assertSame(0, $streamCounter->calls);
        $this->assertDatabaseHas('media', [
            'type' => MediaKind::VIDEO->value,
            'disk' => 'r2_final',
            'source_path' => 'uploads/posts/videos/r2-should-not-win.mp4',
        ]);

        $this->assertDatabaseMissing('media', [
            'disk' => 'cloudflare_stream',
        ]);
    }

    public function test_large_videos_stay_on_r2_when_stream_basic_upload_limit_is_exceeded(): void
    {
        config()->set('media.cloudflare.stream.prefer_video_direct_uploads', true);
        config()->set('media.cloudflare.stream.basic_upload_max_bytes', 10);

        $author = $this->createUser('cloudflare-stream-large-video-author');

        app()->instance(R2DirectUploadService::class, new class extends R2DirectUploadService {
            public function isConfigured(): bool
            {
                return true;
            }

            public function createVideoUpload(array $fileData = []): array
            {
                return [
                    'provider' => 'r2_direct',
                    'uid' => 'uploads/posts/videos/r2-large-video.mp4',
                    'path' => 'uploads/posts/videos/r2-large-video.mp4',
                    'disk' => 'r2_final',
                    'final_disk' => 'r2_final',
                    'upload_url' => 'https://uploads.example.test/r2-large-video.mp4',
                    'upload_method' => 'PUT',
                    'upload_type' => 'raw',
                    'upload_headers' => [],
                    'expires_at' => now()->addMinutes(30)->toIso8601String(),
                ];
            }
        });

        app()->instance(CloudflareStreamService::class, new class extends CloudflareStreamService {
            public function isConfigured(): bool
            {
                return true;
            }

            public function createDirectUpload(array $metadata = []): array
            {
                return [
                    'uid' => 'stream-large-video-uid',
                    'upload_url' => 'https://upload.videodelivery.net/direct',
                    'expires_at' => now()->addMinutes(30)->toIso8601String(),
                    'playback' => [],
                ];
            }
        });

        $this->actingAs($author)
            ->withoutMiddleware()
            ->postJson('/api/post/editor/media/video/direct/create', [
                'name' => 'large.mp4',
                'size' => 1024,
                'mime' => 'video/mp4',
                'extension' => 'mp4',
            ])
            ->assertOk()
            ->assertJsonPath('data.direct_upload', true)
            ->assertJsonPath('data.provider', 'r2_direct')
            ->assertJsonPath('data.uid', 'uploads/posts/videos/r2-large-video.mp4');

        $this->assertDatabaseHas('media', [
            'type' => MediaKind::VIDEO->value,
            'disk' => 'r2_final',
            'source_path' => 'uploads/posts/videos/r2-large-video.mp4',
        ]);

        $this->assertDatabaseMissing('media', [
            'source_path' => 'stream-large-video-uid',
        ]);
    }

    public function test_video_policy_disables_r2_part_proxy_fallback(): void
    {
        config()->set('media.cloudflare.r2.multipart_part_size_mb', 16);
        config()->set('media.cloudflare.r2.part_fallback_max_mb', 12);

        $method = new \ReflectionMethod(R2DirectUploadService::class, 'partFallbackMaxBytes');
        $method->setAccessible(true);

        $service = new R2DirectUploadService();

        $this->assertSame(0, $method->invoke($service));
    }

    public function test_r2_direct_upload_stall_timeout_can_be_disabled(): void
    {
        config()->set('media.cloudflare.r2.upload_stall_timeout_seconds', 0);

        $method = new \ReflectionMethod(R2DirectUploadService::class, 'uploadStallTimeoutMs');
        $method->setAccessible(true);

        $service = new R2DirectUploadService();

        $this->assertSame(0, $method->invoke($service));

        config()->set('media.cloudflare.r2.upload_stall_timeout_seconds', 10);

        $this->assertSame(15 * 1000, $method->invoke($service));

        config()->set('media.cloudflare.r2.upload_stall_timeout_seconds', 45);

        $this->assertSame(45 * 1000, $method->invoke($service));
    }

    public function test_r2_direct_final_upload_configuration_cannot_bypass_temp_bucket(): void
    {
        config()->set('media.cloudflare.r2.direct_upload_enabled', true);
        config()->set('media.cloudflare.r2.direct_upload_disk', 'r2_final');
        config()->set('media.cloudflare.r2.final_disk', 'r2_final');
        config()->set('media.cloudflare.r2.temp_disk', 'r2_temp');

        config()->set('filesystems.disks.r2_temp', [
            'enabled' => false,
            'bucket' => null,
            'endpoint' => null,
            'key' => null,
            'secret' => null,
        ]);
        config()->set('filesystems.disks.r2_final', [
            'enabled' => true,
            'bucket' => 'media-final',
            'endpoint' => 'https://account.r2.cloudflarestorage.com',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ]);

        $this->assertFalse((new R2DirectUploadService())->isConfigured());
    }

    public function test_r2_direct_temp_upload_configuration_requires_temp_bucket(): void
    {
        config()->set('media.cloudflare.r2.direct_upload_enabled', true);
        config()->set('media.cloudflare.r2.direct_upload_disk', 'r2_temp');
        config()->set('media.cloudflare.r2.final_disk', 'r2_final');
        config()->set('media.cloudflare.r2.temp_disk', 'r2_temp');

        config()->set('filesystems.disks.r2_final', [
            'enabled' => true,
            'bucket' => 'media-final',
            'endpoint' => 'https://account.r2.cloudflarestorage.com',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ]);
        config()->set('filesystems.disks.r2_temp', [
            'enabled' => false,
            'bucket' => 'media-temp',
            'endpoint' => 'https://account.r2.cloudflarestorage.com',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ]);

        $this->assertFalse((new R2DirectUploadService())->isConfigured());

        config()->set('filesystems.disks.r2_temp.enabled', true);

        $this->assertTrue((new R2DirectUploadService())->isConfigured());
    }

    public function test_storage_metrics_normalize_string_and_blank_media_sizes(): void
    {
        $service = app(StorageMetricsService::class)->setDisk('public');

        $service->incrementPartitionSize('100', MediaKind::IMAGE);
        $service->incrementPartitionSize('', MediaKind::IMAGE);
        $service->decrementPartitionSize('30', MediaKind::IMAGE);
        $service->decrementPartitionSize('', MediaKind::IMAGE);

        $this->assertDatabaseHas('data_stats', [
            'disk' => 'public',
            'media_type' => MediaKind::IMAGE->value,
            'content_size' => 70,
            'content_items' => 0,
        ]);
    }

    public function test_direct_video_progress_can_mark_a_stalled_upload_failed(): void
    {
        $author = $this->createUser('failed-video-upload-author');
        $draft = $this->createPost($author, 'Upload should fail clearly', null, [
            'status' => PostStatus::DRAFT,
            'type' => PostType::VIDEO,
        ]);

        $media = $draft->media()->create([
            'source_path' => 'tmp/direct/videos/stalled-video.mp4',
            'type' => MediaKind::VIDEO,
            'status' => MediaStatus::PROCESSING,
            'disk' => 'local',
            'extension' => 'mp4',
            'mime' => 'video/mp4',
            'size' => 1024,
            'metadata' => [
                'provider' => 'r2_temp',
                'upload_state' => 'uploading',
                'upload_progress' => 50,
                'processing_state' => 'waiting_for_upload',
                'processing_progress' => 0,
            ],
        ]);

        Event::fake([
            MediaUpdatedEvent::class,
        ]);

        $this->actingAs($author)
            ->withoutMiddleware()
            ->postJson('/api/post/editor/media/video/direct/progress', [
                'media_id' => $media->id,
                'uid' => 'tmp/direct/videos/stalled-video.mp4',
                'upload_progress' => 50,
                'upload_state' => 'failed',
            ])
            ->assertOk()
            ->assertJsonPath('data.media.status', MediaStatus::FAILED->value)
            ->assertJsonPath('data.media.metadata.upload_state', 'failed')
            ->assertJsonPath('data.media.metadata.processing_state', 'failed');

        $media->refresh();

        $this->assertSame(MediaStatus::FAILED, $media->status);
        $this->assertSame('failed', data_get($media->metadata, 'upload_state'));
        $this->assertNotEmpty(data_get($media->metadata, 'upload_failed_at'));

        Event::assertDispatched(MediaUpdatedEvent::class);
    }

    public function test_failed_direct_video_draft_returns_video_error_when_publishing_without_text(): void
    {
        $author = $this->createUser('failed-direct-video-publish-author');
        $draft = $this->createPost($author, '', null, [
            'status' => PostStatus::DRAFT,
            'type' => PostType::VIDEO,
        ]);

        $media = $draft->media()->create([
            'source_path' => 'uploads/posts/videos/failed-direct-publish.mp4',
            'type' => MediaKind::VIDEO,
            'status' => MediaStatus::FAILED,
            'disk' => 'r2_final',
            'extension' => 'mp4',
            'mime' => 'video/mp4',
            'size' => 1024,
            'metadata' => [
                'provider' => 'r2_direct',
                'upload_state' => 'failed',
                'upload_progress' => 90,
                'processing_state' => 'failed',
            ],
        ]);

        $this->actingAs($author)
            ->withoutMiddleware()
            ->postJson('/api/post/editor/create', [
                'content' => '',
            ])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Video upload failed. Please remove it and try again.')
            ->assertJsonPath('errors.video.0', 'Video upload failed. Please remove it and try again.');

        $this->assertDatabaseHas('posts', [
            'id' => $draft->id,
            'status' => PostStatus::DRAFT->value,
            'type' => PostType::VIDEO->value,
        ]);

        $this->assertDatabaseHas('media', [
            'id' => $media->id,
            'mediaable_id' => $draft->id,
            'status' => MediaStatus::FAILED->value,
        ]);
    }

    public function test_direct_video_post_cannot_be_published_while_upload_is_still_running(): void
    {
        $author = $this->createUser('direct-video-background-upload-author');
        $draft = $this->createPost($author, 'Background upload caption', null, [
            'status' => PostStatus::DRAFT,
            'type' => PostType::VIDEO,
        ]);

        $draft->media()->create([
            'source_path' => 'uploads/posts/videos/background-upload.mp4',
            'type' => MediaKind::VIDEO,
            'status' => MediaStatus::PROCESSING,
            'disk' => 'r2_final',
            'extension' => 'mp4',
            'mime' => 'video/mp4',
            'size' => 128 * 1024 * 1024,
            'metadata' => [
                'provider' => 'r2_direct',
                'upload_type' => 'multipart',
                'upload_state' => 'uploading',
                'upload_progress' => 35,
                'processing_state' => 'waiting_for_upload',
                'processing_progress' => 0,
                'upload_disk' => 'r2_final',
                'final_disk' => 'r2_final',
            ],
        ]);

        $this->actingAs($author)
            ->withoutMiddleware()
            ->postJson('/api/post/editor/create', [
                'content' => 'Background upload caption',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('video');

        $this->assertDatabaseHas('posts', [
            'id' => $draft->id,
            'user_id' => $author->id,
            'status' => PostStatus::DRAFT->value,
            'type' => PostType::VIDEO->value,
        ]);

        $this->assertDatabaseHas('users', [
            'id' => $author->id,
            'publications_count' => 0,
        ]);
    }

    public function test_missing_r2_source_fails_without_publishing_original(): void
    {
        if(! (new \Symfony\Component\Process\ExecutableFinder())->find('ffprobe')) {
            $this->markTestSkipped('FFprobe is required for this legacy queue-worker integration test.');
        }

        $author = $this->createUser('direct-r2-fast-publish-author');
        $post = $this->createPost($author, 'Fast publish video', null, [
            'status' => PostStatus::PROCESSING_VIDEO,
            'type' => PostType::VIDEO,
        ]);

        $media = $post->media()->create([
            'source_path' => 'tmp/direct/videos/fast-publish.mp4',
            'type' => MediaKind::VIDEO,
            'status' => MediaStatus::PROCESSING,
            'disk' => 'local',
            'extension' => 'mp4',
            'mime' => 'video/mp4',
            'size' => 1024,
            'metadata' => [
                'provider' => 'r2_temp',
                'upload_state' => 'uploaded',
                'upload_progress' => 100,
                'processing_state' => 'queued',
                'processing_progress' => 5,
                'final_disk' => 'public',
            ],
        ]);

        app()->instance(R2DirectUploadService::class, new class extends R2DirectUploadService {
            public function isConfigured(): bool
            {
                return true;
            }

            public function publishUploadedVideo(string $tempPath, string $extension = 'mp4', string $contentType = 'video/mp4', ?string $sourceDisk = null): array
            {
                return [
                    'disk' => 'public',
                    'video_path' => 'uploads/posts/videos/final-fast-publish.mp4',
                    'video_size' => 2048,
                ];
            }
        });

        Event::fake([
            MediaUpdatedEvent::class,
            MediaProcessedEvent::class,
            PublicTimelinePostCreatedEvent::class,
        ]);

        try {
            (new ConvertAndCompressPostVideo($post))->handle(app(R2DirectUploadService::class));
            $this->fail('A missing source must fail processing.');
        }
        catch (\Exception $e) {
            $this->assertStringContainsString('Unable to read the R2 temporary video stream', $e->getMessage());
        }

        $post->refresh();
        $media->refresh();

        $this->assertSame(PostStatus::PROCESSING_VIDEO, $post->status);
        $this->assertSame(MediaStatus::FAILED, $media->status);
        $this->assertSame('local', $media->disk);
        $this->assertSame('tmp/direct/videos/fast-publish.mp4', $media->source_path);
        $this->assertSame('failed', data_get($media->metadata, 'processing_state'));
        $this->assertNull(data_get($media->metadata, 'processing_fallback'));

        Event::assertDispatched(MediaUpdatedEvent::class);
        Event::assertNotDispatched(MediaProcessedEvent::class);
        Event::assertNotDispatched(PublicTimelinePostCreatedEvent::class);
    }

    public function test_direct_r2_multipart_completion_accepts_missing_browser_etags(): void
    {
        \Illuminate\Support\Facades\Bus::fake();
        config([
            'filesystems.disks.r2_final' => [
                'driver' => 'local',
                'root' => storage_path('framework/testing/direct-multipart-media'),
                'url' => '/storage/direct-multipart-media',
                'throw' => false,
            ],
        ]);

        $author = $this->createUser('direct-multipart-empty-etag-author');
        $post = $this->createPost($author, '', null, [
            'status' => PostStatus::DRAFT,
            'type' => PostType::VIDEO,
        ]);

        $media = $post->media()->create([
            'source_path' => 'uploads/posts/videos/direct-multipart.mp4',
            'type' => MediaKind::VIDEO,
            'status' => MediaStatus::PROCESSING,
            'disk' => 'r2_final',
            'extension' => 'mp4',
            'mime' => 'video/mp4',
            'size' => 32 * 1024 * 1024,
            'metadata' => [
                'provider' => 'r2_direct',
                'upload_type' => 'multipart',
                'upload_state' => 'uploading',
                'upload_progress' => 100,
                'upload_id' => 'multipart-upload-id',
                'parts_count' => 2,
                'processing_state' => 'waiting_for_upload',
                'processing_progress' => 0,
                'upload_disk' => 'r2_final',
                'final_disk' => 'r2_final',
            ],
        ]);

        $service = new class extends R2DirectUploadService {
            public int $expectedParts = 0;
            public array $receivedParts = [];

            public function verifyUploadedVideo(string $path, string $disk, int $expectedSize): int
            {
                return $expectedSize;
            }

            public function isConfigured(): bool
            {
                return true;
            }

            public function finalDisk(): string
            {
                return 'r2_final';
            }

            public function uploaded(string $path, ?string $disk = null): bool
            {
                return true;
            }

            public function completeMultipartUpload(string $path, string $uploadId, array $parts, ?string $disk = null, int $expectedParts = 0): void
            {
                $this->receivedParts = $parts;
                $this->expectedParts = $expectedParts;
            }
        };

        app()->instance(R2DirectUploadService::class, $service);

        $this->actingAs($author)
            ->withoutMiddleware()
            ->postJson('/api/post/editor/media/video/direct/complete', [
                'media_id' => $media->id,
                'uid' => $media->source_path,
                'upload_id' => 'multipart-upload-id',
                'parts' => [
                    [
                        'part_number' => 1,
                        'etag' => '',
                    ],
                    [
                        'part_number' => 2,
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.media.status', MediaStatus::PROCESSED->value)
            ->assertJsonPath('data.media.metadata.upload_state', 'uploaded');

        $this->assertSame(2, $service->expectedParts);
        $this->assertCount(2, $service->receivedParts);
        \Illuminate\Support\Facades\Bus::assertDispatched(
            ConvertAndCompressPostVideo::class,
            fn (ConvertAndCompressPostVideo $job): bool => $job->queue === config('media.queues.video_high')
        );
    }

    public function test_canary_final_bucket_direct_video_upload_publishes_but_hides_original_until_canonical_playback(): void
    {
        \Illuminate\Support\Facades\Bus::fake();
        config([
            'filesystems.disks.r2_final' => [
                'driver' => 'local',
                'root' => storage_path('framework/testing/direct-final-media'),
                'url' => '/storage/direct-final-media',
                'throw' => false,
            ],
        ]);

        $author = $this->createUser('direct-final-video-author');
        config(['media.video_playback.canonical_ready_user_ids' => [(string) $author->id]]);
        $post = $this->createPost($author, 'Direct final video', null, [
            'status' => PostStatus::PROCESSING_VIDEO,
            'type' => PostType::VIDEO,
        ]);

        $media = $post->media()->create([
            'source_path' => 'uploads/posts/videos/direct-final.mp4',
            'type' => MediaKind::VIDEO,
            'status' => MediaStatus::PROCESSING,
            'disk' => 'r2_final',
            'extension' => 'mp4',
            'mime' => 'video/mp4',
            'size' => 1024,
            'metadata' => [
                'provider' => 'r2_direct',
                'upload_type' => 'raw',
                'upload_state' => 'uploading',
                'upload_progress' => 100,
                'processing_state' => 'waiting_for_upload',
                'processing_progress' => 0,
                'upload_disk' => 'r2_final',
                'final_disk' => 'r2_final',
            ],
        ]);

        app()->instance(R2DirectUploadService::class, new class extends R2DirectUploadService {
            public function isConfigured(): bool
            {
                return true;
            }

            public function finalDisk(): string
            {
                return 'r2_final';
            }

            public function uploaded(string $path, ?string $disk = null): bool
            {
                return true;
            }

            public function publishUploadedVideo(string $tempPath, string $extension = 'mp4', string $contentType = 'video/mp4', ?string $sourceDisk = null): array
            {
                throw new \RuntimeException('Direct final uploads must not be copied during completion.');
            }

            public function verifyUploadedVideo(string $path, string $disk, int $expectedSize): int
            {
                return $expectedSize;
            }
        });

        Event::fake([
            MediaUpdatedEvent::class,
            MediaProcessedEvent::class,
            PublicTimelinePostCreatedEvent::class,
        ]);

        $this->actingAs($author)
            ->withoutMiddleware()
            ->postJson('/api/post/editor/media/video/direct/complete', [
                'media_id' => $media->id,
                'uid' => $media->source_path,
            ])
            ->assertOk()
            ->assertJsonPath('data.media.status', MediaStatus::PROCESSED->value)
            ->assertJsonPath('data.media.metadata.provider', 'r2')
            ->assertJsonPath('data.media.metadata.processing_state', 'queued')
            ->assertJsonPath('data.media.metadata.playback_state', 'processing')
            ->assertJsonPath('data.media.metadata.playback_readiness', 'canonical_mp4')
            ->assertJsonPath('data.media.metadata.processing_mode', 'original_direct')
            ->assertJsonPath('data.media.playback_ready', false)
            ->assertJsonPath('data.media.source_url', null);

        $post->refresh();
        $media->refresh();

        $this->assertSame(PostStatus::ACTIVE, $post->status);
        $this->assertSame(MediaStatus::PROCESSED, $media->status);
        $this->assertSame('r2_final', $media->disk);
        $this->assertSame('uploads/posts/videos/direct-final.mp4', $media->source_path);
        $this->assertSame(0, data_get($media->metadata, 'processing_progress'));
        $this->assertNull($media->source_url);

        Event::assertDispatched(MediaUpdatedEvent::class);
        Event::assertNotDispatched(MediaProcessedEvent::class);
        Event::assertDispatched(PublicTimelinePostCreatedEvent::class);
        \Illuminate\Support\Facades\Bus::assertDispatched(ConvertAndCompressPostVideo::class);
    }

    public function test_owner_can_edit_processing_video_post_caption(): void
    {
        $author = $this->createUser('processing-video-edit-owner');
        $post = $this->createPost($author, 'Processing caption', null, [
            'status' => PostStatus::PROCESSING_VIDEO,
            'type' => PostType::VIDEO,
        ]);

        $post->media()->create([
            'source_path' => 'tmp/direct/videos/processing-caption.mp4',
            'type' => MediaKind::VIDEO,
            'status' => MediaStatus::PROCESSING,
            'disk' => 'local',
            'extension' => 'mp4',
            'mime' => 'video/mp4',
            'size' => 1024,
            'metadata' => [
                'provider' => 'r2_temp',
                'upload_state' => 'uploaded',
                'upload_progress' => 100,
                'processing_state' => 'queued',
                'processing_progress' => 5,
            ],
        ]);

        $this->actingAs($author)
            ->withoutMiddleware()
            ->putJson('/api/timeline/post/update', [
                'id' => $post->id,
                'content' => 'Updated while processing',
            ])
            ->assertOk()
            ->assertJsonPath('data.content', 'Updated while processing')
            ->assertJsonPath('data.status', PostStatus::PROCESSING_VIDEO->value)
            ->assertJsonPath('data.meta.permissions.can_edit', true);

        $this->assertDatabaseHas('posts', [
            'id' => $post->id,
            'content' => 'Updated while processing',
            'status' => PostStatus::PROCESSING_VIDEO->value,
            'edited' => true,
        ]);
    }

    public function test_owner_can_fetch_processing_video_post_page_data(): void
    {
        $author = $this->createUser('processing-video-fetch-owner');
        $author->update([
            'last_active' => now()->toDateTimeString(),
        ]);

        $post = $this->createPost($author, 'Processing page data', null, [
            'status' => PostStatus::PROCESSING_VIDEO,
            'type' => PostType::VIDEO,
        ]);

        $post->media()->create([
            'source_path' => 'tmp/direct/videos/processing-page.mp4',
            'type' => MediaKind::VIDEO,
            'status' => MediaStatus::PROCESSING,
            'disk' => 'local',
            'extension' => 'mp4',
            'mime' => 'video/mp4',
            'size' => 1024,
            'metadata' => [
                'provider' => 'r2_temp',
                'upload_state' => 'uploaded',
                'upload_progress' => 100,
                'processing_state' => 'queued',
                'processing_progress' => 5,
            ],
        ]);

        $this->actingAs($author)
            ->withoutMiddleware()
            ->getJson("/api/timeline/post/{$post->hash_id}")
            ->assertOk()
            ->assertJsonPath('data.post.id', $post->id)
            ->assertJsonPath('data.post.status', PostStatus::PROCESSING_VIDEO->value);
    }

    public function test_feed_excludes_muted_and_blocked_users_in_for_you_and_latest_modes(): void
    {
        $viewer = $this->createUser('viewer');
        $visibleAuthor = $this->createUser('visible-author');
        $mutedAuthor = $this->createUser('muted-author');
        $blockedAuthor = $this->createUser('blocked-author');

        $visiblePost = $this->createPost($visibleAuthor, 'Visible post', now());
        $mutedPost = $this->createPost($mutedAuthor, 'Muted post', now()->addMinute());
        $blockedPost = $this->createPost($blockedAuthor, 'Blocked post', now()->addMinutes(2));

        Mute::query()->create([
            'muter_id' => $viewer->id,
            'muted_id' => $mutedAuthor->id,
        ]);

        Block::query()->create([
            'blocker_id' => $viewer->id,
            'blocked_id' => $blockedAuthor->id,
        ]);

        $this->assertFeedContainsOnly($viewer, 'for_you', [$visiblePost->id], [$mutedPost->id, $blockedPost->id]);
        $this->assertFeedContainsOnly($viewer, 'latest', [$visiblePost->id], [$mutedPost->id, $blockedPost->id]);
    }

    public function test_bookmark_endpoint_keeps_post_bookmarks_count_in_sync(): void
    {
        $viewer = $this->createUser('bookmark-viewer');
        $author = $this->createUser('bookmark-author');
        $post = $this->createPost($author, 'Bookmarkable post');

        $this->actingAs($viewer)
            ->withoutMiddleware()
            ->postJson('/api/timeline/post/bookmarks/add', ['id' => $post->id])
            ->assertOk()
            ->assertJsonPath('data.bookmarked', true);

        $this->assertDatabaseHas('posts', [
            'id' => $post->id,
            'bookmarks_count' => 1,
        ]);

        $this->actingAs($viewer)
            ->withoutMiddleware()
            ->postJson('/api/timeline/post/bookmarks/add', ['id' => $post->id])
            ->assertOk()
            ->assertJsonPath('data.bookmarked', false);

        $this->assertDatabaseHas('posts', [
            'id' => $post->id,
            'bookmarks_count' => 0,
        ]);
    }

    public function test_share_endpoint_increments_post_shares_count(): void
    {
        $viewer = $this->createUser('share-viewer');
        $author = $this->createUser('share-author');
        $post = $this->createPost($author, 'Shareable post');

        $this->actingAs($viewer)
            ->withoutMiddleware()
            ->postJson('/api/timeline/post/share/add', ['id' => $post->id])
            ->assertOk()
            ->assertJsonPath('data.shares_count.raw', 1);

        $this->actingAs($viewer)
            ->withoutMiddleware()
            ->postJson('/api/timeline/post/share/add', ['id' => $post->id])
            ->assertOk()
            ->assertJsonPath('data.shares_count.raw', 2);

        $this->assertDatabaseHas('posts', [
            'id' => $post->id,
            'shares_count' => 2,
        ]);
    }

    public function test_owner_can_edit_post_text_and_topics_without_html(): void
    {
        $author = $this->createUser('edit-owner');
        $post = $this->createPost($author, 'Original #oldtopic', null, [
            'text_language' => 'bn',
        ]);

        app(\App\Services\Timeline\TopicExtractionService::class)->syncPostTopics($post);

        $this->actingAs($author)
            ->withoutMiddleware()
            ->putJson('/api/timeline/post/update', [
                'id' => $post->id,
                'content' => ' Updated <b>caption</b> #NewTopic ',
            ])
            ->assertOk()
            ->assertJsonPath('data.content', 'Updated caption #NewTopic')
            ->assertJsonPath('data.meta.is_edited', true)
            ->assertJsonPath('data.meta.permissions.can_edit', true);

        $post->refresh();

        $this->assertSame('Updated caption #NewTopic', $post->content);
        $this->assertTrue($post->edited);
        $this->assertNotSame('bn', $post->text_language);

        $this->assertDatabaseHas('post_topics', [
            'post_id' => $post->id,
            'topic' => 'newtopic',
        ]);

        $this->assertDatabaseMissing('post_topics', [
            'post_id' => $post->id,
            'topic' => 'oldtopic',
        ]);
    }

    public function test_authenticated_owner_can_edit_post_text_with_sanctum_middleware(): void
    {
        $author = $this->createUser('sanctum-edit-owner');
        $post = $this->createPost($author, 'Original authenticated content');

        Sanctum::actingAs($author);

        $this->putJson('/api/timeline/post/update', [
            'id' => $post->id,
            'content' => 'Authenticated edit content',
        ])
            ->assertOk()
            ->assertJsonPath('data.content', 'Authenticated edit content')
            ->assertJsonPath('data.meta.permissions.can_edit', true);

        $this->assertDatabaseHas('posts', [
            'id' => $post->id,
            'content' => 'Authenticated edit content',
            'edited' => true,
        ]);
    }

    public function test_non_owner_cannot_edit_post_text(): void
    {
        $author = $this->createUser('edit-author');
        $viewer = $this->createUser('edit-viewer');
        $post = $this->createPost($author, 'Owner text');

        $this->actingAs($viewer)
            ->withoutMiddleware()
            ->putJson('/api/timeline/post/update', [
                'id' => $post->id,
                'content' => 'Viewer edit attempt',
            ])
            ->assertForbidden();

        $this->assertDatabaseHas('posts', [
            'id' => $post->id,
            'content' => 'Owner text',
            'edited' => false,
        ]);
    }

    public function test_admin_can_edit_any_post_text(): void
    {
        $author = $this->createUser('admin-edit-author');
        $admin = $this->createUser('timeline-admin', role: UserRole::ADMIN);
        $post = $this->createPost($author, 'Needs admin correction');

        $this->actingAs($admin)
            ->withoutMiddleware()
            ->putJson('/api/timeline/post/update', [
                'id' => $post->id,
                'content' => 'Admin corrected text',
            ])
            ->assertOk()
            ->assertJsonPath('data.content', 'Admin corrected text')
            ->assertJsonPath('data.meta.permissions.can_edit', true);

        $this->assertDatabaseHas('posts', [
            'id' => $post->id,
            'content' => 'Admin corrected text',
            'edited' => true,
        ]);
    }

    public function test_media_post_caption_edit_does_not_touch_media_rows(): void
    {
        $author = $this->createUser('media-edit-owner');
        $post = $this->createPost($author, 'Image caption', null, [
            'type' => PostType::IMAGE,
        ]);

        $media = $this->createImageMedia($post);
        $originalMedia = $media->only([
            'source_path',
            'thumbnail_path',
            'type',
            'status',
            'disk',
            'thumbnail_disk',
            'extension',
            'visibility',
            'mime',
            'size',
            'thumbnail_size',
            'order',
            'metadata',
        ]);

        $this->actingAs($author)
            ->withoutMiddleware()
            ->putJson('/api/timeline/post/update', [
                'id' => $post->id,
                'content' => '',
            ])
            ->assertOk()
            ->assertJsonPath('data.content', '')
            ->assertJsonPath('data.meta.is_edited', true)
            ->assertJsonCount(1, 'data.relations.media');

        $media->refresh();

        $this->assertSame('', $post->refresh()->content);
        $this->assertSame($originalMedia, $media->only(array_keys($originalMedia)));
    }

    public function test_deleted_post_cannot_be_edited(): void
    {
        $author = $this->createUser('deleted-edit-owner');
        $post = $this->createPost($author, 'Deleted text', null, [
            'status' => PostStatus::DELETED,
        ]);

        $this->actingAs($author)
            ->withoutMiddleware()
            ->putJson('/api/timeline/post/update', [
                'id' => $post->id,
                'content' => 'Should not update',
            ])
            ->assertNotFound();

        $this->assertDatabaseHas('posts', [
            'id' => $post->id,
            'content' => 'Deleted text',
            'edited' => false,
        ]);
    }

    public function test_post_owner_can_delete_a_post_via_the_timeline_api(): void
    {
        $author = $this->createUser('delete-owner');
        $post = $this->createPost($author, 'Post to delete');
        $author->increment('publications_count');

        $this->actingAs($author)
            ->withoutMiddleware()
            ->deleteJson('/api/timeline/post/delete', [
                'id' => $post->id,
            ])
            ->assertOk();

        $this->assertDatabaseMissing('posts', [
            'id' => $post->id,
        ]);

        $this->assertDatabaseHas('users', [
            'id' => $author->id,
            'publications_count' => 0,
        ]);
    }

    public function test_non_owner_cannot_delete_a_post_via_the_timeline_api(): void
    {
        $author = $this->createUser('delete-author');
        $viewer = $this->createUser('delete-viewer');
        $post = $this->createPost($author, 'Protected post');

        $this->actingAs($viewer)
            ->withoutMiddleware()
            ->deleteJson('/api/timeline/post/delete', [
                'id' => $post->id,
            ])
            ->assertForbidden();

        $this->assertDatabaseHas('posts', [
            'id' => $post->id,
        ]);
    }

    public function test_latest_feed_is_ordered_by_time_only(): void
    {
        $viewer = $this->createUser('latest-viewer');
        $author = $this->createUser('latest-author');

        $oldEngagedPost = $this->createPost($author, 'Old but engaged', now()->subHour(), [
            'comments_count' => 100,
            'bookmarks_count' => 100,
            'views_count' => 1000,
            'quotes_count' => 20,
        ]);

        $newPost = $this->createPost($author, 'Newest post', now());

        $response = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson('/api/timeline/feed?type=latest')
            ->assertOk();

        $postIds = array_column($response->json('data'), 'id');

        $this->assertSame($newPost->id, $postIds[0]);
        $this->assertSame($oldEngagedPost->id, $postIds[1]);
    }

    public function test_following_feed_only_returns_followed_author_posts(): void
    {
        $viewer = $this->createUser('following-viewer');
        $followedAuthor = $this->createUser('followed-author');
        $otherAuthor = $this->createUser('other-author');

        $followedPost = $this->createPost($followedAuthor, 'Followed post');
        $otherPost = $this->createPost($otherAuthor, 'Other post');

        Follow::query()->create([
            'follower_id' => $viewer->id,
            'following_id' => $followedAuthor->id,
            'status' => FollowStatus::FOLLOWING->value,
        ]);

        $this->assertFeedContainsOnly($viewer, 'following', [$followedPost->id], [$otherPost->id]);
    }

    private function assertFeedContainsOnly(User $viewer, string $type, array $expectedIds, array $missingIds): void
    {
        $response = $this->actingAs($viewer)
            ->withoutMiddleware()
            ->getJson("/api/timeline/feed?type={$type}")
            ->assertOk();

        $postIds = array_column($response->json('data'), 'id');

        foreach($expectedIds as $postId) {
            $this->assertContains($postId, $postIds);
        }

        foreach($missingIds as $postId) {
            $this->assertNotContains($postId, $postIds);
        }
    }

    private function createUser(string $username, UserType $type = UserType::AUTHOR, UserRole $role = UserRole::USER): User
    {
        return User::query()->create([
            'first_name' => 'Test',
            'last_name' => 'User',
            'username' => $username,
            'caption' => '@' . $username,
            'email' => "{$username}@example.com",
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
            'role' => $role,
            'theme' => 'light',
            'publications_count' => 0,
            'followers_count' => 0,
            'following_count' => 0,
            'status' => UserStatus::ACTIVE,
            'type' => $type,
        ]);
    }

    private function createPost(User $author, string $content, $createdAt = null, array $overrides = []): Post
    {
        $createdAt = $createdAt ?: now();

        return Post::query()->create(array_merge([
            'user_id' => $author->id,
            'quote_post_id' => null,
            'title' => '',
            'content' => $content,
            'status' => PostStatus::ACTIVE,
            'type' => PostType::TEXT,
            'text_language' => 'en',
            'edited' => false,
            'profile_pinned' => false,
            'global_pinned' => false,
            'is_sensitive' => false,
            'is_ai_generated' => false,
            'views_count' => 0,
            'comments_count' => 0,
            'shares_count' => 0,
            'bookmarks_count' => 0,
            'quotes_count' => 0,
            'preview_lqip_base64' => null,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ], $overrides));
    }

    private function createImageMedia(Post $post)
    {
        return $post->media()->create([
            'source_path' => "posts/images/{$post->id}.jpg",
            'thumbnail_path' => '',
            'type' => MediaKind::IMAGE,
            'status' => MediaStatus::PROCESSED,
            'disk' => 'public',
            'thumbnail_disk' => 'public',
            'extension' => 'jpg',
            'visibility' => MediaVisibility::VISIBLE,
            'mime' => 'image/jpeg',
            'size' => '100',
            'thumbnail_size' => '',
            'order' => 0,
            'metadata' => [
                'fixture' => true,
            ],
        ]);
    }
}
