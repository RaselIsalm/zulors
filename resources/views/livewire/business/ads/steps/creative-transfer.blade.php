<div class="ad-upload" x-data="adCreativeTransfer($el.dataset)" wire:key="ad-direct-creative"
    data-upload-endpoint="{{ $adData->exists ? route('business.ads.creative.status', $adData) : '' }}"
    data-staging-endpoint="{{ $editorToken ? route('business.ads.creative.staging', $editorToken) : '' }}"
    data-max-video="{{ config('media.uploads.video.max_bytes') }}"
    data-max-image="{{ \App\Services\Ad\AdCreativeTransfer::imageLimit() }}"
    data-max-duration="{{ config('ads.ad.validation.video.max_duration_seconds', 30) }}">
    <label for="ad-file-creative" class="ad-field-label">
        <x-ads.icon name="upload-01" type="line" />
        <span x-text="selectedType === 'video' ? @js(__('business/ads.form.upload_video')) : @js(__('business/ads.form.upload_image'))"></span>
    </label>
    <p id="ad-file-creative-help" class="ad-help">
        <span x-show="selectedType === 'video'">{{ __('business/ads.builder.direct_video_help', [
            'seconds' => config('ads.ad.validation.video.max_duration_seconds', 30),
            'size' => file_size_format(config('media.uploads.video.max_bytes')),
        ]) }}</span>
        <span x-show="selectedType === 'image'">{{ __('business/ads.builder.direct_image_help', [
            'size' => file_size_format(\App\Services\Ad\AdCreativeTransfer::imageLimit()),
        ]) }}</span>
    </p>
    <input id="ad-file-creative" data-ad-direct-file x-ref="file" type="file" x-on:change="choose($el)"
        x-bind:disabled="loadingSelection || Boolean(upload.published)"
        x-bind:accept="selectedType === 'video' ? 'video/*,.mp4,.webm,.mov,.avi,.mpeg,.mkv' : 'image/jpeg,image/png,image/webp'"
        aria-describedby="ad-file-creative-help">
    <div class="ad-upload-local-preview" x-cloak x-show="preview && previewType === selectedType">
        <template x-if="visibleStep === 2 && preview && previewType === 'video'"><video x-bind:src="preview" controls playsinline preload="metadata"></video></template>
        <template x-if="preview && previewType === 'image'"><img x-bind:src="preview" alt="{{ __('business/ads.builder.creative_preview') }}"></template>
    </div>
    <div x-cloak x-show="hasSelection || (localSelection && previewType === selectedType)" class="ad-upload-summary">
        <x-ads.icon name="file-02" type="line" />
        <span x-text="previewType === selectedType && localName ? localName : upload.name"></span>
        <button type="button" class="ad-button" x-on:click="remove()" x-bind:disabled="Boolean(upload.published)"><x-ads.icon name="trash-04" type="line" />{{ __('business/ads.builder.remove') }}</button>
    </div>
    <div x-cloak x-show="previewType === selectedType && phase === 'uploading'" role="status">
        <p>{{ __('business/ads.builder.uploading') }} <span x-text="progress + '%'"></span></p>
        <progress max="100" x-bind:value="progress" aria-label="{{ __('business/ads.builder.uploading') }}"></progress>
    </div>
    <p x-cloak x-show="previewType === selectedType && phase === 'starting'" role="status">{{ __('business/ads.builder.checking_media') }}</p>
    <p x-cloak x-show="selectedAttempt && phase === 'removing'" role="status">{{ __('business/ads.builder.removing_creative') }}</p>
    <p x-cloak x-show="hasSelection && upload.status === 'processing'" role="status">{{ __('business/ads.builder.processing_creative') }}</p>
    <p x-cloak x-show="hasSelection && upload.status === 'ready'" class="ad-help" role="status">{{ __('business/ads.builder.creative_ready') }}</p>
    <p x-cloak x-show="hasSelection && upload.status === 'uploading' && !phase && !error" class="ad-help">{{ __('business/ads.builder.resume_creative') }}</p>
    <p x-cloak x-show="(selectedAttempt && error === 'duration_limit') || (hasSelection && upload.error === 'duration_limit')" class="ad-error" role="alert">
        {{ __('business/ads.form.video_duration_limit', ['seconds' => config('ads.ad.validation.video.max_duration_seconds', 30)]) }}
    </p>
    <p x-cloak x-show="selectedAttempt && error === 'size_limit'" class="ad-error" role="alert">{{ __('business/ads.builder.creative_size_limit') }}</p>
    <p x-cloak x-show="selectedAttempt && error === 'file_type'" class="ad-error" role="alert">{{ __('business/ads.builder.creative_file_type') }}</p>
    <p x-cloak x-show="(selectedAttempt && error === 'invalid_media') || (hasSelection && upload.error === 'invalid_media')" class="ad-error" role="alert">{{ __('business/ads.builder.invalid_media') }}</p>
    <p x-cloak x-show="selectedAttempt && error === 'conflict'" class="ad-error" role="alert">{{ __('business/ads.builder.creative_changed') }}</p>
    <p x-cloak x-show="selectedAttempt && error === 'remove_failed'" class="ad-error" role="alert">{{ __('business/ads.builder.creative_remove_failed') }}</p>
    <div x-cloak x-show="selectedAttempt && ['user_capacity_full', 'video_capacity_full', 'video_backlog', 'publishing_paused'].includes(error)">
        <p x-show="error === 'user_capacity_full'" class="ad-error" role="alert">{{ __('business/ads.builder.user_capacity_full') }}</p>
        <p x-show="error === 'video_capacity_full'" class="ad-error" role="alert">{{ __('business/ads.builder.video_capacity_full') }}</p>
        <p x-show="error === 'video_backlog'" class="ad-error" role="alert">{{ __('business/ads.builder.video_backlog') }}</p>
        <p x-show="error === 'publishing_paused'" class="ad-error" role="alert">{{ __('business/ads.builder.publishing_paused') }}</p>
    </div>
    <div x-cloak x-show="error === 'status_failed' || (selectedAttempt && ['connection', 'start_failed', 'rate_limited'].includes(error)) || (hasSelection && upload.error === 'processing_failed')">
        <p x-show="error === 'start_failed'" class="ad-error" role="alert">{{ __('business/ads.builder.creative_retry_selection') }}</p>
        <p x-show="error === 'rate_limited'" class="ad-error" role="alert">{{ __('business/ads.builder.rate_limited') }}</p>
        <p x-show="error !== 'start_failed' && error !== 'rate_limited'" class="ad-error" role="alert">{{ __('business/ads.builder.upload_error') }}</p>
        <button type="button" class="ad-button" x-on:click="retry()" x-bind:disabled="Boolean(phase)">{{ __('business/ads.form.retry_posts') }}</button>
    </div>
    <x-ads.error field="creative" />
</div>
