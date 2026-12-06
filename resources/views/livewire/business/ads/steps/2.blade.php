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
@if($upsertType === 'create')
    <div x-cloak x-show="$wire.formData.media_type === 'image'" class="ad-help" role="status">
        <p>{{ __('business/ads.builder.image_placements') }}</p>
        <p x-show="$wire.formData.placement_flags.includes('reels')">
            {{ __('Reels uses the separate video creative below when the main creative is an image.') }}
        </p>
    </div>
@endif
@if($upsertType === 'create' && (!$editorToken || $adData->creative_submitted_at)
    && app(\App\Services\Media\Publication\PublicationService::class)->enabled(me()))
    @include('livewire.business.ads.steps.creative-transfer')
@else
    <x-ads.upload field="creative" :video="$formData['media_type'] === 'video'" :temporary="$creative" :media="$removeMain ? null : $adMedia->first()" />
@endif
</div>
@if($upsertType !== 'create' || $selectedSourcePost || $formData['source_type'] === 'creative')
<div class="ad-subsection" x-cloak x-show="$wire.formData.placement_flags.includes('reels') && $wire.formData.source_type === 'creative' && !$wire.formData.product_mode && $wire.formData.media_type === 'image'"><h3 class="ad-field-label"><x-ads.icon name="film-02" type="line" />{{ __('business/ads.builder.reels_video') }}</h3><p>{{ __('business/ads.builder.reels_help') }}</p>
<x-ads.upload field="reelsCreative" :video="true" :temporary="$reelsCreative" :media="$removeReels ? null : $adData->reelsMedia" />
</div>
@endif
@endif

<div class="ad-subsection" x-cloak x-show="reelsEnabled" data-creative-control tabindex="-1"
    x-data="{ get x() { return ($wire.formData.media_presentation?.reels?.asset ?? null) === (previewAsset?.reels_framing_key ?? null) ? ($wire.formData.media_presentation?.reels?.x ?? 50) : 50 },
        get y() { return ($wire.formData.media_presentation?.reels?.asset ?? null) === (previewAsset?.reels_framing_key ?? null) ? ($wire.formData.media_presentation?.reels?.y ?? 50) : 50 } }">
    <h3 class="ad-field-label">{{ __('business/ads.builder.crop_title') }}</h3>
    <p class="ad-help" role="status" x-show="campaignReelsPending">{{ __('Your Reels video is still being prepared.') }}</p>
    <p class="ad-help" x-show="!reelsMediaUrl && !campaignReelsPending">{{ __('Choose a video for Reels, or turn off the Reels placement.') }}</p>
    <p class="ad-help" role="status" x-show="reelsMediaUrl && !campaignReelsPending && !reelsFramingRequired">{{ __('Your 9:16 video is ready for Reels.') }}</p>
    <button type="button" class="ad-button" x-show="$wire.formData.placement_flags.length > 1"
        x-on:click="turnOffReels()">{{ __('Turn off Reels') }}</button>
    <div x-show="reelsFramingRequired" x-data="{ expanded: false }" x-on:keydown.escape.stop="expanded = false">
    <button type="button" class="ad-button ad-mobile-crop-button" x-show="!previewDesktop" x-on:click="expanded = true; $nextTick(() => $refs.closeCrop.focus())">
        {{ __('Review Reels crop') }}
    </button>
    <div class="ad-reels-crop-controls" x-show="previewDesktop || expanded"
        :class="{ 'is-expanded': !previewDesktop && expanded }" :role="!previewDesktop && expanded ? 'dialog' : null"
        :aria-modal="!previewDesktop && expanded ? 'true' : null" aria-label="{{ __('business/ads.builder.crop_title') }}">
    <button type="button" class="ad-button" x-ref="closeCrop" x-show="!previewDesktop" x-on:click="expanded = false">{{ __('Close') }}</button>
    <p class="ad-help">{{ __('business/ads.builder.crop_help') }}</p>
    <div class="ad-preview ad-preview-media ad-reels-crop" style="max-width:280px">
        <template x-if="reelsFramingRequired && (previewDesktop || expanded)">
            <video :src="reelsMediaUrl" controls muted playsinline preload="metadata" :style="{ objectPosition: x + '% ' + y + '%' }"></video>
        </template>
    </div>
    <label class="ad-field-label" for="reels-crop-x">{{ __('business/ads.builder.crop_horizontal') }}</label>
    <input id="reels-crop-x" type="range" min="0" max="100" :value="x" @input="setCrop(Number($event.target.value), Number(y))">
    <label class="ad-field-label" for="reels-crop-y">{{ __('business/ads.builder.crop_vertical') }}</label>
    <input id="reels-crop-y" type="range" min="0" max="100" :value="y" @input="setCrop(Number(x), Number($event.target.value))">
    <button type="button" class="ad-button" @click="setCrop(Number(x), Number(y), true); expanded = false"
        :aria-pressed="String(reelsFramingApproved)">{{ __('Use this framing') }}</button>
    </div>
    </div>
    @error('formData.media_presentation')<p role="alert" class="ad-error" data-creative-error>{{ $message }}</p>@enderror
    @error('reelsCreative')<p role="alert" class="ad-error" data-creative-error>{{ $message }}</p>@enderror
</div>
