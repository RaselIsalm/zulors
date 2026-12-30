<?php

namespace App\Events\Wallet;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Throwable;

final class DepositChanged implements ShouldBroadcastNow
{
    public function __construct(private int $userId, public string $orderId) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('App.Models.User.'.$this->userId);
    }

    public function broadcastAs(): string
    {
        return 'wallet.deposit.changed';
    }

    public static function notify(int $userId, string $orderId): void
    {
        try {
            event(new self($userId, $orderId));
        } catch (Throwable $error) {
            report($error);
        }
    }
}
