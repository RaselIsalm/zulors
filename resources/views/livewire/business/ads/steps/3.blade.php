<div x-show="$wire.formData.source_type === 'creative'" @if($formData['source_type'] !== 'creative') style="display:none" @endif>
        <x-form.text-input labelIcon="file-02" labelIconType="line" name="formData.title" wire:model="formData.title" labelText="{{ __('business/ads.builder.campaign_title') }}" maxlength="120" placeholder="{{ __('business/ads.form.title_placeholder') }}">
            <x-slot:feedbackInfo>{{ __('business/ads.builder.campaign_title_help') }}</x-slot:feedbackInfo>
        </x-form.text-input>
    </div>
<div x-show="$wire.formData.source_type === 'creative'" x-cloak>
<x-form.text-input labelIcon="file-02" labelIconType="line" name="formData.content" wire:model="formData.content" labelText="{{ __('business/ads.builder.caption') }}" :asText="true" maxlength="2000">
 <x-slot:feedbackInfo>{{ __('business/ads.form.content_helper') }}</x-slot:feedbackInfo>
</x-form.text-input>
</div>
<p class="ad-help" x-show="$wire.formData.source_type === 'post'" x-cloak>{{ __('business/ads.builder.post_content_help') }}</p>
<div x-show="!$wire.formData.product_mode">
<x-ads.picker field="cta_type" :value="$formData['cta_type']" :label="__('business/ads.form.cta')" icon="cursor-02"
    :options="__('business/ads.builder.ctas')" :live="false"
    :icons="['NO_BUTTON' => 'slash-octagon', 'LEARN_MORE' => 'book-open-01', 'VISIT_WEBSITE' => 'arrow-up-right',
        'SIGN_UP' => 'user-02', 'SEND_MESSAGE' => 'message-chat-circle', 'ORDER_NOW' => 'shopping-bag-03',
        'BOOK_NOW' => 'calendar-01', 'GET_OFFER' => 'tag-03', 'WHATSAPP_MESSAGE' => 'message-chat-circle']" />
<button type="button" class="ad-button" x-show="$wire.formData.cta_type !== suggestedCta" x-on:click="applyGoalTemplate()">
    {{ __('Use suggested CTA') }}
</button>
<div class="ad-conditional-fields" x-show="$wire.formData.cta_type !== 'NO_BUTTON'" @if($formData['cta_type'] === 'NO_BUTTON') style="display:none" @endif>
<x-form.text-input labelIcon="message-chat-circle" labelIconType="line" name="formData.cta_text" wire:model="formData.cta_text" labelText="{{ __('business/ads.builder.button_label') }}" inputType="text" maxlength="32">
 <x-slot:feedbackInfo>{{ __('business/ads.builder.button_name_help') }}</x-slot:feedbackInfo>
</x-form.text-input>
@php
    $destinations = __('business/ads.form.destinations');
    if (! config('ads.messenger_enabled') && $formData['destination_type'] !== 'zulors_message') unset($destinations['zulors_message']);
    if ($adData->destination_type !== 'message') unset($destinations['message']);
@endphp
<div x-show="$wire.formData.objective !== 'lead'">
<x-ads.picker field="destination_type" :value="$formData['destination_type']"
    :label="__('business/ads.form.destination_type')" icon="arrow-up-right" :options="$destinations" :live="false"
    :icons="['internal_post' => 'file-02', 'profile' => 'user-02', 'message' => 'message-chat-circle', 'zulors_message' => 'message-chat-circle',
        'product' => 'shopping-bag-03', 'offer' => 'tag-03', 'booking' => 'calendar-01', 'whatsapp' => 'message-chat-circle']" />
</div>
<p class="ad-help" x-show="$wire.formData.objective === 'lead'" x-cloak>{{ __('A secure Zulors form collects a name and email address, with phone number optional. You can view and export submitted leads from campaign details.') }}</p>
@php
    $hasPhone = filled($adData->user?->phone);
@endphp
<div x-data="{
    get derived() {
        const type = $wire.formData.destination_type;
        return ['profile', 'zulors_message'].includes(type) || (type === 'internal_post' && $wire.formData.source_type === 'post' && Boolean($wire.formData.source_post_id))
            || (['phone', 'whatsapp'].includes(type) && @js($hasPhone));
    }
}">
    <div x-cloak x-show="!derived">
        <x-form.text-input labelIcon="arrow-up-right" labelIconType="line" name="formData.target_url" wire:model="formData.target_url"
            labelText="{{ __('business/ads.form.target_url') }}" inputmode="url" maxlength="320">
            <x-slot:feedbackInfo>{{ __('business/ads.form.target_url_helper') }}</x-slot:feedbackInfo>
        </x-form.text-input>
        <button type="button" class="ad-button" :disabled="!$wire.formData.target_url || !validDestination($wire.formData.target_url)"
            x-on:click="testDestination()">{{ __('Test destination') }}</button>
    </div>
    <p x-cloak x-show="derived && $wire.formData.destination_type !== 'zulors_message' && $wire.formData.objective !== 'lead'" class="ad-help">{{ __('business/ads.builder.derived_destination') }}</p>
    <details x-data="{ expanded: $el.open }" x-on:toggle="expanded = $el.open"
        x-show="!derived && ['external_url', 'booking', 'offer', 'product'].includes($wire.formData.destination_type)" class="ad-subsection">
        <summary>{{ __('Advanced') }}</summary>
        <template x-if="expanded">
        <div>
        <div class="ad-field-grid">
            @foreach(\App\Services\Ad\AdDestinationResolver::UTM_FIELDS as $field)
                <x-form.text-input name="formData.utm_parameters.{{ $field }}" wire:model="formData.utm_parameters.{{ $field }}"
                    :labelText="'utm_'.$field" maxlength="120" />
            @endforeach
        </div>
        <p class="ad-help">{{ __('A/B tests are available in Campaign details after approval.') }}</p>
        </div>
        </template>
    </details>
</div>
<div x-cloak x-show="$wire.formData.destination_type === 'zulors_message'">
    <x-form.text-input labelIcon="message-chat-circle" labelIconType="line" name="formData.message_greeting" wire:model="formData.message_greeting"
        labelText="{{ __('Opening message (optional)') }}" :asText="true" maxlength="250">
        <x-slot:feedbackInfo>{{ __('People see this message alongside your ad card when they open your Zulors chat.') }}</x-slot:feedbackInfo>
    </x-form.text-input>
</div>
<div x-cloak x-show="$wire.formData.destination_type === 'whatsapp'">
    <x-form.text-input labelIcon="message-chat-circle" labelIconType="line" name="formData.cta_message" wire:model="formData.cta_message"
        labelText="{{ __('business/ads.builder.whatsapp_message') }}" maxlength="500" />
</div>
</div>
</div>
<p class="ad-help" x-show="$wire.formData.product_mode">{{ __('View product opens this Marketplace listing.') }}</p>
