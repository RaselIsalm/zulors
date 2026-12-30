<?php

namespace App\Http\Controllers\Payment\Webhook;

use App\Services\Payment\NowPayments\NowPaymentsInbox;
use App\Services\Payment\NowPayments\NowPaymentsSignature;
use App\Settings\Acquiring\NowPaymentsSettings;
use Illuminate\Http\Request;
use App\Models\Payment;
use App\Services\Payment\NowPayments\NowPaymentsAmounts;
use JsonException;
use stdClass;

class NowPaymentsWebhookController
{
    public function __invoke(Request $request, NowPaymentsSettings $settings)
    {
        abort_unless(NowPaymentsSettings::available(), 404);
        abort_if(strlen($request->getContent()) > 32768, 413);

        $signature = $request->header('x-nowpayments-sig', '');
        abort_unless(preg_match('/^[a-f0-9]{128}$/D', $signature) === 1, 401);

        try {
            $payload = json_decode($request->getContent(), false, 32, JSON_THROW_ON_ERROR);
            abort_unless($payload instanceof stdClass, 400);
            abort_unless(is_string($payload->order_id ?? null) && \Illuminate\Support\Str::isUuid($payload->order_id), 401);
            $payment = Payment::where('payment_method', 'nowpayments')->where('payment_uuid', $payload->order_id)->first();
            $mode = data_get($payment?->metadata, 'nowpayments.mode', 'sandbox');
            [, $secret] = $settings->credentials($mode);
            abort_unless($payment && filled($secret) && NowPaymentsSignature::matches($payload, $secret, $signature), 401);
            $data = NowPaymentsAmounts::decode($request->getContent());
        } catch (JsonException) {
            abort(400);
        }

        // Ask for redelivery if the invoice response is still in flight.
        abort_if(data_get($payment->metadata, 'nowpayments.state') === 'creating', 503);
        abort_unless(NowPaymentsInbox::receive($data, $mode), 422);

        return response()->noContent();
    }
}
