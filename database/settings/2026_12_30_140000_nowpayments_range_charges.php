<?php
use Spatie\LaravelSettings\Migrations\SettingsMigration;
return new class extends SettingsMigration {
    public function up(): void {
        foreach (['maximum_usd'=>1000000, 'fixed_charge'=>0, 'percent_charge'=>0, 'mode'=>'sandbox'] as $key=>$value) {
            $this->migrator->add('acquiring.nowpayments_'.$key, $value);
        }
    }
};
