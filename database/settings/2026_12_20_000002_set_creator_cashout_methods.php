<?php

use Illuminate\Support\Facades\DB;
use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        DB::table('settings')->where('group', 'wallet')->where('name', 'cashout_methods')
            ->where('payload', json_encode('Bank Transfer, PayPal, Stripe'))
            ->update(['payload' => json_encode('bKash, Nagad, Bank Transfer'), 'updated_at' => now()]);
    }
};
