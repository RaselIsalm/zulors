<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;
use Illuminate\Support\Facades\DB;

return new class extends SettingsMigration {
    public function up(): void
    {
        DB::transaction(function () {
            foreach (['other_api_key', 'other_ipn_secret', 'live_token', 'sandbox_token'] as $name) {
                $this->migrator->addEncrypted('acquiring.nowpayments_'.$name, '');
            }
            foreach (['fixed_rate', 'fee_by_user'] as $name) {
                $this->migrator->add('acquiring.nowpayments_'.$name, false);
            }
        });
    }

    public function down(): void
    {
        foreach (['other_api_key', 'other_ipn_secret', 'live_token', 'sandbox_token', 'fixed_rate', 'fee_by_user'] as $name) {
            $this->migrator->delete('acquiring.nowpayments_'.$name);
        }
    }
};
