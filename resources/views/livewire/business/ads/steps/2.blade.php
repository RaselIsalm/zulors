<div data-ad-source-panel="post" wire:key="ad-post-creative-panel" x-cloak x-show="$wire.formData.source_type === 'post'">
    @include('livewire.business.ads.steps.post-picker')
</div>
<div class="ad-source-panel" data-ad-source-panel="creative" wire:key="ad-upload-creative-panel" x-cloak x-show="$wire.formData.source_type === 'creative'">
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
</div>
<div class="ad-subsection" wire:key="ad-reels-upload" x-cloak x-show="$wire.formData.placement_flags.includes('reels')"><h3 class="ad-field-label"><x-ads.icon name="film-02" type="line" />{{ __('business/ads.builder.reels_video') }}</h3><p>{{ __('business/ads.builder.reels_help') }}</p>
<x-ads.upload field="reelsCreative" :video="true" :temporary="$reelsCreative" :media="$removeReels ? null : $adData->reelsMedia" />
</div>

@if(in_array('reels', $formData['placement_flags'] ?? [], true) && !empty($previewData['reels_media_url']) && $previewData['reels_media_type'] === 'video')
<div class="ad-subsection" wire:key="ad-reels-framing-{{ $formData['source_type'] }}"
    x-cloak x-show="$wire.formData.source_type === @js($formData['source_type']) && $wire.formData.placement_flags.includes('reels')"
    x-data="{ x: @js(data_get($formData, 'media_presentation.reels.x', 50)), y: @js(data_get($formData, 'media_presentation.reels.y', 50)) }">
    <h3 class="ad-field-label">{{ __('business/ads.builder.crop_title') }}</h3>
    <p class="ad-help">{{ __('business/ads.builder.crop_help') }}</p>
    <div class="ad-preview ad-preview-media ad-reels-crop" style="max-width:280px">
        <video src="{{ $previewData['reels_media_url'] }}" controls muted playsinline preload="metadata" :style="{ objectPosition: x + '% ' + y + '%' }"></video>
    </div>
    <label class="ad-field-label" for="reels-crop-x">{{ __('business/ads.builder.crop_horizontal') }}</label>
    <input id="reels-crop-x" type="range" min="0" max="100" x-model="x" @change="$wire.setReelsCrop(Number(x), Number(y))">
    <label class="ad-field-label" for="reels-crop-y">{{ __('business/ads.builder.crop_vertical') }}</label>
    <input id="reels-crop-y" type="range" min="0" max="100" x-model="y" @change="$wire.setReelsCrop(Number(x), Number(y))">
    <label class="ad-field-label"><input type="checkbox" @change="$wire.setReelsCrop(Number(x), Number(y), $event.target.checked)" :checked="Boolean($wire.formData.media_presentation?.reels?.approved)"> {{ __('business/ads.builder.crop_approve') }}</label>
    <x-ads.error field="formData.media_presentation" />
</div>
@endif
