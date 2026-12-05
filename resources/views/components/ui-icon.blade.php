@props([
    'type' => 'solid',
    'name' => '',
    'fill' => false
])

@php
    $iconPath = resource_path("assets/ui-icons/{$type}/{$name}.svg");
@endphp

@if (file_exists($iconPath))
    <svg {{ $attributes->class(['size-full', $fill ? $fill : null]) }} fill="none" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg">
        {!! file_get_contents($iconPath) !!}
    </svg>
@endif
