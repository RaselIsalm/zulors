<?php

namespace App\Jobs\Payment;

use App\Services\Payment\StripeCheckoutPayment;
use App\Services\Payment\StripeWebhookEventProcessor;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Stripe\Event;
use Throwable;

class ProcessStripeWebhookEvent implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 8;

    public function __construct(public string $eventId) {}

    public function backoff(): array
    {
        return [10, 30, 60, 180, 300];
    }

    public function handle(StripeCheckoutPayment $checkout, StripeWebhookEventProcessor $processor): void
    {
        try {
            $rowId = DB::table('payment_webhook_events')->where('provider', 'stripe')
                ->where('provider_event_id', $this->eventId)->value('id');
            if (! $rowId) return;

            $claimed = DB::table('payment_webhook_events')->where('id', $rowId)
                ->where(function ($query): void {
                    $query->whereIn('status', ['queued', 'retry'])
                        ->orWhere(function ($stale): void {
                            $stale->where('status', 'processing')->where('updated_at', '<=', now()->subMinutes(10));
                        });
                })
                ->update([
                    'status' => 'processing',
                    'attempts' => DB::raw('attempts + 1'),
                    'last_error' => null,
                    'updated_at' => now(),
                ]);
            if (! $claimed) return;

            $stored = DB::table('payment_webhook_events')->where('id', $rowId)->first();
            $event = $stored->payload === null
                ? $checkout->retrieveEvent($this->eventId)
                : Event::constructFrom([
                    'id' => $this->eventId,
                    'type' => $stored->event_type,
                    'data' => ['object' => json_decode($stored->payload, true, flags: JSON_THROW_ON_ERROR)],
                ]);
            DB::transaction(function () use ($event, $processor) {
                $row = DB::table('payment_webhook_events')->where('provider', 'stripe')
                    ->where('provider_event_id', $this->eventId)->lockForUpdate()->first();
                if (! $row || in_array($row->status, ['processed', 'ignored'], true)) return;

                $status = $processor->process($event);
                DB::table('payment_webhook_events')->where('id', $row->id)->update([
                    'status' => $status,
                    'processed_at' => now(),
                    'updated_at' => now(),
                ]);
            }, 3);
        } catch (Throwable $error) {
            $storedAttempts = (int) DB::table('payment_webhook_events')->where('provider', 'stripe')
                ->where('provider_event_id', $this->eventId)->value('attempts');
            DB::table('payment_webhook_events')->where('provider', 'stripe')
                ->where('provider_event_id', $this->eventId)->update([
                    'status' => $this->attempts() >= $this->tries || $storedAttempts >= $this->tries ? 'failed' : 'retry',
                    'last_error' => mb_substr($error->getMessage(), 0, 4000),
                    'updated_at' => now(),
                ]);
            throw $error;
        }
    }

    public function failed(Throwable $error): void
    {
        DB::table('payment_webhook_events')->where('provider', 'stripe')
            ->where('provider_event_id', $this->eventId)->update([
                'status' => 'failed',
                'last_error' => mb_substr($error->getMessage(), 0, 4000),
                'updated_at' => now(),
            ]);
    }
}
