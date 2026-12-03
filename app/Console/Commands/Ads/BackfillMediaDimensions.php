<?php

namespace App\Console\Commands\Ads;

use App\Jobs\Media\BackfillAdMediaDimensions;
use App\Models\Ad;
use Illuminate\Console\Command;

final class BackfillMediaDimensions extends Command
{
    protected $signature = 'ads:backfill-media-dimensions {--limit=100}';
    protected $description = 'Queue missing dimensions for existing ad media without modifying its files';

    public function handle(): int
    {
        $count = 0;
        $seen = [];
        $limit = max(1, min(1000, (int) $this->option('limit')));
        foreach (Ad::with(['media', 'reelsMedia', 'sourcePost.media'])->lazyById(100) as $ad) {
            foreach ($ad->media->merge($ad->sourcePost?->media ?? [])->push($ad->reelsMedia)->filter() as $media) {
                if (isset($seen[$media->id]) || data_get($media->metadata, 'dimensions.width') > 0 || !$media->status->isProcessed()) continue;
                $seen[$media->id] = true;
                BackfillAdMediaDimensions::dispatch($media->id);
                if (++$count >= $limit) break 2;
            }
        }
        $this->info("Queued {$count} media records.");
        return self::SUCCESS;
    }
}
