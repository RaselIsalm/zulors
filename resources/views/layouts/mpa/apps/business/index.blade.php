<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" data-theme="{{ theme_name() }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <meta name="theme-color" content="{{ theme_name() == 'dark' ? '#111111' : '#ffffff' }}">
        <meta name="color-scheme" content="{{ theme_name() == 'dark' ? 'dark light' : 'light dark' }}">
        <meta name="apple-mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">

        <title>{{ config('app.name') }}</title>

        @include('layouts.parts.meta')
        @include('layouts.parts.favicons')

        @vite([
            'resources/js/business/main.js',
            config('assets.fonts.sans'),
            config('assets.fonts.mono')
        ])

        @vite(theme_name() === 'dark' ? 'resources/css/business/dark/main.css' : 'resources/css/business/main.css')

        <style>[x-cloak] { display: none !important; }</style>

        <link rel="stylesheet" href="{{ asset('assets/business-campaigns.css') }}?v={{ filemtime(public_path('assets/business-campaigns.css')) }}">

        <script src="{{ asset('assets/business-campaign-schedule.js') }}?v=1"></script>

        @stack('styles')

        @stack('scripts')

        @livewireStyles
    </head>

    @php
        $businessAutoRefresh = request()->routeIs(
            'business.dashboard.index',
            'business.market.index',
            'business.jobs.index',
            'business.ads.index',
            'business.wallet.index',
            'business.wallet.cashouts',
        );
    @endphp

    <body
        @class(['business-app pt-20', (theme_name() == 'dark' ? 'bg-black' : 'bg-pr')])
        data-theme="{{ theme_name() }}"
        data-business-auto-refresh="{{ $businessAutoRefresh ? 'on' : 'off' }}"
        data-business-unsaved-confirm="{{ __('business/labels.unsaved_changes') }}"
        style="--business-safe-top: max(env(safe-area-inset-top, 0px), var(--zulors-android-safe-top, 0px)); --business-safe-right: max(env(safe-area-inset-right, 0px), var(--zulors-android-safe-right, 0px)); --business-safe-bottom: max(env(safe-area-inset-bottom, 0px), var(--zulors-android-safe-bottom, 0px)); --business-safe-left: max(env(safe-area-inset-left, 0px), var(--zulors-android-safe-left, 0px));"
    >
        <x-main>
            @include('businessLayout::parts.sidebar')

            @include('businessLayout::parts.header')

            @include('businessLayout::parts.mobile-nav')

            <div class="business-content-shell" data-business-refresh-region>
                <x-messages.primary></x-messages.primary>

                <div class="app-min-vh">
                    @yield('pageContent')
                </div>
            </div>

            <x-modals.confirm.confirm></x-modals.confirm.confirm>

            @livewireScripts
        </x-main>
    </body>
</html>
