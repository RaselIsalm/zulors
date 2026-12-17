<?php

namespace App\Support;

use Illuminate\Support\Facades\Vite;

class LegacyWebViewStyles
{
    public static function asset(string $entry): ?string
    {
        $agent = (string) request()->userAgent();

        if (! preg_match('/Android/i', $agent) || Vite::isRunningHot()) {
            return null;
        }

        // Tailwind v4 requires Chromium 111 or newer. Older Android WebViews
        // need CSS without cascade layers and newer media query syntax.
        if (preg_match('/Chrome\/(\d+)/i', $agent, $matches) && (int) $matches[1] >= 111) {
            return null;
        }

        $manifestPath = public_path('build/legacy-css.json');
        if (! is_file($manifestPath)) {
            return null;
        }

        $manifest = json_decode(file_get_contents($manifestPath), true);
        $file = $manifest[$entry] ?? null;

        return $file && is_file(public_path('build/'.$file)) ? asset('build/'.$file) : null;
    }
}
