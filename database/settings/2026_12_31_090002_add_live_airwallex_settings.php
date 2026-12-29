<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('issuing.airwallex_mode', 'test');
        $this->migrator->addEncrypted('issuing.airwallex_live', []);
    }

    public function down(): void
    {
        $this->migrator->delete('issuing.airwallex_live');
        $this->migrator->delete('issuing.airwallex_mode');
    }
};
