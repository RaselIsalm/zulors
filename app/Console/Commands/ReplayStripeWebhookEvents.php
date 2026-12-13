<?php

namespace App\Console\Commands;

use App\Jobs\Payment\ProcessStripeWebhookEvent;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ReplayStripeWebhookEvents extends Command
{
    protected $signature = 'payments:replay-stripe-webhook {eventId?}';
    protected $description = 'Retry failed Stripe webhook events from the payment inbox';

    public function handle(): int
    {
        $query = DB::table('payment_webhook_events')->where('provider', 'stripe')->where('status', 'failed');
        $eventId = $this->argument('eventId');
        if ($eventId) $query->where('provider_event_id', $eventId);

        $events = $query->orderBy('id')->limit($eventId ? 1 : 100)->get(['id', 'provider_event_id']);
        if ($eventId && $events->isEmpty()) {
            $this->error('No failed Stripe webhook event was found with that ID.');

            return self::FAILURE;
        }

        foreach ($events as $event) {
            DB::table('payment_webhook_events')->where('id', $event->id)->where('status', 'failed')->update([
                'status' => 'queued',
                'attempts' => 0,
                'last_error' => null,
                'processed_at' => null,
                'updated_at' => now(),
            ]);
            ProcessStripeWebhookEvent::dispatch($event->provider_event_id);
        }

        $this->info('Queued '.$events->count().' failed Stripe webhook event(s) for retry.');

        return self::SUCCESS;
    }
}
