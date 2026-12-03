<div x-cloak x-show="$wire.formData.source_type === 'creative'">
<x-form.text-input labelIcon="file-02" labelIconType="line" name="formData.content" wire:model="formData.content" labelText="{{ __('business/ads.builder.caption') }}" :asText="true" maxlength="2000">
 <x-slot:feedbackInfo>{{ __('business/ads.form.content_helper') }}</x-slot:feedbackInfo>
</x-form.text-input>
</div>
<p class="ad-help" x-cloak x-show="$wire.formData.source_type === 'post'">{{ __('business/ads.builder.post_content_help') }}</p>
<x-form.text-input labelIcon="edit-03" labelIconType="line" name="formData.headline" wire:model="formData.headline" labelText="{{ __('business/ads.builder.headline_override') }}" inputType="text" maxlength="180">
 <x-slot:feedbackInfo>{{ __('business/ads.builder.headline_help') }}</x-slot:feedbackInfo>
</x-form.text-input>
<x-form.text-input labelIcon="file-02" labelIconType="line" name="formData.primary_text" wire:model="formData.primary_text" labelText="{{ __('business/ads.builder.caption_override') }}" :asText="true" maxlength="5000">
 <x-slot:feedbackInfo>{{ __('business/ads.builder.caption_help') }}</x-slot:feedbackInfo>
</x-form.text-input>
<x-ads.picker field="cta_type" :value="$formData['cta_type']" :label="__('business/ads.form.cta')" icon="cursor-02"
    :options="__('business/ads.builder.ctas')" :live="true"
    :icons="['NO_BUTTON' => 'slash-octagon', 'LEARN_MORE' => 'book-open-01', 'VISIT_WEBSITE' => 'arrow-up-right',
        'SIGN_UP' => 'user-02', 'SEND_MESSAGE' => 'message-chat-circle', 'ORDER_NOW' => 'shopping-bag-03',
        'BOOK_NOW' => 'calendar-01', 'GET_OFFER' => 'tag-03', 'WHATSAPP_MESSAGE' => 'message-chat-circle']" />
<div class="ad-conditional-fields" x-show="$wire.formData.cta_type !== 'NO_BUTTON'" @if($formData['cta_type'] === 'NO_BUTTON') style="display:none" @endif>
<x-form.text-input labelIcon="message-chat-circle" labelIconType="line" name="formData.cta_text" wire:model="formData.cta_text" labelText="{{ __('business/ads.builder.button_label') }}" inputType="text" maxlength="32">
 <x-slot:feedbackInfo>{{ __('business/ads.builder.button_name_help') }}</x-slot:feedbackInfo>
</x-form.text-input>
<x-ads.picker field="destination_type" :value="$formData['destination_type']"
    :label="__('business/ads.form.destination_type')" icon="arrow-up-right" :options="__('business/ads.form.destinations')"
    :icons="['internal_post' => 'file-02', 'profile' => 'user-02', 'message' => 'message-chat-circle',
        'product' => 'shopping-bag-03', 'offer' => 'tag-03', 'booking' => 'calendar-01', 'whatsapp' => 'message-chat-circle']" />
@php
    $hasPhone = filled($adData->user?->phone);
@endphp
<div x-data="{
    get derived() {
        const type = $wire.formData.destination_type;
        return type === 'profile' || (type === 'internal_post' && $wire.formData.source_type === 'post' && $wire.formData.source_post_id)
            || (['phone', 'whatsapp'].includes(type) && @js($hasPhone));
    }
}">
    <div x-cloak x-show="!derived">
        <x-form.text-input labelIcon="arrow-up-right" labelIconType="line" name="formData.target_url" wire:model="formData.target_url"
            labelText="{{ __('business/ads.form.target_url') }}" inputmode="url" maxlength="320">
            <x-slot:feedbackInfo>{{ __('business/ads.form.target_url_helper') }}</x-slot:feedbackInfo>
        </x-form.text-input>
    </div>
    <p x-cloak x-show="derived" class="ad-help">{{ __('business/ads.builder.derived_destination') }}</p>
</div>
<div x-cloak x-show="$wire.formData.destination_type === 'whatsapp'">
    <x-form.text-input labelIcon="message-chat-circle" labelIconType="line" name="formData.cta_message" wire:model="formData.cta_message"
        labelText="{{ __('business/ads.builder.whatsapp_message') }}" maxlength="500" />
</div>
</div>
