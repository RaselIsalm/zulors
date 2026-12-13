<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('wallet.campaign_deposit_min_amount', 1);
    }

    public function down(): void
    {
        $this->migrator->delete('wallet.campaign_deposit_min_amount');
    }
};
