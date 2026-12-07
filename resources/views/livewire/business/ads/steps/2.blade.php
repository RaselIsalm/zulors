<div x-show="$wire.formData.source_type === 'post'" x-cloak>
    @include('livewire.business.ads.steps.post-picker')
</div>
@if(config('ads.campaign_product_ads'))
    @include('livewire.business.ads.steps.product-picker')
@endif
@if($creativeManifest !== null)
    @include('livewire.business.ads.steps.creative-list')
@else
<div x-show="$wire.formData.source_type === 'creative' && !$wire.formData.product_mode" x-cloak>
<fieldset><legend class="ad-field-label"><x-ads.icon name="image-05" type="line" />{{ __('business/ads.form.media_type') }}</legend><div class="ad-options">
@foreach(['image' => 'image-05', 'video' => 'film-02'] as $type => $icon)
<button type="button" x-on:click="setMediaType(@js($type))" x-bind:aria-pressed="String($wire.formData.media_type === @js($type))" class="ad-choice" aria-pressed="{{ $formData['media_type'] === $type ? 'true' : 'false' }}"><x-ads.icon :name="$icon" type="line" class="ad-choice-icon" /><span class="ad-choice-text">{{ __('labels.' . $type) }}</span><x-ads.icon name="check-circle" type="line" class="ad-choice-check" /></button>
@endforeach</div></fieldset>
@if($upsertType === 'create' && (!$editorToken || $adData->creative_submitted_at)
    && app(\App\Services\Media\Publication\PublicationService::class)->enabled(me()))
    @include('livewire.business.ads.steps.creative-transfer')
@else
    <x-ads.upload field="creative" :video="$formData['media_type'] === 'video'" :temporary="$creative" :media="$removeMain ? null : $adMedia->first()" />
@endif
</div>
@endif
