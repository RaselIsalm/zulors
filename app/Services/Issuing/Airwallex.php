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
        $mode ??= $this->settings->airwallex_mode;
        if (! $this->settings->configured($mode)) {
            throw new AirwallexUnavailable(401);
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
                    throw new AirwallexUnavailable($response->status());
                }

                return $response->json('token');
            });
            $request = Http::acceptJson()->asJson()->withToken($token)->withoutRedirecting()->connectTimeout(2)->timeout(8);
            if ($config['on_behalf_of']) {
                $request->withHeaders(['x-on-behalf-of' => $config['account_id']]);
            }
            $response = $method === 'GET'
                ? $request->get($base.'/issuing/'.$path, $data)
                : $request->post($base.'/issuing/'.$path, $data);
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

    public function fundingReady(string $mode, string $funding): bool
    {
        $config = $this->request('GET', 'config', mode: $mode);
        if ($funding === 'reserved') {
            // Do not change account-wide settings on an issuer shared with other products.
            return is_array($config['spending_limit_settings'] ?? null)
                && (!isset($config['remote_auth_settings']) || ($config['remote_auth_settings']['enabled'] ?? null) === false);
        }

        return $funding === 'remote' && $this->remoteAuthorizationReady($mode, $config);
    }

    public function remoteAuthorizationReady(string $mode, ?array $config = null): bool
    {
        $remote = ($config ?? $this->request('GET', 'config', mode: $mode))['remote_auth_settings'] ?? [];
        return ($remote['enabled'] ?? false) === true
            && (int) ($remote['version'] ?? 0) === 2
            && ($remote['default_action'] ?? null) === 'DECLINED'
            && ($remote['url'] ?? null) === route(VirtualCardSettings::callbackRoute('remote-authorization', $mode));
    }
}
