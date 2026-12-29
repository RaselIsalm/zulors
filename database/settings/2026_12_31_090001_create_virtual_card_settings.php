<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration {
    public function up(): void
    {
        $this->migrator->addEncrypted('issuing.airwallex', [
            'enabled' => false,
            'fee_cents' => 0,
            'replacement_fee_cents' => 0,
            'max_cards' => 1,
            'limit_cents' => 10000,
            'program' => '',
            'client_id' => '',
            'api_key' => '',
            'account_id' => '',
            'on_behalf_of' => false,
            'webhook_secret' => '',
            'remote_secret' => '',
        ]);
    }

    public function down(): void
    {
        $this->migrator->delete('issuing.airwallex');
    }
};
