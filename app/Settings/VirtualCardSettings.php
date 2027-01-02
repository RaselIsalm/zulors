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

    public function matchesIssuer(string $mode, ?string $account): bool
    {
        return $account === null || $account === '' || ($account === config("issuing.$mode.account")
            && $account === $this->profile($mode)['account_id']);
    }

    public function fundingAllowed(string $mode): bool
    {
        $profile = $this->profile($mode);
        return match ($profile['funding']) {
            'linked' => (bool) config("issuing.$mode.allow_legacy_linked_orders"),
            'reserved' => (bool) config("issuing.$mode.allow_reserved_orders"),
            'remote' => filled($profile['remote_secret']),
            default => false,
        };
    }

    public function probeKey(string $mode): string
    {
        return 'issuing:readiness:'.$mode.':'.hash('sha256', serialize([
            $this->profile($mode), config("issuing.$mode.account"), config('app.url'),
        ]));
    }

    public function orderingState(string $mode): array
    {
        $profile = $this->profile($mode);
        $provider = cache()->get($this->probeKey($mode), 'unchecked');
        $checks = [
            'active_mode' => $mode === $this->airwallex_mode,
            'enabled' => (bool) $profile['enabled'],
            'credentials' => $this->configured($mode),
            'webhook' => filled($profile['webhook_secret']),
            'funding_allowed' => $this->fundingAllowed($mode),
            'company_ready' => $this->companyReady($mode),
            'provider_ready' => $provider === 'ready',
        ];
        $blocker = match (true) {
            !$checks['active_mode'] || !$checks['enabled'] => 'ordering_closed',
            !$checks['credentials'] || !$checks['webhook'] || !$checks['company_ready'] => 'ordering_closed',
            !$checks['funding_allowed'] => match ($profile['funding']) {
                'linked' => 'linked_paused',
                'remote' => 'configure_remote',
                default => 'ordering_closed',
            },
            !$checks['provider_ready'] => 'issuer_check_pending',
            default => null,
        };

        return $checks + ['mode' => $mode, 'funding' => $profile['funding'], 'provider' => $provider,
            'ordering' => $blocker === null, 'order_blocker' => $blocker];
    }

    public function ordering(?string $mode = null): bool
    {
        return $this->orderingState($mode ?? $this->airwallex_mode)['ordering'];
    }

    public static function callbackRoute(string $name, string $mode): string
    {
        return 'airwallex.'.($mode === 'live' ? 'live.' : '').$name;
    }
}
