<?php

namespace App\Http\Controllers\Payment\Webhook;

use App\Services\Payment\NowPayments\NowPaymentsCheckout;
use App\Services\Payment\NowPayments\NowPaymentsSignature;
use App\Settings\Acquiring\NowPaymentsSettings;
use Illuminate\Http\Request;
use JsonException;
use stdClass;

class NowPaymentsWebhookController
{
    public function __invoke(Request $request, NowPaymentsSettings $settings, NowPaymentsCheckout $checkout)
    {
        abort_unless(NowPaymentsSettings::available() && $settings->configured(), 404);
        abort_if(strlen($request->getContent()) > 32768, 413);

        $signature = $request->header('x-nowpayments-sig', '');
        abort_unless(preg_match('/^[a-f0-9]{128}$/D', $signature) === 1, 401);

        try {
            $payload = json_decode($request->getContent(), false, 32, JSON_THROW_ON_ERROR);
            abort_unless($payload instanceof stdClass, 400);
            abort_unless(NowPaymentsSignature::matches($payload, $settings->nowpayments_ipn_secret, $signature), 401);
        } catch (JsonException) {
            abort(400);
        }

        abort_unless($checkout->applyStatus((array) $payload), 422);

        return response()->noContent();
    }
}
