<?php

namespace App\Events\User\Creator;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class CreatorDashboardUpdatedEvent implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(private readonly int $creatorId)
    {
    }

    public static function dispatchSafely(int $creatorId): void
    {
        try {
            event(new self($creatorId));
        } catch (\Throwable $exception) {
            report($exception);
        }
    }

    public function broadcastOn(): array
    {
        return [new PrivateChannel("App.Models.User.{$this->creatorId}")];
    }

    public function broadcastAs(): string
    {
        return 'creator.dashboard.updated';
    }

    public function broadcastWith(): array
    {
        return ['data' => ['updated_at' => now()->toIso8601String()]];
    }
}
