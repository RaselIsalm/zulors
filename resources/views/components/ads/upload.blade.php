@props(['video' => false, 'imageOnly' => false, 'temporary' => null, 'media' => null, 'images' => []])
@php
    $images = $video && !$imageOnly ? [] : $images;
    $field = 'creative';
    $inputId = $imageOnly ? 'ad-file-images' : 'ad-file-creative';
    $files = is_array($temporary) ? $temporary : array_filter([$temporary]);
    $firstFile = $files[0] ?? null;
@endphp
<div class="ad-upload" x-data="{
    uploading: false, progress: 0, failed: false, removing: false, removeError: false,
    get videoMode() { return !@js($imageOnly) && this.$wire.formData.media_type === 'video'; },
    photoBusy: false,
    async changePhoto(key, remove = true) {
        if (this.photoBusy) return;
        this.photoBusy = true;
        try {
            await this.$wire.$call('setCreativeImageRemoved', key, remove);
        } finally {
            this.photoBusy = false;
        }
    },
    async removeMedia() {
        if (this.removing) return;
        this.removing = true;
        this.failed = this.removeError = false;
        if (this.uploading) this.$wire.$cancelUpload(@js($field));
        this.$refs.file.value = '';
        try {
            await this.$wire.deleteAdCreative();
        } catch {
            this.removeError = true;
        } finally {
            this.removing = false;
            this.$nextTick(() => this.$refs.file?.focus({ preventScroll: true }));
        }
    }
}" x-bind:data-removing-media="removing || photoBusy"
    x-on:livewire-upload-start="uploading = true; failed = false; progress = 0"
    x-on:livewire-upload-progress="progress = $event.detail.progress"
    x-on:livewire-upload-finish="uploading = false; if (!videoMode) $refs.file.value = ''"
    x-on:livewire-upload-error="uploading = false; failed = true"
    x-on:livewire-upload-cancel="uploading = false">
    <label for="{{ $inputId }}" class="ad-field-label"><x-ads.icon name="upload-01" type="line" /><span x-text="videoMode ? @js(__('business/ads.form.upload_video')) : @js(__('business/ads.builder.upload_images'))">{{ __('business/ads.form.' . ($video ? 'upload_video' : 'upload_image')) }}</span></label>
    <p class="ad-help" id="{{ $inputId }}-help"><span x-cloak x-show="videoMode">{{ __('business/ads.form.video_helper', ['seconds' => config('ads.ad.validation.video.max_duration_seconds'), 'size' => config('ads.ad.validation.video.max') / 1024]) }}</span>
        <span x-cloak x-show="!videoMode">{{ __('business/ads.builder.gallery_help', ['count' => config('post.max_images_count', 10), 'size' => config('ads.ad.validation.creative.max') / 1024]) }}</span></p>
    <input id="{{ $inputId }}" x-bind:multiple="!videoMode" type="file" x-ref="file" x-bind:disabled="removing || uploading || photoBusy || Boolean(pendingAction) || (@js($imageOnly) && $wire.formData.media_type === 'video')" wire:model="{{ $field }}" x-bind:accept="videoMode ? 'video/mp4,video/webm,video/quicktime' : 'image/jpeg,image/png,image/webp,image/gif'" accept="{{ $video ? 'video/mp4,video/webm,video/quicktime' : 'image/jpeg,image/png,image/webp,image/gif' }}" aria-describedby="{{ $inputId }}-help error-{{ $field }}" aria-invalid="{{ $errors->has($field) ? 'true' : 'false' }}">
    <div x-cloak x-show="uploading" role="status"><p>{{ __('business/ads.builder.uploading') }} <span x-text="progress + '%'"></span></p><progress max="100" x-bind:value="progress" aria-label="{{ __('business/ads.builder.uploading') }}"></progress></div>
    <p x-cloak x-show="failed" class="ad-error" role="alert">{{ __('business/ads.builder.upload_error') }}</p>
    <p wire:loading wire:target="{{ $field }}" class="ad-help" role="status">{{ __('business/ads.builder.checking_media') }}</p>
    <p x-cloak x-show="removeError" class="ad-error" role="alert">{{ __('business/ads.builder.creative_remove_failed') }}</p>
    <p x-cloak x-show="removing" class="ad-help" role="status">{{ __('business/ads.builder.removing_creative') }}</p>
    @php
        $undoKey = array_key_last($this->removedImages);
        $undoRemaining = ($this->removedImages[$undoKey] ?? 0) - now()->getTimestampMs();
    @endphp
    @if($undoRemaining > 0)
        <div wire:key="undo-{{ $undoKey }}-{{ $this->removedImages[$undoKey] }}"
            x-data="{ available: true, timer: null, init() { this.timer = setTimeout(() => this.available = false, @js($undoRemaining)); }, destroy() { clearTimeout(this.timer); } }"
            x-show="available" class="ad-upload-summary" role="status">
            <span>{{ __('business/ads.builder.image_removed') }}</span>
            <button type="button" class="ad-button" :disabled="photoBusy || uploading || Boolean(pendingAction)"
                @click="changePhoto(@js($undoKey), false)">{{ __('business/ads.builder.undo_image') }}</button>
        </div>
    @endif
    @if($images || ($video && ($temporary || $media)))
        <div wire:key="ad-upload-preview-{{ $images ? 'image' : 'video' }}" x-show="!removing">
            @if($images)
                <div x-show="!videoMode"><x-ads.image-layout :images="$images" removable /></div>
            @elseif($video && ($firstFile || $media?->type->isVideo()))
                <div class="ad-upload-local-preview" x-show="videoMode">
                    <template x-if="visibleStep === 2">
                        <video src="{{ $firstFile ? $firstFile->temporaryUrl() : $media->source_url }}" controls muted playsinline preload="metadata"></video>
                    </template>
                </div>
            @endif
            <div class="ad-upload-summary" x-show="@js((bool) $images) ? !videoMode : videoMode">
                <x-ads.icon :name="$video ? 'film-02' : 'image-05'" type="line" />
                <div>
                    @forelse($images ? array_column($images, 'name') : array_map(fn ($file) => $file->getClientOriginalName(), $files) as $filename)
                        <div>{{ $filename }}</div>
                    @empty
                        <span>{{ __('business/ads.builder.saved_creative') }}</span>
                    @endforelse
                </div>
                <button x-show="videoMode" type="button" class="ad-button" x-on:click="removeMedia()"><x-ads.icon name="trash-04" type="line" />{{ __('business/ads.builder.remove') }}</button>
            </div>
        </div>
    @endif
    <x-ads.error :field="$field" />
</div>
