<?php

namespace App\Services\Payment;

use App\Models\Payment;
use App\Enums\Payment\PaymentType;
use App\Enums\Payment\PaymentStatus;
use App\Services\Payment\Handlers\DepositPaymentHandler;
use Illuminate\Support\Facades\DB;
use Stripe\Event;

final class StripeWebhookEventProcessor
{
    public function process(Event $event): string
    {
        $checkout = app(StripeCheckoutPayment::class);
        $object = $event->data->object;

        switch ($event->type) {
            case 'checkout.session.completed':
            case 'checkout.session.async_payment_succeeded':
                $checkout->confirm($object);
                return 'processed';

            case 'checkout.session.expired':
            case 'checkout.session.async_payment_failed':
                $payment = $checkout->payment($object->id, $object->metadata->payment_uuid ?? null);
                if (! $payment) return 'ignored';
                $handler = new DepositPaymentHandler($payment);
                if ($event->type === 'checkout.session.expired') $handler->handleExpiration();
                else $handler->handleFailure();
                return 'processed';

            case 'charge.refunded':
                $payment = $checkout->paymentForStripeObject($object);
                if (! $payment) return 'ignored';
                $cumulativeRefund = min(
                    (int) ($object->amount_refunded ?? 0),
                    (int) round((float) $payment->amount * 100),
                );
                $alreadyRefunded = (int) DB::table('payment_adjustments')->where('payment_id', $payment->id)
                    ->where('kind', 'refund')->whereIn('status', ['completed', 'pending_payment'])->sum('amount_cents');
                $delta = max(0, $cumulativeRefund - $alreadyRefunded);
                if ($delta > 0) {
                    (new DepositPaymentHandler($payment))->applyRefund(
                        $delta,
                        'stripe:refund:'.$object->id.':'.$cumulativeRefund,
                        ['currency' => strtoupper((string) $object->currency), 'charge_id' => $object->id],
                    );
                }
                return 'processed';

            case 'charge.dispute.created':
                $payment = $checkout->paymentForStripeObject($object);
                if (! $payment) return 'ignored';
                (new DepositPaymentHandler($payment))->openDispute(
                    (int) $object->amount,
                    (string) $object->id,
                    ['currency' => strtoupper((string) $object->currency), 'charge_id' => $object->charge ?? null],
                );
                return 'processed';

            case 'charge.dispute.closed':
                $payment = Payment::query()->where('payment_type', PaymentType::DEPOSIT)
                    ->where('payment_method', 'stripe')
                    ->whereIn('id', DB::table('payment_adjustments')->select('payment_id')
                        ->where('provider_adjustment_id', 'stripe:dispute:'.$object->id))->first();
                if (! $payment) $payment = $checkout->paymentForStripeObject($object);
                if (! $payment) return 'ignored';

                $handler = new DepositPaymentHandler($payment);
                $dispute = DB::table('payment_adjustments')->where('provider_adjustment_id', 'stripe:dispute:'.$object->id)->first();
                if (! $dispute) {
                    $handler->openDispute(
                        (int) ($object->amount ?? 0),
                        (string) $object->id,
                        ['currency' => strtoupper((string) ($object->currency ?? $payment->currency))],
                    );
                }

                if (in_array($object->status ?? null, ['won', 'lost'], true)) {
                    $handler->closeDispute((string) $object->id, $object->status === 'won');
                }
                return 'processed';
        }

        return 'ignored';
    }
}
