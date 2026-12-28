<?php

namespace App\Http\Resources\User\Media;

use Illuminate\Support\Arr;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use App\Services\Media\ReelsHlsRollout;
use App\Services\Media\CanonicalVideoPlaybackPolicy;
use App\Models\Post;
use App\Models\StoryFrame;

class MediaResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $sourceUrl = $this->source_url;
        $canonicalPlaybackPolicy = app(CanonicalVideoPlaybackPolicy::class);
        $canonicalPlaybackRequired = $this->type->isVideo() && $canonicalPlaybackPolicy->requiredFor($this->resource);

        $mediaItem = [
            'id' => $this->id,
            'mediaable_id' => $this->mediaable_id,
            'source_url' => $sourceUrl,
            'playback_url' => $this->mediaable_type === \App\Models\Message::class
                && data_get($this->metadata, 'chat_compatibility.state') === 'ready'
                ? \Illuminate\Support\Facades\Storage::disk(data_get($this->metadata, 'chat_compatibility.disk', $this->disk))
                    ->url(data_get($this->metadata, 'chat_compatibility.path'))
                : null,
            'compatibility_state' => $this->mediaable_type === \App\Models\Message::class
                ? data_get($this->metadata, 'chat_compatibility.state') : null,
            'playback_ready' => $this->type->isVideo()
                && filled($sourceUrl)
                && ($canonicalPlaybackRequired
                    ? $canonicalPlaybackPolicy->isReady($this->resource)
                    : (data_get($this->metadata, 'playback_state', 'ready') === 'ready'
                        || $this->hasCanonicalDirectPlayback())),
            'playback_mode' => $this->type->isVideo() && data_get($this->metadata, 'provider') === 'r2' ? 'r2_direct' : null,
            'preview_url' => $this->type->isAudio() && $this->mediaable_type === \App\Models\Message::class && data_get($this->metadata, 'chat_compatibility.state') === 'ready'
                ? \Illuminate\Support\Facades\Storage::disk(data_get($this->metadata, 'chat_compatibility.disk', $this->disk))->url(data_get($this->metadata, 'chat_compatibility.path'))
                : $this->getPreviewUrl(),
            'extension' => $this->extension,
            'type' => $this->type->value,
            'size' => $this->size,
            'status' => $this->status->value,
            // One canonical poster field keeps feed, profile and Reels from
            // choosing different fallbacks for the same media record.
            'thumbnail_url' => $this->thumbnail_url,
            'poster_url' => $this->thumbnail_url ?: $this->lqip_base64,
            'thumbnail_size' => $this->thumbnail_size,
            'lqip_base64' => $this->lqip_base64,
            'metadata' => $this->getMetadata($this->metadata, $request)
        ];

        return $mediaItem;
    }

    private function getMetadata(array $metadata, Request $request)
    {
        if(is_array($metadata)) {
            if($this->type->isVideo()) {
                $metadata = Arr::only($metadata, [
                    'duration',
                    'duration_seconds',
                    'original_duration_seconds',
                    'clip_start_seconds',
                    'clip_end_seconds',
                    'dimensions',
                    'coded_dimensions',
                    'display_dimensions',
                    'rotation',
                    'container',
                    'video_codec',
                    'audio_codec',
                    'aspect_ratio',
                    'is_portrait',
                    'provider',
                    'cloudflare_uid',
                    'upload_state',
                    'upload_url_expires_at',
                    'upload_completed_at',
                    'upload_method',
                    'upload_type',
                    'upload_id',
                    'part_size',
                    'parts_count',
                    'upload_progress',
                    'upload_progress_updated_at',
                    'upload_failed_at',
                    'temp_disk',
                    'upload_disk',
                    'final_disk',
                    'temp_path',
                    'processing_progress',
                    'processing_state',
                    'processing_mode',
                    'processing_started_at',
                    'processing_updated_at',
                    'processing_dispatched_at',
                    'processing_error',
                    'processing_fallback',
                    'playback_state',
                    'playback_readiness',
                    'background_processing_state',
                    'background_processing_progress',
                    'background_processing_updated_at',
                    'background_processing_dispatched_at',
                    'background_processing_attempts',
                    'background_processing_error',
                    'processed_at',
                    'original_size',
                    'optimized_size',
                    'optimization_ratio',
                    'playback',
                    'instant_publish',
                    'original_name',
                    'story_music',
                    'caption_tracks',
                ]);

                $metadata['caption_tracks'] = collect(is_array($metadata['caption_tracks'] ?? null) ? $metadata['caption_tracks'] : [])
                    ->filter(static fn ($track) => is_array($track)
                        && is_string($track['url'] ?? null)
                        && preg_match('~^/(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_-]+\.vtt$~D', $track['url'])
                        && is_string($track['language'] ?? null)
                        && preg_match('/^[a-z]{2,3}(?:-[a-z0-9]{2,8})*$/iD', $track['language']))
                    ->map(static fn (array $track) => Arr::only($track, ['url', 'language']))
                    ->unique('language')->take(10)->values()->all();
                if($metadata['caption_tracks'] === []) unset($metadata['caption_tracks']);

                $hlsEnabledForMedia = match ($this->mediaable_type) {
                    StoryFrame::class => (bool) config('media.stories_hls.enabled', false),
                    Post::class => app(ReelsHlsRollout::class)->processingEnabled(),
                    default => false,
                };

                if (app(ReelsHlsRollout::class)->eligibleSource($this->resource) && ! $hlsEnabledForMedia) {
                    if (is_array($metadata['playback'] ?? null)) {
                        unset($metadata['playback']['hls']);
                    }
                }

                if (is_array($metadata['playback'] ?? null)) {
                    unset($metadata['playback']['hls_source_signature']);
                    unset($metadata['playback']['hls_prefix']);
                }
            }

            if($this->type->isAudio()) {
                $metadata = Arr::only($metadata, [
                    'duration',
                    'duration_seconds',
                    'file_name',
                    'original_name',
                ]);
            }

            return $metadata;
        }
        
        return [];
    }

    private function getPreviewUrl(): ?string
    {
        if(
            $this->type->isVideo()
            && ! $this->status->isProcessed()
            && ! in_array(data_get($this->metadata, 'provider'), ['r2_temp', 'r2_direct', 'cloudflare_stream'], true)
        ) {
            return url("/api/post/editor/media/video/preview/{$this->id}");
        }

        return null;
    }
}
