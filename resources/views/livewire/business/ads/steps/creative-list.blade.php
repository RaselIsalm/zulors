<div class="ad-subsection ad-campaign-creatives"
    wire:ignore
    data-saved-endpoint="{{ $adData->exists ? route('business.ads.creative.status', $adData) : '' }}"
    x-data="campaignCreatives(@js([
        'manifest' => $creativeManifest,
        'initial' => $creativeRows,
        'staging' => route('business.ads.creative.staging', $editorToken),
        'saved' => $adData->exists ? route('business.ads.creative.status', $adData) : null,
        'account' => $adData->user_id,
        'limits' => [
            'image' => \App\Services\Ad\AdCreativeTransfer::imageLimit(),
            'video' => (int) config('media.uploads.video.max_bytes'),
            'duration' => (int) config('ads.ad.validation.video.max_duration_seconds'),
        ],
        'messages' => [
            'registering' => __('Checking media…'), 'queued' => __('Queued'), 'uploading' => __('Uploading'),
            'processing' => __('Processing'), 'ready' => __('Ready'), 'failed' => __('Upload failed'),
            'invalid' => __('business/ads.builder.invalid_media'),
            'duration' => __('This video exceeds the allowed duration.'),
            'reselect' => __('Select this file again to continue.'),
            'sameFile' => __('Select the original file to resume, or choose a replacement.'),
        ],
    ]))">
    <div class="ad-options" x-show="!$wire.formData.product_mode">
        <label class="ad-button ad-file-button" x-show="$wire.formData.source_type === 'creative'">
            <x-ads.icon name="image-05" type="line" />{{ __('Add images') }}
            <input id="ad-file-creative" type="file" class="sr-only" multiple accept="image/jpeg,image/png,image/webp"
                x-on:change="add($event.target, 'image')">
        </label>
        <label class="ad-button ad-file-button" x-show="$wire.formData.source_type === 'creative'">
            <x-ads.icon name="film-02" type="line" />{{ __('Add videos') }}
            <input type="file" class="sr-only" multiple accept="video/*" x-on:change="add($event.target, 'video')">
        </label>
        <label class="ad-button ad-file-button">
            <x-ads.icon name="film-02" type="line" />{{ __('Add Reels video') }}
            <input type="file" class="sr-only" accept="video/*" x-on:change="add($event.target, 'video', true)">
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
                    <strong x-text="status(row)?.name || (asset(row)?.type === 'video' ? @js(__('Video')) : @js(__('Image')))"></strong>
                    <small x-show="row.entry.reels_only">{{ __('Reels only') }}</small>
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
                        <input type="file" class="sr-only" :accept="asset(row)?.type === 'video' ? 'video/*' : 'image/jpeg,image/png,image/webp'"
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
    <label x-show="!$wire.formData.product_mode && ($wire.formData.placement_flags.includes('reels') || videos.length)" class="ad-field-label">
        {{ __('Reels video') }}
        <select :value="reelsId || ''" x-on:change="selectReels($event.target.value)">
            <option value="">{{ __('Choose a video') }}</option>
            <template x-for="(row, index) in videos.filter(row => row.entry.reels_only || $wire.formData.source_type === 'creative')" :key="row.entry.id">
                <option :value="row.entry.id" :selected="row.entry.id === reelsId" x-text="status(row)?.name || @js(__('Video')) + ' ' + (index + 1)"></option>
            </template>
        </select>
    </label>
</div>
<x-ads.error field="creative" />
<x-ads.error field="reelsCreative" />
