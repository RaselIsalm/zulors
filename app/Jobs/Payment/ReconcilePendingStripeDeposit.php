<?php

namespace App\Jobs\Payment;

use App\Enums\Payment\PaymentStatus;
use App\Enums\Payment\PaymentType;
use App\Models\Payment;
use App\Services\Payment\Handlers\DepositPaymentHandler;
use App\Services\Payment\StripeCheckoutPayment;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ReconcilePendingStripeDeposit implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public function __construct(public int $paymentId) {}

    public function uniqueId(): string
    {
        return (string) $this->paymentId;
    }

    public function uniqueFor(): int
    {
        return 600;
    }

    public function backoff(): array
    {
        return [30, 90, 300, 600];
    }

    public function handle(StripeCheckoutPayment $checkout): void
    {
        $payment = Payment::query()->whereKey($this->paymentId)
            ->where('payment_method', 'stripe')
            ->where('payment_type', PaymentType::DEPOSIT)
            ->where('status', PaymentStatus::PENDING)
            ->whereNotNull('reference_id')->first();
        if (! $payment) return;

        $session = $checkout->retrieve($payment->reference_id);
        if ($session->payment_status === 'paid') {
            $checkout->confirm($session);
        } elseif ($session->status === 'expired') {
            (new DepositPaymentHandler($payment))->handleExpiration();
        }

        Payment::query()->whereKey($payment->id)->where('status', PaymentStatus::PENDING)
            ->update(['stripe_reconciled_at' => now()]);
    }
}
