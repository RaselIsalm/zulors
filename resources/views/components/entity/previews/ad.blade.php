@props([
    'adData' => null,
])

@php
    $creativeItems = $adData->creative_manifest !== null || $adData->reviewed_post_snapshot ? $adData->campaignMedia() : collect();
    $reels = in_array('reels', $adData->placement_flags ?? [], true) ? $adData->reelsMedia : null;
    $crop = $adData->media_presentation['reels'] ?? [];
@endphp

<x-card>
	<div class="p-4" x-data x-on:play.capture="$el.querySelectorAll('video').forEach(video => { if (video !== $event.target) video.pause() })">
        @if($creativeItems->count() > 1)
            <ol class="mb-3 grid grid-cols-2 gap-2" aria-label="{{ __('Creative media') }}">
                @foreach($creativeItems as $media)
                    <li class="min-w-0 overflow-hidden rounded-xl border border-bord-pr">
                        @if($media->type->isVideo())
                            <video class="w-full" src="{{ $media->source_url }}" poster="{{ $media->thumbnail_url }}"
                                controls muted playsinline preload="metadata"></video>
                        @else
                            <img class="w-full" src="{{ $media->source_url }}" alt="{{ __('Creative image :number', ['number' => $loop->iteration]) }}" loading="lazy">
                        @endif
                    </li>
                @endforeach
            </ol>
        @else
		<div class="rounded-lg overflow-hidden mb-3">
			@if($adData->display_media_type === 'video' && $adData->display_media_url)
				<video
					class="w-full"
					src="{{ $adData->display_media_url }}"
					poster="{{ $adData->display_thumbnail_url }}"
					controls
					muted
					playsinline></video>
			@else
				<img class="w-full" src="{{ $adData->preview_image_url }}" alt="Image">
			@endif
		</div>
        @endif
        @if($reels?->type->isVideo() && $reels->source_url)
            <details class="mb-3">
                <summary class="cursor-pointer">{{ __('Reels video') }}</summary>
                <video src="{{ $reels->source_url }}" poster="{{ $reels->thumbnail_url }}"
                    class="mx-auto w-full rounded-xl" style="aspect-ratio:9/16;object-fit:cover;object-position:{{ (float) ($crop['x'] ?? 50) }}% {{ (float) ($crop['y'] ?? 50) }}%"
                    controls muted playsinline preload="metadata"></video>
            </details>
        @endif
		<div class="mb-4">
			<h4 class="text-lab-pr2 text-par-l font-semibold">
				{{ $adData->display_title }}
			</h4>
			<p class="text-lab-sc text-par-m mb-2">
				{{ $adData->display_content }}
			</p>

			<p class="text-lab-sc text-par-m">
				{{ $adData->target_url }}
			</p>
			@if($adData->target_topics_text)
				<p class="text-lab-sc text-par-s mt-2">
					{{ $adData->target_topics_text }}
				</p>
			@endif
		</div>
		<a href="{{ $adData->target_url }}" target="_blank">
			<x-ui.buttons.pill size="sm" type="button" width="w-full" btnText="{{ $adData->cta_text }}"></x-ui.buttons.pill>
		</a>
	</div>
</x-card>
