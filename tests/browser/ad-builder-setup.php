<?php
$app = require __DIR__ . '/ad-builder-bootstrap.php';
Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);
$root = getenv('AD_BUILDER_TEST_DIR');
foreach (['public', 'sessions', 'local'] as $directory) if (! is_dir("$root/$directory")) mkdir("$root/$directory", 0777, true);
foreach (['square' => [400, 400], 'portrait' => [400, 500], 'landscape' => [640, 360], 'vertical' => [360, 640]] as $name => [$width, $height]) {
    $image = imagecreatetruecolor($width, $height);
    imagefill($image, 0, 0, imagecolorallocate($image, 74, 92, 249));
    imagerectangle($image, 1, 1, $width - 2, $height - 2, imagecolorallocate($image, 255, 255, 255));
    imagestring($image, 5, 20, 20, "$width x $height - Full image", imagecolorallocate($image, 255, 255, 255));
    imagepng($image, "$root/public/$name.png");
}
echo "Isolated ad browser database and media ready.\n";
