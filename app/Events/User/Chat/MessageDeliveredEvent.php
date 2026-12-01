<?php

namespace App\Events\User\Chat;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class MessageDeliveredEvent implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(private array $data)
    {
    }

    public function broadcastAs(): string
    {
        return 'chat.message.delivered';
    }

    public function broadcastOn(): array
    {
        return [new PrivateChannel("App.Models.Chat.{$this->data['chat_uuid']}")];
    }

    public function broadcastWith(): array
    {
        return ['data' => [
            'user_id' => $this->data['user_id'],
            'last_delivered_message_id' => $this->data['last_delivered_message_id'],
        ]];
    }
}
