@if($fixedBudget)
<div x-data="adSchedule" class="ad-schedule">
    <p class="ad-notice ad-inline-note"><x-ads.icon name="calendar-01" type="line" />{{ __('business/ads.schedule.timezone') }}</p>
    @if($upsertType === 'create')
        <fieldset class="ad-schedule-modes">
            <legend class="ad-field-label">{{ __('business/ads.schedule.mode') }}</legend>
            @foreach(['automatic', 'scheduled'] as $mode)
                <label>
                    <input type="radio" name="formData.schedule_mode" value="{{ $mode }}"
                        x-bind:checked="mode === @js($mode)" x-on:change="selectMode(@js($mode))">
                    <span>{{ __('business/ads.schedule.' . $mode) }}<small>{{ __('business/ads.schedule.' . $mode . '_help') }}</small></span>
                </label>
            @endforeach
            <x-ads.error field="formData.schedule_mode" />
        </fieldset>
    @endif
    <div>
        <p class="ad-help" x-show="mode === 'automatic'">{{ __('business/ads.schedule.estimated_start') }}</p>
        <div class="ad-field-grid">
            <div>
                <label for="ad-start-date" class="ad-field-label">{{ __('business/ads.schedule.start_date') }}</label>
                <input id="ad-start-date" name="formData.start_date" type="date"
                    x-bind:value="date" x-bind:min="today" x-bind:readonly="mode === 'automatic' || {{ $upsertType === 'edit' ? 'true' : 'false' }}"
                    x-on:input="$wire.$set('formData.start_date', $event.target.value, false)">
                <x-ads.error field="formData.start_date" />
            </div>
            <div>
                <label for="ad-start-time" class="ad-field-label">{{ __('business/ads.schedule.start_time') }}</label>
                <input id="ad-start-time" name="formData.start_time" type="time"
                    x-bind:value="time" x-bind:readonly="mode === 'automatic' || {{ $upsertType === 'edit' ? 'true' : 'false' }}"
                    x-on:input="$wire.$set('formData.start_time', $event.target.value, false)">
                <x-ads.error field="formData.start_time" />
            </div>
        </div>
    </div>
<x-form.text-input labelIcon="calendar-01" labelIconType="line" name="formData.duration_days" wire:model="formData.duration_days" labelText="Duration (days)" inputType="number" :isReadonly="$upsertType === 'edit'" min="1" max="{{ config('ads.bangladesh.max_days') }}" />
    @if($upsertType === 'create' && config('ads.bangladesh.renewal_controls_enabled'))
        <label class="ad-renew-option">
            <input type="checkbox" name="formData.renew_once" wire:model="formData.renew_once">
            <span>{{ __('business/ads.schedule.renew_once') }}<small>{{ __('business/ads.schedule.renew_help') }}</small></span>
        </label>
    @endif
    @include('livewire.business.ads.steps.schedule-summary')
    <details class="ad-schedule-advanced" x-data="{ expanded: $el.open }" x-on:toggle="expanded = $el.open"
        @if($errors->has('formData.frequency_cap') || $errors->has('formData.delivery_schedule.*')) open @endif>
        <summary>{{ __('business/ads.schedule.advanced') }}</summary>
        <template x-if="expanded">@include('livewire.business.ads.steps.delivery-window')</template>
        <x-form.text-input labelIcon="settings-01" labelIconType="line" name="formData.frequency_cap" wire:model="formData.frequency_cap"
            :labelText="__('business/ads.form.frequency_cap')" inputType="number" min="1" max="100">
            <x-slot:feedbackInfo>{{ __('business/ads.schedule.frequency') }}</x-slot:feedbackInfo>
        </x-form.text-input>
    </details>
</div>
@else
<p class="ad-notice ad-inline-note"><x-ads.icon name="calendar-01" type="line" /><span>{{ __('business/ads.builder.timezone', ['zone' => config('app.timezone', 'UTC'), 'offset' => now(config('app.timezone', 'UTC'))->format('P')]) }}</span></p>
<fieldset class="ad-schedule-modes">
    <legend class="ad-field-label">{{ __('business/ads.schedule.mode') }}</legend>
    @foreach(['automatic', 'scheduled'] as $mode)
        <label>
            <input type="radio" name="formData.schedule_mode" value="{{ $mode }}"
                :checked="$wire.formData.schedule_mode === @js($mode)" x-on:change="setStartMode(@js($mode))">
            <span>{{ __('business/ads.schedule.'.$mode) }}</span>
        </label>
    @endforeach
</fieldset>
<div class="ad-field-grid">
<div x-show="$wire.formData.schedule_mode === 'scheduled'">
<x-form.text-input labelIcon="calendar-01" labelIconType="line" name="formData.start_at" wire:model="formData.start_at" labelText="{{ __('business/ads.form.start_at') }}" inputType="datetime-local" >

</x-form.text-input>
</div>
<x-form.text-input labelIcon="calendar-01" labelIconType="line" name="formData.end_at" wire:model="formData.end_at" labelText="{{ __('business/ads.form.end_at') }}" inputType="datetime-local" >

</x-form.text-input>
</div><p class="ad-help">{{ __('business/ads.builder.schedule_help') }}</p>
<details class="ad-schedule-advanced" x-data="{ expanded: $el.open }" x-on:toggle="expanded = $el.open"
    @if($errors->has('formData.frequency_cap') || $errors->has('formData.delivery_schedule.*')) open @endif>
<summary>{{ __('business/ads.schedule.advanced') }}</summary>
<template x-if="expanded">@include('livewire.business.ads.steps.delivery-window')</template>
<x-form.text-input labelIcon="settings-01" labelIconType="line" name="formData.frequency_cap" wire:model="formData.frequency_cap" labelText="{{ __('business/ads.form.frequency_cap') }}" inputType="number" min="1" max="100">
 <x-slot:feedbackInfo>{{ __('business/ads.builder.frequency_help') }}</x-slot:feedbackInfo>
</x-form.text-input>
</details>
@endif
