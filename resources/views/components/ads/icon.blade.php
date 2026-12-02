@props(['name', 'type' => 'solar'])

<span {{ $attributes->class(['ad-icon']) }} aria-hidden="true">
    <x-ui-icon :name="$name" :type="$type" />
</span>
