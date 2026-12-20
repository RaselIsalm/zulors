<?php

use Illuminate\Support\Facades\DB;
use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            $this->migrator->add('creator_monetization.enabled', false);
            $this->migrator->add('creator_monetization.minimum_followers', 500);
            $this->migrator->add('creator_monetization.monthly_budget_cents', 1000000);
            $this->migrator->add('creator_monetization.currency', config('app.default_currency', 'USD'));
        });
    }
};
