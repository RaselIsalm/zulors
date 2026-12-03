@if($formData['source_type'] === 'post')
@include('livewire.business.ads.steps.post-picker')
@else
<fieldset><legend class="ad-field-label"><x-ads.icon name="image-05" type="line" />{{ __('business/ads.form.media_type') }}</legend><div class="ad-options">
@foreach(['image' => 'image-05', 'video' => 'film-02'] as $type => $icon)
<button type="button" x-on:click="$wire.$set('formData.media_type', @js($type), false); markDirty()" x-bind:aria-pressed="String($wire.formData.media_type === @js($type))" class="ad-choice" aria-pressed="{{ $formData['media_type'] === $type ? 'true' : 'false' }}"><x-ads.icon :name="$icon" type="line" class="ad-choice-icon" /><span class="ad-choice-text">{{ __('labels.' . $type) }}</span><x-ads.icon name="check-circle" type="line" class="ad-choice-check" /></button>
@endforeach</div></fieldset>
@if($upsertType === 'create')
    <div x-cloak x-show="$wire.formData.media_type === 'image'" class="ad-help" role="status">
        <p>{{ __('business/ads.builder.image_placements') }}</p>
        <p x-show="$wire.formData.placement_flags.length === 1 && $wire.formData.placement_flags.includes('reels')">
            {{ __('business/ads.builder.image_feed_fallback') }}
        </p>
    </div>
@endif
@if($upsertType === 'create' && app(\App\Services\Media\Publication\PublicationService::class)->enabled(me()))
    @include('livewire.business.ads.steps.creative-transfer')
@else
    <x-ads.upload field="creative" :video="$formData['media_type'] === 'video'" :temporary="$creative" :media="$removeMain ? null : $adMedia->first()" />
@endif
@endif
@if(in_array('reels', $formData['placement_flags'] ?? [], true) && ($upsertType !== 'create' || $formData['source_type'] === 'post'))
<div class="ad-subsection"><h3 class="ad-field-label"><x-ads.icon name="film-02" type="line" />{{ __('business/ads.builder.reels_video') }}</h3><p>{{ __('business/ads.builder.reels_help') }}</p>
<x-ads.upload field="reelsCreative" :video="true" :temporary="$reelsCreative" :media="$removeReels ? null : $adData->reelsMedia" />
</div>
@endif
