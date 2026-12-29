<?php

use Illuminate\Support\Facades\DB;
use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        DB::transaction(function () {
            $this->migrator->add('acquiring.nowpayments_status', false);
            $this->migrator->addEncrypted('acquiring.nowpayments_api_key', '');
            $this->migrator->addEncrypted('acquiring.nowpayments_ipn_secret', '');
        });
    }

    public function down(): void
    {
        DB::transaction(function () {
            foreach (['status', 'api_key', 'ipn_secret'] as $setting) {
                $this->migrator->delete('acquiring.nowpayments_'.$setting);
            }
        });
    }
};
