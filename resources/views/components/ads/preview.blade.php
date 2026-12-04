@props(['data', 'placements', 'advertiser', 'destination'])
@php
    $preview = collect($data)->except(['target_url'])->all();
    $metadata = ['dimensions', 'display_dimensions', 'aspect_ratio'];
    $preview['media_metadata'] = \Illuminate\Support\Arr::only($data['media_metadata'] ?? [], $metadata);
    $preview['reels_metadata'] = \Illuminate\Support\Arr::only($data['reels_metadata'] ?? [], $metadata);
    $preview['advertiser'] = ['name' => $advertiser->name, 'avatar_url' => $advertiser->avatar_url];
    $preview['media_images'] = array_map(fn ($url) => ['source_url' => $url], $data['images'] ?? []);
    unset($preview['images']);
    $preview['video_url'] = $data['media_type'] === 'video' ? $data['media_url'] : null;
    $preview['destination_type'] = $data['native_message'] ? 'zulors_message' : null;
    $preview['cta_icon'] = match ($destination) {
        'whatsapp' => 'whatsapp',
        'phone' => 'phone',
        'message', 'zulors_message' => 'message-circle-02',
        default => 'arrow-up-right',
    };

    $options = [];
    foreach ($placements as $placement) {
        $options[$placement] = __('business/ads.form.' . $placement);
    }
    $labels = [
        'placement' => __('business/ads.builder.placement_preview'),
        'title' => __('business/ads.preview.title'),
        'ad' => __('api/labels.ad'),
        'safe' => __('business/ads.builder.preview_only'),
        'loading' => __('business/ads.form.loading_preview'),
        'error' => __('business/ads.builder.preview_error'),
        'video' => __('business/ads.builder.video_preview'),
        'mobileExplore' => __('Mobile Explore Card'),
        'safeZone' => __('Safe zone'),
        'safeZoneHelp' => __('Shaded areas can be covered by Zulors controls or text.'),
        'play' => __('Play video'),
        'pause' => __('Pause video'),
        'seek' => __('Video position'),
        'mute' => __('Mute video'),
        'unmute' => __('Unmute video'),
        'buffering' => __('Loading video…'),
        'retry' => __('Retry'),
        'messenger' => __('Messenger preview'),
        'viewPost' => __('View post'),
        'viewAd' => __('View ad'),
        'close' => __('Close preview'),
        'photos' => __('Photo preview'),
        'previous' => __('Previous photo'),
        'next' => __('Next photo'),
    ];
@endphp
<div class="ad-preview" wire:key="ad-placement-preview-{{ hash('sha256', json_encode([$preview, $options])) }}"
    x-data="adPlacementPreview(@js($preview), @js($options), @js($labels))">
    <p x-show="!mounted && !failed" class="ad-help" role="status">{{ $labels['loading'] }}</p>
    <p x-cloak x-show="failed" class="ad-help" role="status">{{ $labels['error'] }}</p>
    <div x-ref="stage" wire:ignore></div>
</div>
