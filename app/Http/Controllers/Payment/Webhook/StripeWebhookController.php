<?php

namespace App\Http\Controllers\Payment\Webhook;

use Throwable;
use Stripe\Webhook;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Jobs\Payment\ProcessStripeWebhookEvent;
use App\Http\Controllers\Controller;

class StripeWebhookController extends Controller
{
    public function handleWebhook(Request $request)
    {
        try {
            $event = Webhook::constructEvent(
                $request->getContent(),
                $request->header('Stripe-Signature'),
                config('payment.providers.stripe.webhook.secret'),
                config('payment.providers.stripe.webhook.webhook_tolerance'),
            );
        } catch (Throwable $error) {
            payment_log($error->getMessage());
            return response()->noContent(400);
        }

        $eventId = $event->id ?? null;
        if (! is_string($eventId) || $eventId === '') {
            return response()->noContent(400);
        }

        try {
            $object = $event->data->object;
            $payload = array_intersect_key($object->toArray(), array_flip([
                'id', 'object', 'status', 'payment_status', 'amount_total', 'amount',
                'amount_refunded', 'currency', 'payment_intent', 'charge',
            ]));
            $payload['metadata'] = array_filter(['payment_uuid' => $object->metadata->payment_uuid ?? null]);

            DB::table('payment_webhook_events')->insertOrIgnore([
                'provider' => 'stripe',
                'provider_event_id' => $eventId,
                'event_type' => $event->type,
                'object_id' => $object->id ?? null,
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                'status' => 'queued',
                'attempts' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            ProcessStripeWebhookEvent::dispatch($eventId);

            return response()->noContent();
        } catch (Throwable $error) {
            payment_log($error->getMessage());
            return response()->noContent(500);
        }
    }
}
