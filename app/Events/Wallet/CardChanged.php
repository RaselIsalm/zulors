<?php

namespace App\Events\Wallet;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Support\Facades\DB;
use Throwable;

final class CardChanged implements ShouldBroadcast
{
    public function __construct(private int $userId) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('App.Models.User.'.$this->userId);
    }

    public function broadcastAs(): string
    {
        return 'wallet.card.changed';
    }

    public function broadcastWith(): array
    {
        return [];
    }

    public static function notify(int $userId): void
    {
        DB::afterCommit(static function () use ($userId) {
            try {
                event(new self($userId));
            } catch (Throwable $error) {
                report($error);
            }
        });
    }
}
