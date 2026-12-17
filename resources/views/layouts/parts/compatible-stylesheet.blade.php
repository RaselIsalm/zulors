@php($legacyStylesheet = \App\Support\LegacyWebViewStyles::asset($entry))
@if($legacyStylesheet)
    <link rel="stylesheet" href="{{ $legacyStylesheet }}" data-navigate-track="reload">
@elseif($standalone ?? false)
    <link rel="stylesheet" href="{{ asset('build/'.$entry) }}?v={{ $buildNumber }}">
@else
    @vite($entry)
@endif
