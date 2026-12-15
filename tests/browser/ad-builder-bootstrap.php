<?php
// Standalone, loopback-only browser harness. Never loaded by application routes.
$testDirectory = getenv('AD_BUILDER_TEST_DIR');
if (getenv('APP_ENV') !== 'testing' || ! $testDirectory || ! is_dir($testDirectory)
    || ! str_starts_with((string) realpath(getenv('DB_DATABASE')), realpath($testDirectory) . DIRECTORY_SEPARATOR)) {
    throw new RuntimeException('An isolated ad-builder test database is required.');
}
require dirname(__DIR__, 2) . '/vendor/autoload.php';
$app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
// Keep runtime settings in the fixture process instead of inheriting the checkout's .env.
$app->useEnvironmentPath($testDirectory)->loadEnvironmentFrom('.env');
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (getenv('AD_BUILDER_TEST_BUILD_DIRECTORY') === 'campaign-qa-build') {
    Illuminate\Support\Facades\Vite::useBuildDirectory('campaign-qa-build');
}
Illuminate\Support\Facades\Vite::useHotFile($testDirectory . '/vite.hot');
config([
    'filesystems.default' => 'local',
    'filesystems.disks.tmp-for-tests' => ['driver' => 'local', 'root' => $testDirectory . '/local', 'throw' => true],
    'filesystems.disks.local' => ['driver' => 'local', 'root' => $testDirectory . '/local', 'throw' => true],
    'filesystems.disks.public' => ['driver' => 'local', 'root' => $testDirectory . '/public', 'url' => getenv('APP_URL') . '/__ad-assets', 'visibility' => 'public', 'throw' => true],
    'session.files' => $testDirectory . '/sessions',
    'cache.stores.file.path' => $testDirectory . '/cache',
    'cache.stores.file.lock_path' => $testDirectory . '/cache',
    'session.domain' => null,
    'session.secure' => false,
    'session.cookie' => 'zulors_ad_builder_test',
    'session.path' => '/',
    'session.same_site' => 'lax',
    'session.partitioned' => false,
    'auth.defaults.guard' => 'web',
    'livewire.temporary_file_upload.disk' => 'local',
    'ads.messenger_enabled' => true,
    'ffmpeg.ffmpeg_path' => getenv('AD_TEST_FFMPEG') ?: null,
    'ffmpeg.ffprobe_path' => getenv('AD_TEST_FFPROBE') ?: null,
]);
if (getenv('REELS_BROWSER_FIXTURE') === '1') {
    config(['features.reels_compact_feed.enabled' => true, 'features.reels_home_handoff.enabled' => true]);
}
if (($_SERVER['HTTP_X_CAMPAIGN_BROWSER_FIXTURE'] ?? '') === 'creative-batch') {
    config(['media.publications.enabled' => true, 'media.queue_connection' => 'sync', 'media.cloudflare.r2.final_disk' => 'public']);
    $app->instance(App\Services\Media\Cloudflare\R2DirectUploadService::class,
        new class extends App\Services\Media\Cloudflare\R2DirectUploadService {
            public function isConfigured(): bool { return true; }
            public function finalDisk(): string { return 'public'; }
            public function refreshPublicationUpload(array $upload): array { return $upload; }

            public function createScopedObjectUpload(array $fileData, string $scope): array
            {
                $path = 'fixture-upload-'.Illuminate\Support\Str::uuid();

                return ['disk' => 'local', 'path' => $path, 'upload_type' => 'single',
                    'upload_url' => 'https://r2-campaign-fixture.example.test/'.$path];
            }
        });
}
return $app;
