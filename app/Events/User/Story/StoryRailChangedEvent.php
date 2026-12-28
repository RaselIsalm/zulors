<?php

namespace App\Events\User\Story;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/** A public invalidation signal; the authenticated rail API decides visibility. */
class StoryRailChangedEvent implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public static function dispatchSafely(): void
    {
        try {
            event(new self());
        } catch (\Throwable $exception) {
            report($exception);
        }
    }

    public function broadcastOn(): array
    {
        return [new Channel('stories.public')];
    }

    public function broadcastAs(): string
    {
        return 'story.rail.changed';
    }

    public function broadcastWith(): array
    {
        return [];
    }
}
