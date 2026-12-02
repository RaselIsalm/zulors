@props(['name', 'label'])
@php($id = 'input-' . str_replace('.', '-', $name))
<div>
    <label for="{{ $id }}" class="ad-field-label">{{ $label }}</label>
    <select id="{{ $id }}" name="{{ $name }}" {{ $attributes }} aria-invalid="{{ $errors->has($name) ? 'true' : 'false' }}" @if($errors->has($name)) aria-describedby="error-{{ $name }}" @endif>{{ $slot }}</select>
    <x-ads.error :field="$name" />
</div>
