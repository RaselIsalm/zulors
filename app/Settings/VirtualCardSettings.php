<?php

namespace App\Settings;

use Spatie\LaravelSettings\Settings;

final class VirtualCardSettings extends Settings
{
    public const MODES = ['test', 'live'];

    public array $airwallex;
    public array $airwallex_live;
    public string $airwallex_mode;

    public static function group(): string
    {
        return 'issuing';
    }

    public static function encrypted(): array
    {
        return ['airwallex', 'airwallex_live'];
    }

    public static function available(): bool
    {
        return app()->environment('production', 'staging', 'testing');
    }

    public function profile(?string $mode = null): array
    {
        return array_replace([
            'enabled' => false,
            'funding' => 'remote',
            'company_fee_cents' => 100,
            'company_limit_cents' => 500000,
            'fee_cents' => 0,
            'replacement_fee_cents' => 0,
            'max_cards' => 1,
            'limit_cents' => 10000,
            'program' => '',
            'client_id' => '',
            'api_key' => '',
            'login_as' => '',
            'account_id' => '',
            'on_behalf_of' => false,
            'webhook_secret' => '',
            'remote_secret' => '',
            'created_by' => '',
            'limit_currency' => 'USD',
        ], ($mode ?? $this->airwallex_mode) === 'live' ? $this->airwallex_live : $this->airwallex);
    }

    public function setProfile(string $mode, array $profile): void
    {
        if ($mode === 'live') {
            $this->airwallex_live = $profile;
        } else {
            $this->airwallex = $profile;
        }
    }

    public function configured(?string $mode = null): bool
    {
        $profile = $this->profile($mode);

        return self::available() && filled($profile['client_id']) && filled($profile['api_key']);
    }

    public function companyReady(string $mode): bool
    {
        $profile = $this->profile($mode);

        return $profile['program'] === 'COMMERCIAL' && filled($profile['account_id'])
            && $profile['account_id'] === config("issuing.$mode.account")
            && $profile['company_limit_cents'] > 0 && $profile['company_limit_cents'] <= 500000;
    }

    public function ordering(?string $mode = null): bool
    {
        $mode ??= $this->airwallex_mode;
        $profile = $this->profile($mode);

        return $this->configured($mode) && $profile['enabled']
            && filled($profile['webhook_secret'])
            && (($profile['funding'] === 'reserved' && config("issuing.$mode.allow_reserved_orders"))
                || ($profile['funding'] === 'linked' && ($mode === 'test' || config("issuing.$mode.allow_legacy_linked_orders", false)))
                || ($profile['funding'] === 'remote' && filled($profile['remote_secret'])))
            && filled($profile['program']);
    }

    public static function callbackRoute(string $name, string $mode): string
    {
        return 'airwallex.'.($mode === 'live' ? 'live.' : '').$name;
    }
}
