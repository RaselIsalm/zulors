<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" data-theme="{{ request()->cookie('theme_runtime') === 'dark' ? 'dark' : 'light' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex,nofollow">
    <meta name="referrer" content="same-origin">
    <title>Binance · {{ config('app.name') }}</title>
    <script>
        try {
            const preference = localStorage.getItem('theme');
            const theme = ['light','dark'].includes(preference) ? preference :
                (preference === 'system' ? null : localStorage.getItem('theme_runtime'));
            document.documentElement.dataset.theme = ['light','dark'].includes(theme) ? theme :
                (matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
        } catch {}
    </script>
    @vite(['resources/fonts/stylesheet.css', 'resources/css/spa/apps/mobile/main.css', 'resources/js/payment/binance.js'])
</head>
<body class="bg-bg-pr font-sans text-lab-pr">
<main class="mx-auto w-full max-w-lg px-4 pt-2 pb-[calc(1rem+env(safe-area-inset-bottom))]">
    <header class="grid grid-cols-[44px_1fr_44px] items-center py-2">
        <a href="{{ url('/wallet') }}" aria-label="{{ __('binance.back') }}" class="grid size-11 place-items-center">
            <span class="size-5 rotate-180 rtl:rotate-0"><x-ui-icon type="line" name="chevron-right" /></span>
        </a>
        <h1 class="text-center text-lg font-medium">Binance</h1>
    </header>
    @yield('content')
</main>
</body>
</html>
