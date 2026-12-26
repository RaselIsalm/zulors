<?php

namespace App\Events\User\Chat;

use App\Models\{Chat, User};
use App\Services\Chat\ConversationAccess;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;

final class ChatTypingEvent implements ShouldBroadcast
{
    public function __construct(private int $chatId, private int $actorId, private array $payload) {}
    public function broadcastAs(): string { return 'chat.typing'; }
    public function broadcastQueue(): string { return 'high'; }
    public function broadcastWith(): array { return $this->payload; }
    public function broadcastOn(): array
    {
        if (microtime(true) * 1000 > $this->payload['data']['sent_at'] + $this->payload['data']['ttl_ms']) return [];
        $chat = Chat::find($this->chatId);
        $actor = User::find($this->actorId);
        if (! $chat || ! $actor || ! app(ConversationAccess::class)->maySend($chat, $actor)) return [];
        return $chat->participants()->where('user_id', '!=', $actor->id)->pluck('user_id')
            ->map(fn ($id) => new PrivateChannel('App.Models.User.'.$id))->all();
    }
}
