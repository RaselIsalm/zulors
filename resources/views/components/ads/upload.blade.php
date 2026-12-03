@props(['field', 'video' => false, 'temporary' => null, 'media' => null])
<div class="ad-upload" x-data="{ uploading: false, progress: 0, failed: false }"
    x-on:livewire-upload-start="uploading = true; failed = false; progress = 0"
    x-on:livewire-upload-progress="progress = $event.detail.progress"
    x-on:livewire-upload-finish="uploading = false"
    x-on:livewire-upload-error="uploading = false; failed = true"
    x-on:livewire-upload-cancel="uploading = false">
    <label for="ad-file-{{ $field }}" class="ad-field-label"><x-ads.icon name="upload-01" type="line" />{{ __('business/ads.form.' . ($video ? 'upload_video' : 'upload_image')) }}</label>
    <p class="ad-help" id="ad-file-{{ $field }}-help">{{ $video ? __('business/ads.form.video_helper', ['seconds' => config('ads.ad.validation.video.max_duration_seconds'), 'size' => config('ads.ad.validation.video.max') / 1024]) : __('business/ads.builder.image_help', ['size' => config('ads.ad.validation.creative.max') / 1024]) }}</p>
    <input id="ad-file-{{ $field }}" type="file" wire:model="{{ $field }}" @if($field === 'creative') x-bind:accept="$wire.formData.media_type === 'video' ? 'video/mp4,video/webm,video/quicktime' : 'image/jpeg,image/png,image/webp,image/gif'" @endif accept="{{ $video ? 'video/mp4,video/webm,video/quicktime' : 'image/jpeg,image/png,image/webp,image/gif' }}" aria-describedby="ad-file-{{ $field }}-help error-{{ $field }}" aria-invalid="{{ $errors->has($field) ? 'true' : 'false' }}">
    <div x-cloak x-show="uploading" role="status"><p>{{ __('business/ads.builder.uploading') }} <span x-text="progress + '%'"></span></p><progress max="100" x-bind:value="progress" aria-label="{{ __('business/ads.builder.uploading') }}"></progress></div>
    <p x-cloak x-show="failed" class="ad-error" role="alert">{{ __('business/ads.builder.upload_error') }}</p>
    <p wire:loading wire:target="{{ $field }}" class="ad-help" role="status">{{ __('business/ads.builder.checking_media') }}</p>
    @if($temporary || $media)
        <div class="ad-upload-local-preview">
            @if($video)
                <video src="{{ $temporary ? $temporary->temporaryUrl() : $media->source_url }}" controls muted playsinline preload="metadata"></video>
            @else
                <img src="{{ $temporary ? $temporary->temporaryUrl() : $media->source_url }}" alt="{{ __('business/ads.builder.creative_preview') }}">
            @endif
        </div>
        <div class="ad-upload-summary">
            <x-ads.icon :name="$video ? 'film-02' : 'image-05'" type="line" />
            <span>{{ $temporary ? $temporary->getClientOriginalName() : __('business/ads.builder.saved_creative') }}</span>
            <button type="button" class="ad-button" wire:click="{{ $field === 'creative' ? 'deleteAdCreative' : 'deleteReelsCreative' }}" wire:loading.attr="disabled"><x-ads.icon name="trash-04" type="line" />{{ __('business/ads.builder.remove') }}</button>
        </div>
    @endif
    <x-ads.error :field="$field" />
</div>
