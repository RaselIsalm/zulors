<?php

use Aws\S3\S3Client;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__).'/vendor/autoload.php';

$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$environment = app()->environment();
$isProduction = $environment === 'production';
$isStaging = $environment === 'staging';
$failures = [];
$productionBuckets = [
    'r2_temp' => 'zulors-media-temp',
    'r2_final' => 'zulors-media-final',
];
$bucketNames = [];
$r2 = config('media.cloudflare.r2', []);
$temp = config('filesystems.disks.r2_temp', []);
$final = config('filesystems.disks.r2_final', []);
$video = config('media.uploads.video', []);

if (! $isProduction && ! $isStaging) {
    $failures[] = 'application environment must be production or staging';
}
if ($isStaging && (parse_url((string) config('app.url'), PHP_URL_HOST) !== 'testing.zulors.com')) {
    $failures[] = 'staging app URL is not testing.zulors.com';
}

if ((int) ($video['max_duration_seconds'] ?? 0) < 3600) {
    $failures[] = 'video duration limit is below 3600 seconds';
}
if ((int) ($video['max_bytes'] ?? 0) < 8589934592) {
    $failures[] = 'video size limit is below 8 GiB';
}

if (! (bool) ($r2['direct_upload_enabled'] ?? false)) {
    $failures[] = 'direct R2 uploads are disabled';
}
if (($r2['direct_upload_disk'] ?? 'r2_temp') !== 'r2_temp') {
    $failures[] = 'direct uploads are not targeting the temp bucket';
}
if ((bool) ($r2['auto_cors_enabled'] ?? false)) {
    $failures[] = 'automatic bucket CORS changes must remain disabled';
}
$finalUrl = (string) ($final['url'] ?? '');
if ($isProduction && $finalUrl !== 'https://media.zulors.com') {
    $failures[] = 'final media URL is not https://media.zulors.com';
} elseif ($isStaging) {
    $finalUrlHost = parse_url($finalUrl, PHP_URL_HOST);
    if (parse_url($finalUrl, PHP_URL_SCHEME) !== 'https' || blank($finalUrlHost) || $finalUrlHost === 'media.zulors.com') {
        $failures[] = 'staging final media URL must use a separate HTTPS host';
    }
}

$endpoint = rtrim((string) ($temp['endpoint'] ?? ''), '/');
if ($endpoint === '' || $endpoint !== rtrim((string) ($final['endpoint'] ?? ''), '/')) {
    $failures[] = 'temp and final buckets do not share an R2 endpoint';
}

foreach (array_keys($productionBuckets) as $diskName) {
    $disk = config("filesystems.disks.{$diskName}", []);
    if (! (bool) ($disk['enabled'] ?? false)) {
        $failures[] = "{$diskName} is disabled";
        continue;
    }
    $bucket = (string) ($disk['bucket'] ?? '');
    $bucketNames[$diskName] = $bucket;
    if ($isProduction && $bucket !== $productionBuckets[$diskName]) {
        $failures[] = "{$diskName} is not set to its production bucket";
        continue;
    }
    if ($isStaging && in_array($bucket, $productionBuckets, true)) {
        $failures[] = "{$diskName} must use a staging bucket, separate from production";
        continue;
    }
    if (blank($bucket)) {
        $failures[] = "{$diskName} bucket is missing";
        continue;
    }
    if (blank($disk['key'] ?? null) || blank($disk['secret'] ?? null) || $endpoint === '') {
        $failures[] = "{$diskName} credentials or endpoint are missing";
        continue;
    }

    try {
        $client = new S3Client([
            'version' => 'latest',
            'region' => (string) ($disk['region'] ?? 'auto'),
            'endpoint' => $endpoint,
            'use_path_style_endpoint' => (bool) ($disk['use_path_style_endpoint'] ?? true),
            'credentials' => [
                'key' => (string) $disk['key'],
                'secret' => (string) $disk['secret'],
            ],
        ]);
        $client->headBucket(['Bucket' => $bucket]);
    } catch (Throwable $exception) {
        $failures[] = "{$diskName} S3 connection failed (".class_basename($exception).')';
    }
}

if ($isStaging && isset($bucketNames['r2_temp'], $bucketNames['r2_final'])
    && ($bucketNames['r2_temp'] === '' || $bucketNames['r2_final'] === '' || $bucketNames['r2_temp'] === $bucketNames['r2_final'])) {
    $failures[] = 'staging temp and final R2 buckets must be configured separately';
}

try {
    DB::select('select 1');
} catch (Throwable $exception) {
    $failures[] = 'database connection failed ('.class_basename($exception).')';
}

if ($failures !== []) {
    foreach ($failures as $failure) {
        fwrite(STDERR, "Live preflight failed: {$failure}.\n");
    }
    exit(1);
}

$bucketScope = $isProduction ? 'production' : 'staging';
fwrite(STDOUT, "Live preflight passed: database and both {$bucketScope} R2 buckets are reachable.\n");
