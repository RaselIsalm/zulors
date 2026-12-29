<?php

namespace App\Settings;

use Spatie\LaravelSettings\Settings;

final class VirtualCardSettings extends Settings
{
    public array $airwallex;

    public static function group(): string
    {
        return 'issuing';
    }

    public static function encrypted(): array
    {
        return ['airwallex'];
    }

    public static function available(): bool
    {
        return app()->environment('staging', 'testing');
    }

    public function configured(): bool
    {
        return self::available()
            && filled($this->airwallex['client_id'])
            && filled($this->airwallex['api_key'])
            && filled($this->airwallex['account_id']);
    }

    public function ordering(): bool
    {
        return $this->configured() && $this->airwallex['enabled']
            && filled($this->airwallex['webhook_secret'])
            && filled($this->airwallex['remote_secret'])
            && filled($this->airwallex['program']);
    }
}
