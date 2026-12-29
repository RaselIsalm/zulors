<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;
use Illuminate\Support\Facades\DB;

return new class extends SettingsMigration {
    public function up(): void
    {
        DB::transaction(function () {
            // Reconfirm every legacy receiving configuration before accepting a different asset/policy.
            $this->migrator->update('acquiring.binance_status', fn () => false);
            $this->migrator->update('acquiring.binance_coin', fn () => 'USDT');
            $this->migrator->update('acquiring.binance_usd_rate', fn () => '1');
            // Existing order snapshots and receiving address remain untouched.
        });
    }
};
