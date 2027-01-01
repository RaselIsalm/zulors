<?php

namespace App\Console\Commands;

use App\Services\Issuing\Airwallex;
use App\Services\Issuing\AirwallexUnavailable;
use App\Settings\VirtualCardSettings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

final class CardFundingHealth extends Command
{
    protected $signature = 'virtual-cards:funding-health';
    protected $description = 'Check issuer USD liquidity without exposing account balances to cardholders';

    public function handle(Airwallex $api, VirtualCardSettings $settings): int
    {
        $account = $settings->profile('live')['account_id'];
        if (!config('issuing.live.monitor_balance') || !$settings->configured('live')
            || !$account || $account !== config('issuing.live.account')) {
            return self::FAILURE;
        }
        try {
            $available = $api->availableUsd('live');
        } catch (AirwallexUnavailable) {
            $available = null;
        }
        $key = 'issuing:health:'.hash('sha256', $account);
        $state = match (true) {
            $available === null => 'unknown',
            $available === 0 => 'empty',
            $available <= config('issuing.live.balance_alert_cents') => 'low',
            default => 'ready',
        };
        if ($state !== 'ready' && Cache::add($key.':alert:'.$state, true, 600)) {
            Log::warning('Issuing funding health requires attention', ['state' => $state]);
        }
        Cache::put($key, $state, 120);
        $this->line($state);

        return $available === null ? self::FAILURE : self::SUCCESS;
    }
}
