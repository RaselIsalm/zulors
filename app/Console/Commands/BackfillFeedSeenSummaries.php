<?php

namespace App\Console\Commands;

use App\Models\FeedEvent;
use App\Services\Timeline\FeedSeenService;
use App\Services\Timeline\FeedTelemetryService;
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
        FeedEvent::query()->where('id', '>', $last)
            ->whereNotNull('user_id')->whereNotNull('post_id')
            ->whereIn('event_type', FeedTelemetryService::SEEN_EVENT_TYPES)
            ->lazyById(200)
            ->each(function (FeedEvent $event) use ($seen, &$last, &$count, $limit) {
                $seen->backfill($event);
                $last = $event->id;
                $count++;
                return $count < $limit;
            });
        $this->line(json_encode(['processed' => $count, 'last_id' => $last]));
        return self::SUCCESS;
    }
}
