<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('acquiring.nowpayments_minimum_usd', null);
    }

    public function down(): void
    {
        $this->migrator->delete('acquiring.nowpayments_minimum_usd');
    }
};
