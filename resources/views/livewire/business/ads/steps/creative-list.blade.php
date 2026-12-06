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
        'placementRotation' => config('ads.campaign_creative_delivery'),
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
        ],
    ]))">
    <div class="ad-options" x-show="!$wire.formData.product_mode">
        <label class="ad-button ad-file-button" x-show="$wire.formData.source_type === 'creative'">
            <x-ads.icon name="image-05" type="line" />{{ __('Add images') }}
            <input id="ad-file-creative" type="file" class="sr-only" multiple accept="{{ $imageAccept }}" aria-describedby="campaign-image-limits"
                x-on:change="add($event.target, 'image')">
        </label>
        <label class="ad-button ad-file-button" x-show="$wire.formData.source_type === 'creative'">
            <x-ads.icon name="film-02" type="line" />{{ __('Add videos') }}
            <input type="file" class="sr-only" multiple accept="{{ $videoAccept }}" aria-describedby="campaign-video-limits" x-on:change="add($event.target, 'video')">
        </label>
        <label class="ad-button ad-file-button">
            <x-ads.icon name="film-02" type="line" />{{ __('Add Reels video') }}
            <input type="file" class="sr-only" accept="{{ $videoAccept }}" aria-describedby="campaign-video-limits" x-on:change="add($event.target, 'video', true)">
        </label>
    </div>
    @if(config('ads.campaign_media_library'))
        @include('livewire.business.ads.steps.media-library')
    @endif
    <p class="ad-help" id="campaign-image-limits" x-show="$wire.formData.source_type === 'creative' && !$wire.formData.product_mode">
        {{ __('Images: :formats, up to :size per file.', ['formats' => $extensions('image')->implode(', '), 'size' => \Illuminate\Support\Number::fileSize($imageLimit)]) }}
    </p>
    <p class="ad-help" id="campaign-video-limits" x-show="!$wire.formData.product_mode">
        {{ __('Videos: :formats, up to :size and :seconds seconds per file.', ['formats' => $extensions('video')->implode(', '), 'size' => \Illuminate\Support\Number::fileSize($videoLimit), 'seconds' => $videoDuration]) }}
    </p>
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
                    <small x-show="row.entry.reels_only">{{ __('Reels only') }}</small>
                    <span role="status" x-text="statusText(row)"></span>
                    <progress x-show="status(row)?.status === 'uploading'" max="100" :value="status(row)?.progress || 0" aria-label="{{ __('Upload progress') }}"></progress>
                    @if(config('ads.campaign_creative_delivery'))
                        <div class="ad-options" x-show="!row.entry.reels_only">
                            @foreach(['feed', 'reels', 'sidebar'] as $placement)
                                <label @if($placement === 'reels') x-show="canRotateInReels(row) && reelsId !== row.entry.id" @endif>
                                    <input type="checkbox" :checked="(row.entry.placements ?? ['feed', 'sidebar']).includes(@js($placement))"
                                        x-on:change="togglePlacement(row, @js($placement), $event.target.checked)">
                                    {{ __('business/ads.form.'.$placement) }}
                                </label>
                            @endforeach
                        </div>
                    @endif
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
    <label x-show="!$wire.formData.product_mode && ($wire.formData.placement_flags.includes('reels') || videos.length)" class="ad-field-label">
        {{ __('Reels video') }}
        <select :value="reelsId || ''" x-on:change="selectReels($event.target.value)">
            <option value="">{{ __('Automatically choose a video') }}</option>
            <template x-for="(row, index) in videos.filter(row => row.entry.reels_only || $wire.formData.source_type === 'creative')" :key="row.entry.id">
                <option :value="row.entry.id" :selected="row.entry.id === reelsId" x-text="status(row)?.name || @js(__('Video')) + ' ' + (index + 1)"></option>
            </template>
        </select>
    </label>
    <p class="ad-help" x-show="reelsEnabled && !reelsId && reelsMediaUrl" x-text="campaignReels?.name || ($wire.formData.source_type === 'post' ? @js(__('Using the selected video post for Reels.')) : @js(__('Using the first ready campaign video for Reels.')))"></p>
</div>
@error('creative')<p role="alert" class="ad-error" data-creative-error data-creative-control tabindex="-1">{{ $message }}</p>@enderror
