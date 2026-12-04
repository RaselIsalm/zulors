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
config([
    'filesystems.default' => 'local',
    'filesystems.disks.tmp-for-tests' => ['driver' => 'local', 'root' => $testDirectory . '/local', 'throw' => true],
    'filesystems.disks.local' => ['driver' => 'local', 'root' => $testDirectory . '/local', 'throw' => true],
    'filesystems.disks.public' => ['driver' => 'local', 'root' => $testDirectory . '/public', 'url' => getenv('APP_URL') . '/__ad-assets', 'visibility' => 'public', 'throw' => true],
    'session.files' => $testDirectory . '/sessions',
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
return $app;
