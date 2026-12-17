<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" data-theme="{{ theme_name() }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
        <meta name="theme-color" content="{{ theme_name() == 'dark' ? '#111111' : '#ffffff' }}">
        <meta name="color-scheme" content="{{ theme_name() == 'dark' ? 'dark light' : 'light dark' }}">

        <title>{{ config('app.name') }}</title>

        @include('layouts.parts.meta')
        @include('layouts.parts.favicons')

        @vite([
            config('assets.fonts.sans'),
            config('assets.fonts.mono')
        ])

        @php
            $desktopAuthDarkStylesheet = public_path('build/assets/desktop-auth-dark.css');
        @endphp

        @if(theme_name() == 'dark' && file_exists($desktopAuthDarkStylesheet))
            @include('layouts.parts.compatible-stylesheet', ['entry' => 'assets/desktop-auth-dark.css', 'standalone' => true])
        @else
            @include('layouts.parts.compatible-stylesheet', ['entry' => 'resources/css/spa/apps/desktop/auth.css'])
        @endif

        @livewireStyles
        @stack('styles')

        @include('layouts.parts.head-code')
    </head>
    <body class="bg-bg-pr auth-page" data-theme="{{ theme_name() }}">
        @include('layouts.mpa.parts.header')

        <div class="auth-page-shell flex-col flex">
            <main class="auth-page-main flex justify-center flex-1">
                <div class="auth-content">
                    <x-messages.primary></x-messages.primary>
                    @if(($errors ?? null) && $errors->has('google'))
                        <div class="mb-4 border p-3 rounded-lg callout-error" role="alert">
                            {{ $errors->first('google') }}
                        </div>
                    @endif
                    @yield('pageContent')
                </div>
            </main>

            @if(config('app.mobile_app_ios_link') || config('app.mobile_app_android_link'))
                <div class="auth-app-badges flex justify-center px-4">
                    <div class="inline-flex items-center gap-3 rounded-md border border-fill-pr bg-bg-pr px-5 py-4">
                        @if(config('app.mobile_app_ios_link'))
                            <a href="{{ config('app.mobile_app_ios_link') }}" class="h-9">
                                <x-get-apps.cards.app-store></x-get-apps.cards.app-store>
                            </a>
                        @endif
                        @if(config('app.mobile_app_android_link'))
                            <a href="{{ config('app.mobile_app_android_link') }}" class="h-9">
                                <x-get-apps.cards.google-play></x-get-apps.cards.google-play>
                            </a>
                        @endif
                    </div>
                </div>
            @endif

            @include('layouts.mpa.parts.footer', ['showFooterAppBadges' => false])
        </div>

        @stack('scripts')
        @livewireScripts

        @include('layouts.parts.footer-code')
    </body>
</html>
