@props(['images', 'removable' => false])
<div class="ad-photo-gallery{{ $removable ? ' ad-photo-gallery-editor' : '' }}">
    @foreach(array_chunk($images, 5) as $group)
        <div class="ad-photo-group ad-photo-group-{{ count($group) }}">
            @foreach($group as $image)
                @php($url = $removable ? $image['url'] : $image)
                <div class="ad-photo-tile" @if($removable) wire:key="photo-{{ $image['key'] }}" @endif>
                    <img src="{{ $url }}" alt="{{ __('labels.image') }} {{ $loop->iteration }}" decoding="async">
                    @if($removable)
                        <button type="button" class="ad-photo-remove" :disabled="photoBusy || uploading || Boolean(pendingAction)"
                            aria-label="{{ __('business/ads.builder.remove_image', ['image' => $image['name'] ?? __('labels.image').' '.($loop->parent->index * 5 + $loop->iteration)]) }}"
                            @click="changePhoto(@js($image['key']))">
                            <x-ads.icon name="x-close" type="line" />
                        </button>
                    @endif
                </div>
            @endforeach
        </div>
    @endforeach
</div>
