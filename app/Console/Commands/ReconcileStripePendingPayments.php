<?php

namespace App\Console\Commands;

use App\Enums\Payment\PaymentStatus;
use App\Enums\Payment\PaymentType;
use App\Jobs\Payment\ReconcilePendingStripeDeposit;
use App\Models\Payment;
use Illuminate\Console\Command;

class ReconcileStripePendingPayments extends Command
{
    protected $signature = 'payments:reconcile-stripe-pending';
    protected $description = 'Reconcile stale Stripe deposit checkouts against Stripe';

    public function handle(): int
    {
        $paymentIds = Payment::query()->where('payment_method', 'stripe')
            ->where('payment_type', PaymentType::DEPOSIT)
            ->where('status', PaymentStatus::PENDING)
            ->whereNotNull('reference_id')
            ->where('created_at', '<=', now()->subMinutes(5))
            ->where(fn ($query) => $query->whereNull('stripe_reconciled_at')
                ->orWhere('stripe_reconciled_at', '<=', now()->subMinutes(15)))
            ->orderBy('id')->limit(100)->pluck('id');

        foreach ($paymentIds as $paymentId) {
            ReconcilePendingStripeDeposit::dispatch((int) $paymentId);
        }

        $staleWithoutCheckout = Payment::query()->where('payment_method', 'stripe')
            ->where('payment_type', PaymentType::DEPOSIT)
            ->where('status', PaymentStatus::PENDING)
            ->whereNull('reference_id')
            ->where('created_at', '<=', now()->subMinutes(30))
            ->update(['status' => PaymentStatus::FAILED]);

        $this->info(sprintf(
            'Queued %d Stripe checkout reconciliation job(s); marked %d stale attempt(s) without a checkout reference as failed.',
            $paymentIds->count(),
            $staleWithoutCheckout,
        ));

        return self::SUCCESS;
    }
}
