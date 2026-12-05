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
<div class="ad-subsection" x-cloak x-show="$wire.formData.placement_flags.includes('reels')"><h3 class="ad-field-label"><x-ads.icon name="film-02" type="line" />{{ __('business/ads.builder.reels_video') }}</h3><p>{{ __('business/ads.builder.reels_help') }}</p>
<x-ads.upload field="reelsCreative" :video="true" :temporary="$reelsCreative" :media="$removeReels ? null : $adData->reelsMedia" />
</div>
@endif
@endif

<div class="ad-subsection" x-cloak x-show="$wire.formData.placement_flags.includes('reels') && reelsMediaUrl"
    x-data="{ get x() { return $wire.formData.media_presentation?.reels?.x ?? 50 },
        get y() { return $wire.formData.media_presentation?.reels?.y ?? 50 } }">
    <h3 class="ad-field-label">{{ __('business/ads.builder.crop_title') }}</h3>
    <p class="ad-help">{{ __('business/ads.builder.crop_help') }}</p>
    <div class="ad-preview ad-preview-media ad-reels-crop" style="max-width:280px">
        <template x-if="visibleStep === 2 && reelsMediaUrl && $wire.formData.placement_flags.includes('reels')">
            <video :src="reelsMediaUrl" controls muted playsinline preload="metadata" :style="{ objectPosition: x + '% ' + y + '%' }"></video>
        </template>
    </div>
    <label class="ad-field-label" for="reels-crop-x">{{ __('business/ads.builder.crop_horizontal') }}</label>
    <input id="reels-crop-x" type="range" min="0" max="100" :value="x" @input="setCrop(Number($event.target.value), Number(y))">
    <label class="ad-field-label" for="reels-crop-y">{{ __('business/ads.builder.crop_vertical') }}</label>
    <input id="reels-crop-y" type="range" min="0" max="100" :value="y" @input="setCrop(Number(x), Number($event.target.value))">
    <label class="ad-field-label"><input type="checkbox" @change="setCrop(Number(x), Number(y), $event.target.checked)" :disabled="creativeTransfer.id && creativeTransfer.status !== 'ready' || campaignReelsPending" :checked="Boolean($wire.formData.media_presentation?.reels?.approved)"> {{ __('business/ads.builder.crop_approve') }}</label>
    <x-ads.error field="formData.media_presentation" />
</div>
