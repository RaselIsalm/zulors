@if($formData['source_type'] === 'post')
@include('livewire.business.ads.steps.post-picker')
@else
<fieldset><legend class="ad-field-label">{{ __('business/ads.form.media_type') }}</legend><div class="ad-options">
@foreach(['image' => 'image-05', 'video' => 'video-recorder'] as $type => $icon)
<button type="button" wire:click="setMediaType('{{ $type }}')" class="ad-choice {{ $formData['media_type'] === $type ? 'is-selected' : '' }}" aria-pressed="{{ $formData['media_type'] === $type ? 'true' : 'false' }}"><span class="ad-icon" aria-hidden="true"><x-ui-icon :name="$icon" type="line" /></span>{{ __('labels.' . $type) }}</button>
@endforeach</div></fieldset>
<x-ads.upload field="creative" :video="$formData['media_type'] === 'video'" :temporary="$creative" :media="$removeMain ? null : $adMedia->first()" />
@endif
@if(in_array('reels', $formData['placement_flags'] ?? [], true))
<div class="ad-subsection"><h3>{{ __('business/ads.builder.reels_video') }}</h3><p>{{ __('business/ads.builder.reels_help') }}</p>
<x-ads.upload field="reelsCreative" :video="true" :temporary="$reelsCreative" :media="$removeReels ? null : $adData->reelsMedia" />
</div>
@endif
