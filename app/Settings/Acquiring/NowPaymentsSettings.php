<?php

namespace App\Settings\Acquiring;

class NowPaymentsSettings extends Acquiring
{
    public const DRIVER = 'nowpayments';
    public const NAME = 'NOWPayments – Checkout';
    public const LOGO = 'assets/payments/nowpayments.ico';

    public bool $nowpayments_status;
    public ?float $nowpayments_minimum_usd = null;

    public function minimumUsd(): float
    {
        return $this->nowpayments_minimum_usd ?? (float) config('wallet.deposit.min_amount');
    }

    public string $nowpayments_api_key;
    public string $nowpayments_ipn_secret;

    public static function encrypted(): array
    {
        return ['nowpayments_api_key', 'nowpayments_ipn_secret'];
    }

    public static function available(): bool
    {
        return app()->environment('staging', 'testing');
    }

    public function configured(): bool
    {
        return filled($this->nowpayments_api_key) && filled($this->nowpayments_ipn_secret);
    }
}
