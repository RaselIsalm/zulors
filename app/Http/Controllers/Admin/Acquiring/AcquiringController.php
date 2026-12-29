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

    public function updateNowPayments(Request $request, NowPaymentsSettings $settings)
    {
        abort_unless(NowPaymentsSettings::available(), 404);
        abort_unless($request->user()?->isAdmin() || $request->user()?->isRoot(), 403);

        $editRoute = redirect()->route('admin.acquiring.edit', NowPaymentsSettings::DRIVER);
        $validator = Validator::make($request->only(['status', 'nowpayments_api_key', 'nowpayments_ipn_secret']), [
            'status' => ['sometimes', 'boolean'],
            'nowpayments_api_key' => ['nullable', 'string', 'max:512'],
            'nowpayments_ipn_secret' => ['nullable', 'string', 'max:512'],
        ]);

        if ($validator->fails()) {
            return $editRoute->withErrors($validator);
        }

        $data = $validator->validated();
        $apiKey = trim($data['nowpayments_api_key'] ?? '') ?: $settings->nowpayments_api_key;
        $ipnSecret = trim($data['nowpayments_ipn_secret'] ?? '') ?: $settings->nowpayments_ipn_secret;
        if ($request->boolean('status') && (blank($apiKey) || blank($ipnSecret))) {
            return $editRoute->withErrors(['status' => __('nowpayments.keys_required')]);
        }

        $settings->nowpayments_status = $request->boolean('status');
        $settings->nowpayments_api_key = $apiKey;
        $settings->nowpayments_ipn_secret = $ipnSecret;
        $settings->save();

        return $editRoute->with('flashMessage', (new Flash(content: __('admin/flash.config.settings_success')))->get());
    }
}
