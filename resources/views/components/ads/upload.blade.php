@props(['field', 'video' => false, 'temporary' => null, 'media' => null])
<div class="ad-upload" x-data="{
    uploading: false, progress: 0, failed: false, removing: false, removeError: false,
    get videoMode() { return @js($field === 'creative') ? this.$wire.formData.media_type === 'video' : @js($video); },
    async removeMedia() {
        if (this.removing) return;
        this.removing = true;
        this.failed = this.removeError = false;
        if (this.uploading) this.$wire.$cancelUpload(@js($field));
        this.$refs.file.value = '';
        try {
            await this.$wire.$call(@js($field === 'creative' ? 'deleteAdCreative' : 'deleteReelsCreative'));
            this.$dispatch('ad-fallback-preview', { field: @js($field), file: null });
        } catch {
            this.removeError = true;
        } finally {
            this.removing = false;
            this.$nextTick(() => this.$refs.file?.focus({ preventScroll: true }));
        }
    }
}" x-bind:data-removing-media="removing"
    x-on:livewire-upload-start="uploading = true; failed = false; progress = 0; $dispatch('ad-fallback-progress', { field: @js($field), uploading: true })"
    x-on:livewire-upload-progress="progress = $event.detail.progress"
    x-on:livewire-upload-finish="uploading = false; $dispatch('ad-fallback-progress', { field: @js($field), uploading: false })"
    x-on:livewire-upload-error="uploading = false; failed = true; $dispatch('ad-fallback-progress', { field: @js($field), uploading: false, failed: true }); $dispatch('ad-fallback-preview', { field: @js($field), file: null })"
    x-on:livewire-upload-cancel="uploading = false; $dispatch('ad-fallback-progress', { field: @js($field), uploading: false, failed: true }); $dispatch('ad-fallback-preview', { field: @js($field), file: null })">
    <label for="ad-file-{{ $field }}" class="ad-field-label"><x-ads.icon name="upload-01" type="line" /><span x-text="videoMode ? @js(__('business/ads.form.upload_video')) : @js(__('business/ads.form.upload_image'))">{{ __('business/ads.form.' . ($video ? 'upload_video' : 'upload_image')) }}</span></label>
    <p class="ad-help" id="ad-file-{{ $field }}-help"><span x-cloak x-show="videoMode">{{ __('business/ads.form.video_helper', ['seconds' => config('ads.ad.validation.video.max_duration_seconds'), 'size' => config('ads.ad.validation.video.max') / 1024]) }}</span>
        <span x-cloak x-show="!videoMode">{{ __('business/ads.builder.image_help', ['size' => config('ads.ad.validation.creative.max') / 1024]) }}</span></p>
    <input id="ad-file-{{ $field }}" type="file" x-ref="file" x-bind:disabled="removing" wire:model="{{ $field }}"
        x-on:change="$dispatch('ad-fallback-preview', { field: @js($field), file: $event.target.files[0] })"
        @if($field === 'creative') x-bind:accept="$wire.formData.media_type === 'video' ? 'video/mp4,video/webm,video/quicktime' : 'image/jpeg,image/png,image/webp,image/gif'" @endif accept="{{ $video ? 'video/mp4,video/webm,video/quicktime' : 'image/jpeg,image/png,image/webp,image/gif' }}" aria-describedby="ad-file-{{ $field }}-help error-{{ $field }}" aria-invalid="{{ $errors->has($field) ? 'true' : 'false' }}">
    <div x-cloak x-show="uploading" role="status"><p>{{ __('business/ads.builder.uploading') }} <span x-text="progress + '%'"></span></p><progress max="100" x-bind:value="progress" aria-label="{{ __('business/ads.builder.uploading') }}"></progress></div>
    <p x-cloak x-show="failed" class="ad-error" role="alert">{{ __('business/ads.builder.upload_error') }}</p>
    <p wire:loading wire:target="{{ $field }}" class="ad-help" role="status">{{ __('business/ads.builder.checking_media') }}</p>
    <p x-cloak x-show="removeError" class="ad-error" role="alert">{{ __('business/ads.builder.creative_remove_failed') }}</p>
    <p x-cloak x-show="removing" class="ad-help" role="status">{{ __('business/ads.builder.removing_creative') }}</p>
    @if($temporary || $media)
        <div x-show="!removing && videoMode === @js($video)">
        <div class="ad-upload-local-preview">
            @if($video)
                <template x-if="visibleStep === 2">
                    <video src="{{ $temporary ? $temporary->temporaryUrl() : $media->source_url }}" controls muted playsinline preload="metadata"></video>
                </template>
            @else
                <img loading="lazy" src="{{ $temporary ? $temporary->temporaryUrl() : $media->source_url }}" alt="{{ __('business/ads.builder.creative_preview') }}">
            @endif
        </div>
        <div class="ad-upload-summary">
            <x-ads.icon :name="$video ? 'film-02' : 'image-05'" type="line" />
            <span>{{ $temporary ? $temporary->getClientOriginalName() : __('business/ads.builder.saved_creative') }}</span>
            <button type="button" class="ad-button" x-on:click="removeMedia()"><x-ads.icon name="trash-04" type="line" />{{ __('business/ads.builder.remove') }}</button>
        </div>
        </div>
    @endif
    <x-ads.error :field="$field" />
</div>
