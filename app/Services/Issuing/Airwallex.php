<?php

namespace App\Services\Issuing;

use App\Settings\VirtualCardSettings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

final class Airwallex
{
    public function __construct(private VirtualCardSettings $settings) {}

    public function request(string $method, string $path, array $data = [], ?string $mode = null): array
    {
        return $this->send($method, 'issuing/'.$path, $data, $mode);
    }

    public function availableUsd(string $mode): ?int
    {
        $balances = $this->send('GET', 'balances/current', [], $mode);
        $usd = collect($balances)->filter(fn ($row) => is_array($row) && ($row['currency'] ?? null) === 'USD');
        if ($usd->count() !== 1) {
            return null;
        }

        return CardActivity::cents($usd->first()['available_amount'] ?? null);
    }

    private function send(string $method, string $path, array $data, ?string $mode): array
    {
        $mode ??= $this->settings->airwallex_mode;
        if (! $this->settings->configured($mode)) {
            throw new AirwallexUnavailable(401, loginFailed: true);
        }
        $config = $this->settings->profile($mode);
        $base = $mode === 'live' ? 'https://api.airwallex.com/api/v1' : 'https://api.sandbox.airwallex.com/api/v1';
        $key = 'airwallex-token:'.hash('sha256', implode("\0", [$mode, $config['client_id'], $config['api_key'], $config['login_as']]));
        try {
            $token = Cache::remember($key, 240, function () use ($config, $base) {
                $headers = [
                    'x-client-id' => $config['client_id'],
                    'x-api-key' => $config['api_key'],
                ];
                if (filled($config['login_as'])) {
                    $headers['x-login-as'] = $config['login_as'];
                }
                $response = Http::acceptJson()->asJson()->withoutRedirecting()->connectTimeout(2)->timeout(6)
                    ->withHeaders($headers)->post($base.'/authentication/login');
                if (! $response->successful() || ! is_string($response->json('token')) || blank($response->json('token'))) {
                    throw new AirwallexUnavailable($response->status(), loginFailed: true);
                }

                return $response->json('token');
            });
            $request = Http::acceptJson()->asJson()->withToken($token)->withoutRedirecting()->connectTimeout(2)->timeout(8);
            if ($config['on_behalf_of']) {
                $request->withHeaders(['x-on-behalf-of' => $config['account_id']]);
            }
            $response = $method === 'GET'
                ? $request->get($base.'/'.$path, $data)
                : $request->post($base.'/'.$path, $data);
        } catch (ConnectionException) {
            throw new AirwallexUnavailable;
        }

        if ($response->status() === 401) {
            Cache::forget($key);
        }
        if (! $response->successful() || ! is_array($response->json())) {
            $rejected = in_array($response->status(), [400, 422], true)
                && ! preg_match('/duplicate|idempoten|request_id/i', (string) $response->json('code'));
            throw new AirwallexUnavailable($response->status(), $rejected);
        }

        return $response->json();
    }

    public function checkReadiness(string $mode): string
    {
        $key = $this->settings->probeKey($mode);
        try {
            $issues = $this->fundingIssues($mode, $this->settings->profile($mode)['funding']);
            $state = $issues[0] ?? 'ready';
        } catch (AirwallexUnavailable) {
            $state = 'unreachable';
        }
        Cache::put($key, $state, 180);

        return $state;
    }

    public function fundingReady(string $mode, string $funding): bool
    {
        return $this->fundingIssues($mode, $funding) === [];
    }

    /**
     * Return translation keys so provider URLs and secrets stay out of error messages.
     *
     * @return list<string>
     */
    public function fundingIssues(string $mode, string $funding): array
    {
        return $this->configIssues($this->request('GET', 'config', mode: $mode), $mode, $funding);
    }

    /** Admin diagnostic only. Never return provider records or use this report to authorize orders. */
    public function checkAccess(string $mode, string $funding): array
    {
        $access = [];
        $issues = [];
        foreach (['config', 'cards', 'cardholders', 'card_transactions', 'balances/current'] as $path) {
            try {
                if ($path === 'config') {
                    $config = $this->request('GET', 'config', mode: $mode);
                    $issues = $this->configIssues($config, $mode, $funding);
                    $remoteIssues = $this->configIssues($config, $mode, 'remote');
                } elseif ($path === 'balances/current') {
                    $this->availableUsd($mode);
                } else {
                    $this->request('GET', $path, ['page_size' => 10], $mode);
                }
                $access[$path] = 'verified';
            } catch (AirwallexUnavailable $error) {
                if ($error->loginFailed) {
                    throw $error;
                }
                $access[$path] = match ($error->status) {
                    401 => 'unauthorized',
                    403 => 'forbidden',
                    default => 'unavailable',
                };
                if (! in_array($error->status, [401, 403], true)) {
                    break;
                }
            }
        }

        return ['access' => $access, 'issues' => $issues, 'remote' => $remoteIssues ?? null];
    }

    private function configIssues(array $config, string $mode, string $funding): array
    {
        if (in_array($funding, ['reserved', 'linked'], true)) {
            // Do not change account-wide settings on an issuer shared with other products.
            $ready = is_array($config['spending_limit_settings'] ?? null)
                && (!isset($config['remote_auth_settings']) || ($config['remote_auth_settings']['enabled'] ?? null) === false);

            return $ready ? [] : ['reserved_not_ready'];
        }

        $remote = $config['remote_auth_settings'] ?? null;
        if ($funding !== 'remote' || !is_array($remote) || $remote === []) {
            return ['remote_setup_missing'];
        }

        return array_keys(array_filter([
            'remote_setup_disabled' => ($remote['enabled'] ?? false) !== true,
            'remote_setup_version' => (int) ($remote['version'] ?? 0) !== 2,
            'remote_setup_fallback' => ($remote['default_action'] ?? null) !== 'DECLINED',
            'remote_setup_callback' => ($remote['url'] ?? null) !== route(VirtualCardSettings::callbackRoute('remote-authorization', $mode)),
        ]));
    }
}
