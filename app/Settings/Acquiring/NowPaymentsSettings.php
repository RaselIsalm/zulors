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

    public string $nowpayments_other_api_key = '';
    public string $nowpayments_other_ipn_secret = '';
    public string $nowpayments_live_token = '';
    public string $nowpayments_sandbox_token = '';
    public bool $nowpayments_fixed_rate = false;
    public bool $nowpayments_fee_by_user = false;

    // Keep the original encrypted pair in the active slot for upgrade compatibility.
    public function credentials(string $mode): array
    {
        if (!in_array($mode, ['sandbox','live'], true)) return ['', ''];

        return $mode === $this->nowpayments_mode
            ? [$this->nowpayments_api_key, $this->nowpayments_ipn_secret]
            : [$this->nowpayments_other_api_key, $this->nowpayments_other_ipn_secret];
    }

    public function token(string $mode): ?string
    {
        if ($mode === 'live') return $this->nowpayments_live_token ?: config('services.nowpayments.reconciliation_token');

        return $this->nowpayments_sandbox_token ?: config('services.nowpayments.sandbox_token');
    }

    public static function encrypted(): array
    {
        return ['nowpayments_api_key', 'nowpayments_ipn_secret', 'nowpayments_other_api_key',
            'nowpayments_other_ipn_secret', 'nowpayments_live_token', 'nowpayments_sandbox_token'];
    }

    public static function available(): bool
    {
        return app()->environment('production', 'staging', 'testing');
    }

    public function configured(): bool
    {
        return filled($this->nowpayments_api_key) && filled($this->nowpayments_ipn_secret);
    }
}
