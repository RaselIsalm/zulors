<?php

namespace App\Jobs;

use App\Models\VirtualCard;
use App\Services\Issuing\CardOrders;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class SyncVirtualCard implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $cardId) {}

    public function handle(CardOrders $orders): void
    {
        if ($card = VirtualCard::find($this->cardId)) {
            $orders->sync($card);
        }
    }
}
