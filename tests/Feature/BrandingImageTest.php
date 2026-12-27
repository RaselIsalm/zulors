<?php

namespace Tests\Feature;

use App\Livewire\Admin\Config\Branding;
use Tests\TestCase;

class BrandingImageTest extends TestCase
{
    public function test_favicon_resize_preserves_full_rectangular_artwork_and_transparent_margin(): void
    {
        $source = imagecreatetruecolor(200, 100);
        imagefill($source, 0, 0, imagecolorallocate($source, 255, 190, 0));
        imagefilledrectangle($source, 0, 0, 20, 100, imagecolorallocate($source, 255, 0, 0));
        imagefilledrectangle($source, 180, 0, 199, 100, imagecolorallocate($source, 0, 0, 255));
        $path = tempnam(sys_get_temp_dir(), 'zulors-brand-test-');
        imagepng($source, $path);
        try {
            $method = new \ReflectionMethod(Branding::class, 'makeContainedPng');
            $result = imagecreatefromstring($method->invoke(new Branding(), $path, 100));
            $this->assertSame(100, imagesx($result));
            $this->assertSame(100, imagesy($result));
            $this->assertSame(127, (imagecolorat($result, 0, 0) >> 24) & 127);
            $left = imagecolorsforindex($result, imagecolorat($result, 8, 50));
            $right = imagecolorsforindex($result, imagecolorat($result, 91, 50));
            $this->assertGreaterThan(240, $left['red']);
            $this->assertLessThan(20, $left['blue']);
            $this->assertGreaterThan(240, $right['blue']);
            $this->assertLessThan(20, $right['red']);
            $this->assertSame(127, (imagecolorat($result, 50, 20) >> 24) & 127);
        } finally {
            unlink($path);
        }
    }

    public function test_favicon_manifest_version_refresh_is_persisted(): void
    {
        \Illuminate\Support\Facades\Storage::fake('pwa');
        $pwa = \Illuminate\Support\Facades\Storage::disk('pwa');
        $pwa->put('manifest.json', json_encode(['icons' => [['src' => '/pwa/icons/192x192.png?v=old', 'sizes' => '192x192']]]));
        $method = new \ReflectionMethod(Branding::class, 'refreshPwaIconVersions');
        $method->invoke(new Branding());
        $manifest = json_decode($pwa->get('manifest.json'), true);
        $this->assertSame('/pwa/icons/192x192.png?v='.hash_file('sha256', public_path('pwa/icons/192x192.png')), $manifest['icons'][0]['src']);
    }
}
