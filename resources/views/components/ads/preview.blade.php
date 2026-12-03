@props(['data', 'placements', 'advertiser'])
@php
    $initialPlacement = in_array('feed', $placements) ? 'feed' : $placements[0];
@endphp
<div class="ad-preview" x-data="{ placement: @js($initialPlacement), expanded: false }" x-effect="placement; $nextTick(() => $el.querySelectorAll('video').forEach(video => video.pause()))">
    <p class="ad-field-label" id="ad-preview-placement"><x-ads.icon name="grid-01" type="line" />{{ __('business/ads.builder.placement_preview') }}</p>
    <div class="ad-preview-placements" role="group" aria-labelledby="ad-preview-placement">
        @foreach($placements as $placement)
            <button type="button" class="ad-button ad-preview-placement"
                aria-pressed="{{ $initialPlacement === $placement ? 'true' : 'false' }}"
                x-bind:aria-pressed="String(placement === @js($placement))" x-on:click="placement = @js($placement); expanded = false">
                {{ __('business/ads.form.' . $placement) }}
            </button>
        @endforeach
    </div>
    <article class="ad-preview-card" data-placement="{{ $initialPlacement }}" x-bind:data-placement="placement" aria-label="{{ __('business/ads.preview.title') }}">
        <header x-cloak x-show="placement === 'feed'" class="ad-preview-profile"><img src="{{ $advertiser->avatar_url }}" alt="" width="40" height="40"><div><strong>{{ $advertiser->name }}</strong><small>{{ __('api/labels.ad') }} · <span x-text="placement"></span></small></div></header>
        <div x-cloak x-show="placement === 'feed'" class="ad-preview-caption"><p x-bind:class="expanded ? '' : 'ad-caption-clamp'">{{ $data['primary_text'] }}</p>
            @if(mb_strlen($data['primary_text']) > 120)<button type="button" x-on:click="expanded = !expanded" x-bind:aria-expanded="expanded" x-text="expanded ? @js(__('business/ads.builder.see_less')) : @js(__('business/ads.builder.see_more'))"></button>@endif
        </div>
        @if(count($data['images'] ?? []) > 1)
            <div x-show="placement !== 'reels'"><x-ads.image-layout :images="$data['images']" /></div>
        @endif
        @foreach(['main', 'reels'] as $variant)
            @php
                $url = $data[$variant === 'reels' ? 'reels_media_url' : 'media_url'];
                $type = $data[$variant === 'reels' ? 'reels_media_type' : 'media_type'];
                $poster = $data[$variant === 'reels' ? 'reels_thumbnail_url' : 'thumbnail_url'];
            @endphp
            @if($url && ($variant === 'reels' || count($data['images'] ?? []) <= 1))
            <template x-if="{{ $variant === 'reels' ? 'placement === \'reels\'' : 'placement !== \'reels\'' }}">
                <div class="ad-preview-media {{ $variant === 'reels' && data_get($data, 'media_presentation.reels.approved') ? 'ad-reels-crop' : '' }}" style="--ad-crop-x: {{ (float) data_get($data, 'media_presentation.reels.x', 50) }}%; --ad-crop-y: {{ (float) data_get($data, 'media_presentation.reels.y', 50) }}%" x-data="{ ready: false, error: false }">
                    <div class="ad-media-skeleton" x-show="!ready && !error" role="status">{{ __('business/ads.form.loading_preview') }}</div>
                    @if($type === 'video')
                        <video src="{{ $url }}" @if($poster) poster="{{ $poster }}" @endif controls muted playsinline preload="metadata" x-on:loadedmetadata="ready = true" x-on:error="error = true" aria-label="{{ __('business/ads.builder.video_preview') }}"></video>
                    @else
                        <img src="{{ $url }}" alt="{{ $data['headline'] }}" x-on:load="ready = true" x-on:error="error = true">
                    @endif
                    @if($variant === 'reels')
                    <div class="ad-preview-reel-overlay" aria-label="{{ __('business/ads.builder.preview_only') }}">
                        @if($data['cta_enabled'])<span class="ad-preview-button">{{ $data['cta_text'] }}</span>@endif
                        <strong>{{ $advertiser->name }}</strong>
                        <p class="ad-caption-clamp">{{ $data['primary_text'] }}</p>
                        <small>{{ __('api/labels.ad') }}</small>
                    </div>
                    @endif
                    <p x-cloak x-show="error" class="ad-media-error" role="alert">{{ __('business/ads.builder.preview_error') }}</p>
                </div>
            </template>
            @endif
        @endforeach
        <div class="ad-preview-sidebar-copy" x-cloak x-show="placement === 'sidebar'">
            <small>{{ __('api/labels.ad') }}</small>
            <strong>{{ $data['headline'] }}</strong>
            <p class="ad-caption-clamp">{{ $data['primary_text'] }}</p>
        </div>
        @if($data['cta_enabled'])<div x-show="placement !== 'reels'" class="ad-preview-cta"><div x-show="placement === 'feed'"><strong>{{ $data['headline'] }}</strong>@if($data['target_url'])<small>{{ $data['target_url'] }}</small>@endif</div><span class="ad-preview-button{{ data_get($data, 'native_message') ? ' order-first' : '' }}">{{ $data['cta_text'] }}</span></div>@endif
        <div x-cloak x-show="placement === 'feed'" class="ad-preview-engagement" aria-label="{{ __('business/ads.builder.preview_only') }}">
            @foreach(['thumbs-up' => 'like', 'message-chat-circle' => 'comment', 'share-01' => 'share', 'bookmark' => 'save'] as $icon => $label)<span><span class="ad-icon" aria-hidden="true"><x-ui-icon :name="$icon" type="line" /></span>{{ __('business/ads.builder.' . $label) }}</span>@endforeach
        </div>
    </article>
    <p class="ad-help">{{ __('business/ads.builder.preview_only') }}</p>
</div>
