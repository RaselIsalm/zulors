<?php

namespace App\Events\User\Chat;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

// Only emitted by the durable delivery worker. Never broadcast message bodies to
// a chat room: a removed member may still have an old room subscription.
final class ChatChangedEvent implements ShouldBroadcastNow
{
    public function __construct(private int $viewerId, private array $envelope) {}
    public function broadcastAs(): string { return 'chat.changed'; }
    public function broadcastOn(): array { return [new PrivateChannel("App.Models.User.{$this->viewerId}")]; }
    public function broadcastWith(): array { return $this->envelope; }
}
