@props(['data', 'placements', 'advertiser', 'rememberPlacement' => false])
@php
    $preview = $data + [
        'advertiser' => [
            'name' => $advertiser->name,
            'avatar_url' => $advertiser->avatar_url,
            'verified' => $advertiser->isVerified(),
        ],
    ];
    $preview['placements'] = array_values(array_unique($placements));
    $labels = \Illuminate\Support\Arr::only(__('business/ads.review'), [
        'mobile_explore', 'safe_zone', 'safe_zone_help', 'play', 'pause', 'seek', 'mute', 'unmute',
        'buffering', 'retry', 'close', 'messenger', 'destination', 'gallery', 'open_image',
        'previous_image', 'next_image', 'empty_preview',
    ]) + [
        'like' => __('business/ads.builder.like'),
        'comment' => __('business/ads.builder.comment'),
        'share' => __('business/ads.builder.share'),
        'save' => __('business/ads.builder.save'),
        'sponsored' => __('business/ads.builder.sponsored'),
        'feed' => __('business/ads.form.feed'),
        'reels' => __('business/ads.form.reels'),
        'stories' => __('business/ads.form.stories'),
        'marketplace' => __('business/ads.form.marketplace'),
        'marketplace_detail' => __('business/ads.form.marketplace_detail'),
        'jobs' => __('business/ads.form.jobs'),
        'sidebar' => __('business/ads.form.sidebar'),
        'placement' => __('business/ads.builder.placement_preview'),
        'no_placement' => __('business/ads.builder.required_placements'),
        'only' => __('business/ads.builder.preview_only'),
        'error' => __('business/ads.builder.preview_error'),
        'video' => __('business/ads.builder.video_preview'),
        'registering' => __('Checking media…'),
        'queued' => __('Queued'),
        'uploading' => __('Uploading'),
        'processing' => __('Processing'),
        'see_more' => __('business/ads.builder.see_more'),
        'see_less' => __('business/ads.builder.see_less'),
        'ad' => __('api/labels.ad'),
        'chat.ad_messenger.attribution' => __('api/chat.ad_messenger.attribution'),
        'chat.ad_messenger.greeting' => __('api/chat.ad_messenger.greeting'),
        'chat.ad_messenger.view_ad' => __('api/chat.ad_messenger.view_ad'),
        'chat.ad_messenger.view_post' => __('api/chat.ad_messenger.view_post'),
    ];
@endphp
<zulors-ad-preview class="ad-preview" data-preview="{{ json_encode($preview, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) }}"
    data-labels="{{ json_encode($labels, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) }}" @if($rememberPlacement) data-remember-placement @endif>
    <div wire:ignore data-ad-preview-mount><div class="ad-preview-card" aria-busy="true">
        <p class="ad-help p-4" role="status">{{ __('business/ads.form.loading_preview') }}</p>
    </div></div>
    <button type="button" class="ad-button" data-ad-preview-retry wire:ignore hidden>{{ __('Retry preview') }}</button>
</zulors-ad-preview>
