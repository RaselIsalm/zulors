@if(config('realtime.reverb.enabled') && config('realtime.reverb.app_key'))
    <meta name="campaign-realtime" content="{{ json_encode(config('realtime.reverb')) }}"
        data-channel="{{ $channel }}">
@endif
