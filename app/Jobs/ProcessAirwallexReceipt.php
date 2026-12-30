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
        $mode = str_starts_with($this->receiptId, 'live:') ? 'live' : 'test';
        if ($receipt->kind === 'transaction') {
            if (! $activity->reconcile($receipt->resource_id, $mode)) {
                $this->defer();
                return;
            }
        } elseif ($card = VirtualCard::where('provider_mode', $mode)->where('provider_id', $receipt->resource_id)->first()) {
            $orders->sync($card);
        } else {
            $this->defer();
            return;
        }

        $activity->complete($this->receiptId, 'synced');
    }
    private function defer(): void
    {
        DB::table('virtual_card_receipts')->where('id', $this->receiptId)->whereNull('processed_at')
            ->update(['result' => 'awaiting_mapping', 'updated_at' => now()]);
    }
}
