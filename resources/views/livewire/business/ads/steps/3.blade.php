@if($formData['source_type'] === 'creative')
<x-form.text-input name="formData.content" wire:model.blur="formData.content" labelText="{{ __('business/ads.builder.caption') }}" :asText="true" maxlength="2000">
 <x-slot:feedbackInfo>{{ __('business/ads.form.content_helper') }}</x-slot:feedbackInfo>
</x-form.text-input>
@else
<p class="ad-help">{{ __('business/ads.builder.post_content_help') }}</p>
@endif
<x-form.text-input name="formData.headline" wire:model.blur="formData.headline" labelText="{{ __('business/ads.builder.headline_override') }}" inputType="text" maxlength="180">
 <x-slot:feedbackInfo>{{ __('business/ads.builder.headline_help') }}</x-slot:feedbackInfo>
</x-form.text-input>
<x-form.text-input name="formData.primary_text" wire:model.blur="formData.primary_text" labelText="{{ __('business/ads.builder.caption_override') }}" :asText="true" maxlength="5000">
 <x-slot:feedbackInfo>{{ __('business/ads.builder.caption_help') }}</x-slot:feedbackInfo>
</x-form.text-input>
<x-form.native-select name="formData.cta_type" wire:model.live="formData.cta_type" label="{{ __('business/ads.form.cta') }}">@foreach(__('business/ads.builder.ctas') as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach</x-form.native-select>
@if($formData['cta_type'] !== 'NO_BUTTON')
<x-form.text-input name="formData.cta_text" wire:model.blur="formData.cta_text" labelText="{{ __('business/ads.builder.button_label') }}" inputType="text" maxlength="32">

</x-form.text-input>
<x-form.native-select name="formData.destination_type" wire:model.live="formData.destination_type" label="{{ __('business/ads.form.destination_type') }}">@foreach(__('business/ads.form.destinations') as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach</x-form.native-select>
@php
$derived = $formData['destination_type'] === 'profile' || ($formData['destination_type'] === 'internal_post' && $formData['source_type'] === 'post' && $selectedSourcePost) || (in_array($formData['destination_type'], ['phone', 'whatsapp'], true) && filled($adData->user?->phone));
@endphp
@if(!$derived)
<x-form.text-input name="formData.target_url" wire:model.blur="formData.target_url" labelText="{{ __('business/ads.form.target_url') }}" inputType="text" inputmode="url" maxlength="320">
 <x-slot:feedbackInfo>{{ __('business/ads.form.target_url_helper') }}</x-slot:feedbackInfo>
</x-form.text-input>
@else<p class="ad-help">{{ __('business/ads.builder.derived_destination') }}</p>@endif
@if($formData['destination_type'] === 'whatsapp')
<x-form.text-input name="formData.cta_message" wire:model.blur="formData.cta_message" labelText="{{ __('business/ads.builder.whatsapp_message') }}" inputType="text" maxlength="500">

</x-form.text-input>
@endif
@endif
