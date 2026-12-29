<?php

namespace App\Services\Issuing;

use App\Settings\VirtualCardSettings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

final class Airwallex
{
    private const BASE = 'https://api.sandbox.airwallex.com/api/v1';

    public function __construct(private VirtualCardSettings $settings) {}

    public function request(string $method, string $path, array $data = []): array
    {
        abort_unless($this->settings->configured(), 503, __('virtual_cards.provider_unavailable'));
        $config = $this->settings->airwallex;
        $key = 'airwallex-sandbox-token:'.hash('sha256', $config['client_id']."\0".$config['api_key']);
        try {
            $token = Cache::remember($key, 240, function () use ($config) {
                $response = Http::acceptJson()->connectTimeout(2)->timeout(6)->withHeaders([
                    'x-client-id' => $config['client_id'],
                    'x-api-key' => $config['api_key'],
                ])->post(self::BASE.'/authentication/login');
                if (! $response->successful() || ! is_string($response->json('token')) || blank($response->json('token'))) {
                    throw new AirwallexUnavailable($response->status());
                }

                return $response->json('token');
            });
            $request = Http::acceptJson()->asJson()->withToken($token)->connectTimeout(2)->timeout(8);
            if ($config['on_behalf_of']) {
                $request->withHeaders(['x-on-behalf-of' => $config['account_id']]);
            }
            $response = $method === 'GET'
                ? $request->get(self::BASE.'/issuing/'.$path, $data)
                : $request->post(self::BASE.'/issuing/'.$path, $data);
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

    public function remoteAuthorizationReady(): bool
    {
        $remote = $this->request('GET', 'config')['remote_auth_settings'] ?? [];
        return ($remote['enabled'] ?? false) === true
            && (int) ($remote['version'] ?? 0) === 2
            && ($remote['default_action'] ?? null) === 'DECLINED'
            && ($remote['url'] ?? null) === route('airwallex.remote-authorization');
    }
}
