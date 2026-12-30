<?php

namespace App\Console\Commands;

use App\Enums\Payment\PaymentStatus;
use App\Enums\Payment\PaymentType;
use App\Jobs\Payment\ReconcilePendingNowPaymentsDeposit;
use App\Models\Payment;
use App\Settings\Acquiring\NowPaymentsSettings;
use Illuminate\Console\Command;

class ReconcileNowPayments extends Command
{
    protected $signature = 'payments:reconcile-nowpayments {--inspect : List unresolved records without updating or dispatching}';
    protected $description = 'Reconcile all due NOWPayments deposits, including invoice-only and old attempts';

    public function handle(): int
    {
        if (! NowPaymentsSettings::available()) return self::SUCCESS;
        if (!$this->option('inspect')) {
            $receipts = \Illuminate\Support\Facades\DB::table('payment_webhook_events')
                ->where('provider','nowpayments')->whereIn('status',['pending','failed'])
                ->where('attempts','<',8)->where('updated_at','<',now()->subMinute())
                ->oldest('id')->limit(50)->pluck('id');
            foreach ($receipts as $receipt) {
                try {
                    \App\Services\Payment\NowPayments\NowPaymentsInbox::process($receipt);
                } catch (\Throwable $error) {
                    report($error);
                }
            }
        }
        $query = Payment::where('payment_method', 'nowpayments')->where('payment_type', PaymentType::DEPOSIT)
            ->where('status', PaymentStatus::PENDING)->where(function ($q) {
                $q->whereNull('metadata->nowpayments->next_check_at')
                    ->orWhere('metadata->nowpayments->next_check_at', '<=', now()->toDateTimeString());
            });
        $query->orderBy('id')->chunkById(100, function ($payments) {
            foreach ($payments as $payment) {
                if ($this->option('inspect')) {
                    $this->line(json_encode(['id' => $payment->id, 'state' => data_get($payment->metadata, 'nowpayments.state'),
                        'has_payment_id' => filled(data_get($payment->metadata, 'nowpayments.payment_id'))]));
                } else ReconcilePendingNowPaymentsDeposit::dispatch($payment->id);
            }
        });
        return self::SUCCESS;
    }
}
