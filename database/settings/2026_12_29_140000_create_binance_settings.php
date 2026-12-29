<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration {
    public function up(): void
    {
        foreach (['name' => 'Binance', 'status' => false, 'coin' => 'BNB', 'address' => '', 'usd_rate' => ''] as $key => $value) {
            $this->migrator->add('acquiring.binance_'.$key, $value);
        }
    }
};
