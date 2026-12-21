<?php

namespace App\Console\Commands;

use App\Models\FeedEvent;
use App\Services\Timeline\FeedSeenService;
use Illuminate\Console\Command;

class BackfillFeedSeenSummaries extends Command
{
    protected $signature = 'feed:backfill-seen {--after-id=0} {--limit=10000}';
    protected $description = 'Resume idempotent seen-summary projection from retained feed events.';

    public function handle(FeedSeenService $seen): int
    {
        $last = (int) $this->option('after-id');
        $count = 0;
        $limit = max(1, min(100000, (int) $this->option('limit')));
        FeedEvent::query()->where('id', '>', $last)->where('created_at', '>=', now()->subDays(7))
            ->lazyById(200)
            ->each(function (FeedEvent $event) use ($seen, &$last, &$count, $limit) {
                $seen->record($event, (array) $event->metadata);
                $last = $event->id;
                $count++;
                return $count < $limit;
            });
        $this->line(json_encode(['processed' => $count, 'last_id' => $last]));
        return self::SUCCESS;
    }
}
