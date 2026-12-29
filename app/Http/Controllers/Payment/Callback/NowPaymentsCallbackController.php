<?php

namespace App\Http\Controllers\Payment\Callback;

use App\Enums\Payment\PaymentStatus;
use App\Settings\Acquiring\NowPaymentsSettings;
use Illuminate\Http\Request;

class NowPaymentsCallbackController
{
    public function __invoke(Request $request, string $uuid)
    {
        abort_unless(NowPaymentsSettings::available(), 404);

        $payment = $request->user()->payments()->where('payment_uuid', $uuid)
            ->where('payment_method', NowPaymentsSettings::DRIVER)->firstOrFail();

        if ($payment->status->isPending()) {
            \App\Jobs\Payment\ReconcilePendingNowPaymentsDeposit::dispatch($payment->id);
        }

        $status = match ($payment->status) {
            PaymentStatus::COMPLETED => 'success',
            PaymentStatus::PENDING => $request->boolean('cancelled') ? 'cancelled' : 'pending',
            PaymentStatus::CANCELLED => 'cancelled',
            default => 'failed',
        };

        return redirect('/wallet?payment='.$status.'#transactions')->header('Cache-Control', 'no-store');
    }
}
