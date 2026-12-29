<?php

namespace App\Jobs;

use App\Models\VirtualCard;
use App\Services\Issuing\CardActivity;
use App\Services\Issuing\CardOrders;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

final class ProcessAirwallexReceipt implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;
    public array $backoff = [10, 60];

    public function __construct(public string $receiptId) {}

    public function handle(CardActivity $activity, CardOrders $orders): void
    {
        $receipt = DB::table('virtual_card_receipts')->where('id', $this->receiptId)->first();
        if (! $receipt || $receipt->processed_at) {
            return;
        }
        if ($receipt->kind === 'transaction') {
            $activity->reconcile($receipt->resource_id);
        } elseif ($card = VirtualCard::where('provider_id', $receipt->resource_id)->orWhere('id', $receipt->resource_id)->first()) {
            $orders->sync($card);
        }

        $activity->complete($this->receiptId, 'synced');
    }
}
