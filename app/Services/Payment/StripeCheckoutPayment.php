<?php

namespace App\Services\Payment;

use App\Models\Payment;
use App\Enums\Payment\PaymentStatus;
use App\Enums\Payment\PaymentType;
use App\Services\Payment\Handlers\DepositPaymentHandler;
use Stripe\Checkout\Session;
use Stripe\Event;
use Stripe\StripeClient;
use UnexpectedValueException;

class StripeCheckoutPayment
{
    public function retrieveEvent(string $eventId): Event
    {
        return (new StripeClient(config('payment.providers.stripe.credentials.secret_key')))
            ->events->retrieve($eventId);
    }

    public function retrieve(string $sessionId): Session
    {
        $client = new StripeClient(config('payment.providers.stripe.credentials.secret_key'));

        return $client->checkout->sessions->retrieve($sessionId);
    }

    public function payment(string $sessionId, ?string $paymentUuid = null): ?Payment
    {
        $payment = Payment::query()->where('payment_method', 'stripe')->where('payment_type', PaymentType::DEPOSIT)
            ->where('reference_id', $sessionId)->first();

        if ($payment || ! $paymentUuid) return $payment;

        return Payment::query()->where('payment_method', 'stripe')->where('payment_type', PaymentType::DEPOSIT)
            ->where('payment_uuid', $paymentUuid)->first();
    }

    public function paymentForStripeObject(object $object): ?Payment
    {
        $paymentUuid = $object->metadata->payment_uuid ?? null;
        $paymentIntentId = $object->payment_intent ?? null;
        if (is_object($paymentIntentId)) $paymentIntentId = $paymentIntentId->id ?? null;

        if (! $paymentUuid && $paymentIntentId) {
            $intent = (new StripeClient(config('payment.providers.stripe.credentials.secret_key')))
                ->paymentIntents->retrieve((string) $paymentIntentId);
            $paymentUuid = $intent->metadata->payment_uuid ?? null;
        }

        return $paymentUuid
            ? Payment::query()->where('payment_method', 'stripe')->where('payment_type', PaymentType::DEPOSIT)
                ->where('payment_uuid', $paymentUuid)->first()
            : null;
    }

    public function confirm(object $session): Payment
    {
        $payment = $this->payment($session->id, $session->metadata->payment_uuid ?? null);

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

        if ($payment->reference_id && $payment->reference_id !== $session->id) {
            throw new UnexpectedValueException('Stripe checkout session does not match the local payment attempt.');
        }
        if (! $payment->reference_id) $payment->update(['reference_id' => $session->id]);

        if (in_array($payment->status, [
            PaymentStatus::PENDING,
            PaymentStatus::FAILED,
            PaymentStatus::EXPIRED,
            PaymentStatus::CANCELLED,
        ], true)) {
            (new DepositPaymentHandler($payment))->handleSuccess();
        }

        return $payment;
    }
}
