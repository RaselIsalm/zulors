@props(['images'])
<div class="ad-photo-gallery">
    @foreach(array_chunk($images, 5) as $group)
        <div class="ad-photo-group ad-photo-group-{{ count($group) }}">
            @foreach($group as $url)
                <div class="ad-photo-tile">
                    <img src="{{ $url }}" alt="{{ __('labels.image') }} {{ $loop->iteration }}" decoding="async">
                </div>
            @endforeach
        </div>
    @endforeach
</div>
