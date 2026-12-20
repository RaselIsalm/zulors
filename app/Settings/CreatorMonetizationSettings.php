<?php

namespace App\Settings;

use Spatie\LaravelSettings\Settings;

class CreatorMonetizationSettings extends Settings
{
    public bool $enabled;
    public int $minimum_followers;
    public int $monthly_budget_cents;
    public string $currency;

    public static function group(): string
    {
        return 'creator_monetization';
    }
}
