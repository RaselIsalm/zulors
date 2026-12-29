<?php

namespace App\Settings\Acquiring;

class BinanceSettings extends Acquiring
{
    public string $binance_name = 'Binance';
    public bool $binance_status = false;
    public string $binance_coin = 'USDT';
    public string $binance_address = '';
    public string $binance_usd_rate = '1';

    public function getDriver(): string { return 'binance'; }
    public function getLogo(): string { return 'assets/payments/binance.svg'; }
    public function getRedirectRoute(): string { return 'binance.deposits.index'; }
    public function getCancelRoute(): string { return 'binance.deposits.index'; }
}
