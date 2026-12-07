@php
    $formats = collect(\App\Http\Controllers\Business\Ads\AdCreativeUploadController::EXTENSIONS);
    $extensions = fn ($type) => $formats->filter(fn ($values, $mime) => str_starts_with($mime, $type.'/'))->flatten()->unique()->sort()->values();
    $imageAccept = $extensions('image')->map(fn ($value) => '.'.$value)->implode(',');
    $videoAccept = $extensions('video')->map(fn ($value) => '.'.$value)->implode(',');
    $imageLimit = \App\Services\Ad\AdCreativeTransfer::imageLimit();
    $videoLimit = (int) config('media.uploads.video.max_bytes');
    $videoDuration = (int) config('ads.ad.validation.video.max_duration_seconds');
@endphp
<div class="ad-subsection ad-campaign-creatives" data-creative-control tabindex="-1"
    wire:ignore
    data-saved-endpoint="{{ $adData->exists ? route('business.ads.creative.status', $adData) : '' }}"
    x-data="campaignCreatives(@js([
        'manifest' => $creativeManifest,
        'initial' => $creativeRows,
        'staging' => route('business.ads.creative.staging', $editorToken),
        'saved' => $adData->exists ? route('business.ads.creative.status', $adData) : null,
        'account' => $adData->user_id,
        'limits' => [
            'image' => $imageLimit, 'video' => $videoLimit, 'duration' => $videoDuration,
        ],
        'messages' => [
            'registering' => __('Checking media…'), 'queued' => __('Queued'), 'uploading' => __('Uploading'),
            'processing' => __('Processing'), 'ready' => __('Ready'), 'failed' => __('Upload failed'),
            'invalid' => __('business/ads.builder.invalid_media'),
            'duration' => __('This video exceeds the allowed duration.'),
            'reselect' => __('Select this file again to continue.'),
            'sameFile' => __('Select the original file to resume, or choose a replacement.'),
            'mediaMode' => __('business/ads.builder.image_or_video_help'),
            'singleVideo' => __('business/ads.builder.one_video_only'),
        ],
    ]))">
    <p class="ad-help" x-show="$wire.formData.source_type === 'creative'">{{ __('business/ads.builder.image_or_video_help') }}</p>
    <p class="ad-error" x-show="notice" x-text="notice" role="alert"></p>
    <div class="ad-options" x-show="!$wire.formData.product_mode">
        <label class="ad-button ad-file-button" x-show="$wire.formData.source_type === 'creative'">
            <x-ads.icon name="image-05" type="line" />{{ __('Add images') }}
            <input id="ad-file-creative" type="file" class="sr-only" multiple accept="{{ $imageAccept }}"
                :disabled="mediaMode === 'video' || mediaMode === 'mixed'"
                x-on:change="add($event.target, 'image')">
        </label>
        <label class="ad-button ad-file-button" x-show="$wire.formData.source_type === 'creative'">
            <x-ads.icon name="film-02" type="line" />{{ __('Add videos') }}
            <input type="file" class="sr-only" accept="{{ $videoAccept }}"
                :disabled="mediaMode !== null" x-on:change="add($event.target, 'video')">
        </label>
    </div>
    <ol class="ad-campaign-creative-list" x-show="!$wire.formData.product_mode && rows.length">
        <template x-for="(row, index) in rows" :key="row.entry.id">
            <li x-show="row.entry.reels_only || $wire.formData.source_type === 'creative'">
                <div class="ad-campaign-creative-thumb">
                    <template x-if="asset(row)?.type === 'video' && asset(row)?.thumbnail_url">
                        <img :src="asset(row).thumbnail_url" alt="" loading="lazy">
                    </template>
                    <template x-if="asset(row)?.type === 'video' && !asset(row)?.thumbnail_url">
                        <x-ads.icon name="film-02" type="line" />
                    </template>
                    <template x-if="asset(row)?.type !== 'video' && asset(row)?.source_url">
                        <img :src="asset(row).source_url" alt="" loading="lazy">
                    </template>
                </div>
                <div class="ad-campaign-creative-status">
                    <strong x-text="status(row)?.name || row.name || (asset(row)?.type === 'video' ? @js(__('Video')) : @js(__('Image')))"></strong>
                    <span role="status" x-text="statusText(row)"></span>
                    <progress x-show="status(row)?.status === 'uploading'" max="100" :value="status(row)?.progress || 0" aria-label="{{ __('Upload progress') }}"></progress>
                </div>
                <div class="ad-options ad-campaign-creative-actions">
                    <button type="button" class="ad-button" x-show="status(row)?.status === 'failed' && !status(row)?.needs_file"
                        :disabled="Boolean(status(row)?.retrying)" x-on:click="retry(row)">{{ __('Retry') }}</button>
                    <label class="ad-button ad-file-button" x-show="status(row)?.needs_file">
                        {{ __('Select file') }}
                        <input type="file" class="sr-only" x-on:change="if ($event.target.files[0]) resumeFile(row, $event.target.files[0]); $event.target.value = ''">
                    </label>
                    <label class="ad-button ad-file-button">
                        {{ __('Replace') }}
                        <input type="file" class="sr-only" :accept="asset(row)?.type === 'video' ? @js($videoAccept) : @js($imageAccept)"
                            x-on:change="replace(row, $event.target)">
                    </label>
                    <button type="button" class="ad-button" x-show="row.replacement" x-on:click="cancelReplacement(row)">{{ __('Cancel replacement') }}</button>
                    <button type="button" class="ad-button" x-on:click="remove(row)">{{ __('Remove') }}</button>
                    <button type="button" class="ad-button" :disabled="index === 0" x-on:click="reorder(row, -1)" aria-label="{{ __('Move up') }}">↑</button>
                    <button type="button" class="ad-button" :disabled="index === rows.length - 1" x-on:click="reorder(row, 1)" aria-label="{{ __('Move down') }}">↓</button>
                </div>
            </li>
        </template>
    </ol>
</div>
@error('creative')<p role="alert" class="ad-error" data-creative-error data-creative-control tabindex="-1">{{ $message }}</p>@enderror
