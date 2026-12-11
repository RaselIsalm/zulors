<?php

namespace App\Services\Payment;

use App\Enums\Payment\PaymentType;
use App\Models\Payment;
use App\Services\Payment\Handlers\DepositPaymentHandler;
use Stripe\Checkout\Session;
use Stripe\StripeClient;
use UnexpectedValueException;

class StripeCheckoutPayment
{
    public function retrieve(string $sessionId): Session
    {
        $client = new StripeClient(config('payment.providers.stripe.credentials.secret_key'));

        return $client->checkout->sessions->retrieve($sessionId);
    }

    public function payment(string $sessionId): ?Payment
    {
        return Payment::query()->where('payment_method', 'stripe')->where('payment_type', PaymentType::DEPOSIT)
            ->where('reference_id', $sessionId)->first();
    }

    public function confirm(Session $session): Payment
    {
        $payment = $this->payment($session->id);

        if (! $payment) {
            throw new UnexpectedValueException('Stripe checkout payment record is missing.');
        }

        if ($session->payment_status !== 'paid') {
            return $payment;
        }

        if ((int) round((float) $payment->amount * 100) !== $session->amount_total
            || strcasecmp($payment->currency, (string) $session->currency) !== 0) {
            throw new UnexpectedValueException('Stripe checkout amount or currency does not match the deposit.');
        }

        (new DepositPaymentHandler($payment))->handleSuccess();

        return $payment;
    }
}
