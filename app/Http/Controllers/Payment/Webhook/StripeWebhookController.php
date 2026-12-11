<?php

namespace App\Http\Controllers\Payment\Webhook;

use Throwable;
use Stripe\Webhook;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Services\Payment\Handlers\DepositPaymentHandler;
use App\Services\Payment\StripeCheckoutPayment;

class StripeWebhookController extends Controller
{
    public function handleWebhook(Request $request, StripeCheckoutPayment $checkout)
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

        try {
            $session = $event->data->object;
            switch ($event->type) {
                case 'checkout.session.completed':
                case 'checkout.session.async_payment_succeeded':
                    $checkout->confirm($session);
                    break;
                case 'checkout.session.expired':
                case 'checkout.session.async_payment_failed':
                    if ($payment = $checkout->payment($session->id)) {
                        $handler = new DepositPaymentHandler($payment);
                        if ($event->type === 'checkout.session.expired') {
                            $handler->handleExpiration();
                        } else {
                            $handler->handleFailure();
                        }
                    }
                    break;
            }

            return response()->noContent();
        } catch (Throwable $error) {
            payment_log($error->getMessage());
            return response()->noContent(500);
        }
    }
}
