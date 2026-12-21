<?php

namespace App\Services\Media;

use App\Models\Media;
use App\Jobs\User\Timeline\GeneratePostVideoHls;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Throwable;

final class ReelsHlsRollout
{
    public function processingEnabled(): bool
    {
        return (bool) config('media.reels_hls.enabled', false);
    }

    public function eligibleSource(Media $media): bool
    {
        if (!$media->type->isVideo() || !$media->status->isProcessed() || blank($media->source_path)) {
            return false;
        }

        return $media->disk === config('media.cloudflare.r2.final_disk', 'r2_final')
            && in_array(data_get($media->metadata, 'provider'), [null, 'r2_direct', 'r2'], true);
    }

    public function dispatch(Media $media, bool $highPriority = false): void
    {
        if (! $this->processingEnabled()) {
            return;
        }

        try {
            $job = GeneratePostVideoHls::dispatch((int) $media->id);
            $queue = $highPriority
                ? config('media.queues.video_high', config('media.queues.video'))
                : config('media.queues.video');

            if (! $highPriority && config('media.backpressure.enabled', true)) {
                try {
                    $queueDepth = Queue::connection((string) config('media.queue_connection'))
                        ->size((string) $queue);

                    if ($queueDepth >= (int) config('media.backpressure.video_normal_high_watermark', 100)) {
                        $queue = (string) config('media.backpressure.deferred_video_queue', 'low');
                    }
                } catch (Throwable $exception) {
                    Log::notice('Unable to inspect video queue depth; keeping normal media queue.', [
                        'exception' => $exception::class,
                    ]);
                }
            }

            $job->onQueue((string) $queue);
            $job->afterCommit();
        } catch (Throwable $exception) {
            Log::warning('Unable to enqueue R2 video HLS processing; stale-job recovery will retry it.', [
                'exception' => $exception::class,
            ]);
        }
    }
}
