<?php

$build = $argv[1] ?? dirname(__DIR__).'/public/build';

try {
    $assertStaticAccess = static function (string $path) use ($build): void {
        if (PHP_OS_FAMILY === 'Windows') return;
        if (((int) fileperms($path) & 0004) === 0) {
            throw new RuntimeException("Build asset {$path} is not readable by the static web server.");
        }
        $root = realpath($build);
        $directory = realpath(dirname($path));
        if ($directory !== $root && !str_starts_with($directory, $root.DIRECTORY_SEPARATOR)) {
            throw new RuntimeException("Build asset {$path} resolves outside the build directory.");
        }
        for (; $directory !== dirname($root); $directory = dirname($directory)) {
            if (((int) fileperms($directory) & 0001) === 0) {
                throw new RuntimeException("Build directory {$directory} is not traversable by the static web server.");
            }
            if ($directory === $root) break;
        }
    };
    $manifestContents = @file_get_contents($build.'/manifest.json');
    if ($manifestContents === false) {
        throw new RuntimeException('Vite manifest is missing.');
    }
    $assertStaticAccess($build.'/manifest.json');

    $manifest = json_decode($manifestContents, true, 512, JSON_THROW_ON_ERROR);
    if (! $manifest) {
        throw new RuntimeException('Vite manifest is empty.');
    }

    foreach ($manifest as $entry) {
        foreach (array_merge([$entry['file']], $entry['css'] ?? [], $entry['assets'] ?? []) as $asset) {
            if (str_starts_with($asset, '/') || str_contains($asset, '..') || ! is_file($build.'/'.$asset)) {
                throw new RuntimeException("Invalid or missing build asset {$asset}.");
            }
            $assertStaticAccess($build.'/'.$asset);
        }
    }

    if (! isset($manifest['resources/js/payment/binance.js'])) {
        throw new RuntimeException('Binance checkout script is missing from the build.');
    }

    $layoutEntries = [
        'resources/css/spa/apps/desktop/main.css',
        'resources/css/spa/apps/desktop/dark/main.css',
        'resources/css/spa/apps/desktop/auth.css',
        'resources/css/spa/apps/mobile/main.css',
        'resources/css/spa/apps/mobile/dark/main.css',
        'resources/css/business/main.css',
        'resources/css/business/dark/main.css',
        'resources/css/admin/main.css',
        'resources/css/document/main.css',
    ];
    $layoutAssets = ['assets/desktop-auth-dark.css', 'assets/admin-main-dark.css'];
    foreach ($layoutEntries as $entry) {
        $layoutAssets[] = $manifest[$entry]['file'] ?? throw new RuntimeException("Missing CSS entry {$entry}.");
    }

    // Tailwind can emit valid CSS with only base styles when its source files are ignored.
    $requiredRules = [
        'fixed' => 'position:\s*fixed',
        'hidden' => 'display:\s*none',
        'flex' => 'display:\s*flex',
        'grid' => 'display:\s*grid',
    ];
    foreach ($layoutAssets as $asset) {
        $assertStaticAccess($build.'/'.$asset);
        $css = @file_get_contents($build.'/'.$asset);
        if ($css === false) {
            throw new RuntimeException("Missing stylesheet {$asset}.");
        }
        foreach ($requiredRules as $class => $declaration) {
            if (! preg_match('/\.'.preg_quote($class, '/').'\s*\{\s*'.$declaration.'\b/', $css)) {
                throw new RuntimeException("Stylesheet {$asset} is missing the .{$class} utility. Rebuild from a checkout where Tailwind can scan the application sources.");
            }
        }
    }

    $legacyManifest = json_decode(file_get_contents($build.'/legacy-css.json'), true, 512, JSON_THROW_ON_ERROR);
    $assertStaticAccess($build.'/legacy-css.json');
    foreach (array_merge($layoutEntries, ['assets/desktop-auth-dark.css', 'assets/admin-main-dark.css']) as $entry) {
        $asset = $legacyManifest[$entry] ?? throw new RuntimeException("Missing legacy CSS entry {$entry}.");
        $assertStaticAccess($build.'/'.$asset);
        $css = file_get_contents($build.'/'.$asset);
        if ($css === false || preg_match('/@layer\b/', $css)) {
            throw new RuntimeException("Invalid legacy stylesheet {$asset}.");
        }
        if (preg_match('/@media[^{}]*\((?:width|height)\s*[<>]=?/', $css)) {
            throw new RuntimeException("Legacy stylesheet {$asset} contains unsupported media range syntax.");
        }
        foreach ($requiredRules as $class => $declaration) {
            if (! preg_match('/\.'.preg_quote($class, '/').'[^{}]*\{\s*'.$declaration.'\b/', $css)) {
                throw new RuntimeException("Legacy stylesheet {$asset} is missing the .{$class} utility.");
            }
        }
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'Frontend build validation failed: '.$error->getMessage().PHP_EOL);
    exit(1);
}

echo 'Frontend build manifest and layout CSS passed validation.', PHP_EOL;
