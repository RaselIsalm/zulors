<?php

namespace App\Jobs\Payment;

use App\Models\Payment;
use App\Enums\Payment\PaymentStatus;
use App\Enums\Payment\PaymentType;
use App\Settings\Acquiring\NowPaymentsSettings;
use App\Services\Payment\NowPayments\NowPaymentsCheckout;
use App\Services\Payment\Drivers\NowPaymentsDriver;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ReconcilePendingNowPaymentsDeposit implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public int $tries = 3;
    public int $timeout = 120;
    public int $uniqueFor = 300;

    public function __construct(public int $paymentId, public bool $onReturn = false) {}
    public function uniqueId(): string { return (string) $this->paymentId; }
    public function backoff(): array { return [60, 300, 600]; }

    public function handle(NowPaymentsCheckout $checkout, NowPaymentsDriver $driver): void
    {
        if (! NowPaymentsSettings::available()) return;
        $payment = Payment::whereKey($this->paymentId)->where('payment_method', 'nowpayments')
            ->where('payment_type', PaymentType::DEPOSIT)->where('status', PaymentStatus::PENDING)->first();
        if (! $payment) return;
        $due = data_get($payment->metadata, 'nowpayments.next_check_at');
        if ($due && $due > now()->toDateTimeString()) {
            $last = data_get($payment->metadata, 'nowpayments.last_reconciled_at');
            if (!$this->onReturn || ($last && $last > now()->subSeconds(30)->toDateTimeString())) return;
        }
        $checkout->reconcile($payment, $driver);
    }
}
