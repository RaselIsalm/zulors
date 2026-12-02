@props(['name', 'label', 'icon' => null])
@php($id = 'input-' . str_replace('.', '-', $name))
<div>
    <label for="{{ $id }}" class="ad-field-label">
        @if($icon)<x-ads.icon :name="$icon" />@endif
        {{ $label }}
    </label>
    <div class="ad-select-wrap">
    <select id="{{ $id }}" name="{{ $name }}" {{ $attributes }} aria-invalid="{{ $errors->has($name) ? 'true' : 'false' }}" @if($errors->has($name)) aria-describedby="error-{{ $name }}" @endif>{{ $slot }}</select>
        <x-ads.icon name="chevron-down" type="solid" class="ad-select-chevron" />
    </div>
    <x-ads.error :field="$name" />
</div>
