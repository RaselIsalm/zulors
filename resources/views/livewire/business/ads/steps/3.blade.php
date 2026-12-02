@if($formData['source_type'] === 'creative')
<x-form.text-input labelIcon="doc-01" name="formData.content" wire:model="formData.content" labelText="{{ __('business/ads.builder.caption') }}" :asText="true" maxlength="2000">
 <x-slot:feedbackInfo>{{ __('business/ads.form.content_helper') }}</x-slot:feedbackInfo>
</x-form.text-input>
@else
<p class="ad-help">{{ __('business/ads.builder.post_content_help') }}</p>
@endif
<x-form.text-input labelIcon="design-01" name="formData.headline" wire:model="formData.headline" labelText="{{ __('business/ads.builder.headline_override') }}" inputType="text" maxlength="180">
 <x-slot:feedbackInfo>{{ __('business/ads.builder.headline_help') }}</x-slot:feedbackInfo>
</x-form.text-input>
<x-form.text-input labelIcon="doc-01" name="formData.primary_text" wire:model="formData.primary_text" labelText="{{ __('business/ads.builder.caption_override') }}" :asText="true" maxlength="5000">
 <x-slot:feedbackInfo>{{ __('business/ads.builder.caption_help') }}</x-slot:feedbackInfo>
</x-form.text-input>
<x-form.native-select icon="chat-01" name="formData.cta_type" wire:model.live="formData.cta_type" label="{{ __('business/ads.form.cta') }}">@foreach(__('business/ads.builder.ctas') as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach</x-form.native-select>
<div class="ad-conditional-fields" x-show="$wire.formData.cta_type !== 'NO_BUTTON'" @if($formData['cta_type'] === 'NO_BUTTON') style="display:none" @endif>
<x-form.text-input labelIcon="chat-01" name="formData.cta_text" wire:model="formData.cta_text" labelText="{{ __('business/ads.builder.button_label') }}" inputType="text" maxlength="32">

</x-form.text-input>
<x-form.native-select icon="globe-01" name="formData.destination_type" wire:model="formData.destination_type" label="{{ __('business/ads.form.destination_type') }}">@foreach(__('business/ads.form.destinations') as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach</x-form.native-select>
@php
    $hasPostDestination = $formData['source_type'] === 'post' && $selectedSourcePost;
    $hasPhone = filled($adData->user?->phone);
@endphp
<div x-data="{
    get derived() {
        const type = $wire.formData.destination_type;
        return type === 'profile' || (type === 'internal_post' && @js((bool) $hasPostDestination))
            || (['phone', 'whatsapp'].includes(type) && @js($hasPhone));
    }
}">
    <div x-cloak x-show="!derived">
        <x-form.text-input labelIcon="globe-01" name="formData.target_url" wire:model="formData.target_url"
            labelText="{{ __('business/ads.form.target_url') }}" inputmode="url" maxlength="320">
            <x-slot:feedbackInfo>{{ __('business/ads.form.target_url_helper') }}</x-slot:feedbackInfo>
        </x-form.text-input>
    </div>
    <p x-cloak x-show="derived" class="ad-help">{{ __('business/ads.builder.derived_destination') }}</p>
</div>
<div x-cloak x-show="$wire.formData.destination_type === 'whatsapp'">
    <x-form.text-input labelIcon="chat-01" name="formData.cta_message" wire:model="formData.cta_message"
        labelText="{{ __('business/ads.builder.whatsapp_message') }}" maxlength="500" />
</div>
</div>
