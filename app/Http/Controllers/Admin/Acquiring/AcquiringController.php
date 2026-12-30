<?php

namespace App\Http\Controllers\Admin\Acquiring;

use App\Settings\Acquiring\NowPaymentsSettings;
use App\Support\Views\Flash;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class AcquiringController
{
    public function index(Request $request)
    {
        $providers = config('payment.providers');

        return view('admin::acquiring.index.index', [
            'acquiringProviders' => $providers,
        ]);
    }

    public function edit(Request $request, string $provider)
    {
        $providerDrivers = collect(config('payment.providers', []))->pluck('driver')->all();

        if(! in_array($provider, $providerDrivers)) {
            abort(404);
        }

        return view('admin::config.acquiring.edit', [
            'provider' => $provider,
        ]);
    }

    public function revealNowPayments(Request $request, NowPaymentsSettings $settings)
    {
        abort_unless(NowPaymentsSettings::available(), 404);
        abort_unless($request->user()?->isAdmin() || $request->user()?->isRoot(), 403);

        $data = $request->validate([
            'field' => ['required', 'in:nowpayments_api_key,nowpayments_ipn_secret'],
            'current_password' => ['required', 'string', 'max:512', 'current_password'],
        ]);

        return response()->json(['key' => $settings->{$data['field']}])
            ->header('Cache-Control', 'private, no-store');
    }

    public function updateNowPayments(Request $request, NowPaymentsSettings $settings)
    {
        abort_unless(NowPaymentsSettings::available(), 404);
        abort_unless($request->user()?->isAdmin() || $request->user()?->isRoot(), 403);

        $editRoute = redirect()->route('admin.acquiring.edit', NowPaymentsSettings::DRIVER);
        $validator = Validator::make($request->only(['status', 'nowpayments_maximum_usd', 'nowpayments_fixed_charge', 'nowpayments_percent_charge', 'nowpayments_mode', 'nowpayments_minimum_usd', 'fixed_rate', 'fee_by_user', 'lookup_token', 'clear_token', 'nowpayments_api_key', 'nowpayments_ipn_secret']), [
            'status' => ['sometimes', 'boolean'],
            'nowpayments_minimum_usd' => ['sometimes', 'required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:100000000'],
            'nowpayments_maximum_usd' => ['sometimes','required','numeric','decimal:0,2','gte:nowpayments_minimum_usd','max:100000000'],
            'nowpayments_fixed_charge' => ['sometimes','required','numeric','decimal:0,2','min:0','max:1000000'],
            'nowpayments_percent_charge' => ['sometimes','required','numeric','decimal:0,2','between:0,100'],
            'nowpayments_mode' => ['sometimes','required','in:sandbox,live'],
            'fixed_rate' => ['sometimes','boolean'],
            'fee_by_user' => ['sometimes','boolean'],
            'clear_token' => ['sometimes','boolean'],
            'lookup_token' => ['nullable','string','max:8192','regex:/^[A-Za-z0-9._~-]+$/D'],
            'nowpayments_api_key' => ['nullable', 'string', 'max:512'],
            'nowpayments_ipn_secret' => ['nullable', 'string', 'max:512'],
        ]);

        if ($validator->fails()) {
            return $editRoute->withErrors($validator);
        }

        $data = $validator->validated();
        $minimum = (float) ($data['nowpayments_minimum_usd'] ?? $settings->minimumUsd());
        $maximum = (float) ($data['nowpayments_maximum_usd'] ?? $settings->nowpayments_maximum_usd);
        if ($minimum > $maximum) return $editRoute->withErrors(['nowpayments_minimum_usd' => 'Minimum must not exceed maximum.']);
        $mode = $data['nowpayments_mode'] ?? $settings->nowpayments_mode;
        [$savedApi, $savedSecret] = $settings->credentials($mode);
        $apiKey = trim($data['nowpayments_api_key'] ?? '') ?: $savedApi;
        $ipnSecret = trim($data['nowpayments_ipn_secret'] ?? '') ?: $savedSecret;
        $opposite = $mode === 'live' ? 'sandbox' : 'live';
        [$otherApi, $otherSecret] = $settings->credentials($opposite);
        if ((filled($apiKey) && $otherApi === $apiKey) || (filled($ipnSecret) && $ipnSecret === $otherSecret)) {
            return $editRoute->withErrors(['status' => 'Use different credentials for live and sandbox payments.']);
        }
        if ($request->boolean('status') && (blank($apiKey) || blank($ipnSecret))) {
            return $editRoute->withErrors(['status' => __('nowpayments.keys_required')]);
        }

        if (isset($data['nowpayments_minimum_usd'])) {
            $settings->nowpayments_minimum_usd = (float) $data['nowpayments_minimum_usd'];
        }
        if ($mode !== $settings->nowpayments_mode) {
            $settings->nowpayments_other_api_key = $settings->nowpayments_api_key;
            $settings->nowpayments_other_ipn_secret = $settings->nowpayments_ipn_secret;
        }
        $tokenField = 'nowpayments_'.$mode.'_token';
        if ($request->boolean('clear_token') || $savedApi !== $apiKey) $settings->{$tokenField} = '';
        if (filled($data['lookup_token'] ?? null)) $settings->{$tokenField} = $data['lookup_token'];
        $settings->nowpayments_fee_by_user = $request->boolean('fee_by_user');
        $settings->nowpayments_fixed_rate = $request->boolean('fixed_rate') || $settings->nowpayments_fee_by_user;
        foreach (['maximum_usd','fixed_charge','percent_charge','mode'] as $key) {
            if (isset($data['nowpayments_'.$key])) $settings->{'nowpayments_'.$key} = $data['nowpayments_'.$key];
        }
        $settings->nowpayments_status = $request->boolean('status');
        $settings->nowpayments_api_key = $apiKey;
        $settings->nowpayments_ipn_secret = $ipnSecret;
        $settings->save();

        return $editRoute->with('flashMessage', (new Flash(content: __('admin/flash.config.settings_success')))->get());
    }
}
