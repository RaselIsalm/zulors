<?php

namespace App\Services\Payment\Drivers;

use App\Services\Payment\Binance\BinanceDepositService;
use App\Services\Payment\DTO\PaymentIntent;
use App\Services\Payment\DTO\PaymentIntentResult;
use App\Services\Payment\Interfaces\PaymentGatewayInterface;

class BinanceDriver implements PaymentGatewayInterface
{
    public function createPaymentIntent(PaymentIntent $paymentIntent): PaymentIntentResult
    {
        $deposit = app(BinanceDepositService::class)->create($paymentIntent);
        return new PaymentIntentResult($deposit->payment->payment_uuid, true,
            route('binance.deposits.show', $deposit->payment->payment_uuid));
    }

    public function capturePayment(string $referenceId): bool
    {
        return false;
    }
}
