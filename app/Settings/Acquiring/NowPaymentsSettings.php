<?php

namespace App\Settings\Acquiring;

class NowPaymentsSettings extends Acquiring
{
    public const DRIVER = 'nowpayments';
    public const NAME = 'NOWPayments – Checkout';
    public const LOGO = 'assets/payments/nowpayments.ico';

    public bool $nowpayments_status;
    public float $nowpayments_maximum_usd = 1000000;
    public float $nowpayments_fixed_charge = 0;
    public float $nowpayments_percent_charge = 0;
    public string $nowpayments_mode = 'sandbox';

    public ?float $nowpayments_minimum_usd = null;

    public function minimumUsd(): float
    {
        return $this->nowpayments_minimum_usd ?? 5;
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
