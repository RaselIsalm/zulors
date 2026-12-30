<?php

namespace App\Services\Payment\Drivers;

use App\Services\Payment\NowPayments\NowPaymentsAmounts;
use App\Services\Payment\DTO\PaymentIntent;
use App\Services\Payment\DTO\PaymentIntentResult;
use App\Services\Payment\Interfaces\PaymentGatewayInterface;
use App\Settings\Acquiring\NowPaymentsSettings;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

class NowPaymentsDriver implements PaymentGatewayInterface
{
    public const API = 'https://api-sandbox.nowpayments.io/v1';

    public function createPaymentIntent(PaymentIntent $intent): PaymentIntentResult
    {
        $settings = app(NowPaymentsSettings::class);
        $response = $this->client()->post('invoice', [
            'order_id' => $intent->metadata['payment_uuid'],
            'price_amount' => (float) $intent->amount,
            'price_currency' => 'usd',
            'is_fixed_rate' => $settings->nowpayments_fixed_rate,
            'is_fee_paid_by_user' => $settings->nowpayments_fee_by_user,
            'order_description' => $intent->description,
            'ipn_callback_url' => rtrim(config('app.url'), '/').route('webhook.nowpayments', [], false),
            'success_url' => $intent->returnUrl,
            'cancel_url' => $intent->cancelUrl,
        ]);

        if (in_array($response->status(), [400, 401, 403, 422, 429], true)) {
            return new PaymentIntentResult(null, false, message: __('nowpayments.checkout_unavailable'));
        }

        $invoice = $response->json();
        $id = $invoice['id'] ?? null;
        $url = $invoice['invoice_url'] ?? null;

        if (! $response->successful() || ! self::validId($id) || ! is_string($url) || ! $this->validCheckoutUrl($url)) {
            return new PaymentIntentResult(null, false, message: __('nowpayments.checkout_review'), data: ['review' => true]);
        }

        return new PaymentIntentResult((string) $id, true, $url);
    }

    public function retrievePayment(string $id, ?string $mode = null): array
    {
        if (!self::validId($id)) throw new \UnexpectedValueException('Invalid payment ID');

        return NowPaymentsAmounts::decode($this->client($mode)->get('payment/'.$id)->throw()->body());
    }

    public function retrieveInvoicePayments(string $invoiceId, ?string $mode = null): array
    {
        // Throw on 401/429; an inaccessible list is never proof of non-payment.
        $settings = app(NowPaymentsSettings::class);
        $mode ??= $settings->nowpayments_mode;
        $client = $this->client($mode);
        if (filled($token = $settings->token($mode))) $client->withToken($token);
        $body = $client->get('payment/', [
            'invoiceid' => $invoiceId, 'limit' => 100, 'page' => 0,
        ])->throw()->body();
        $response = NowPaymentsAmounts::decode($body);
        if (!is_array(json_decode($body)->data ?? null) || ! is_array($response['data'] ?? null)
            || (empty($response['data']) && blank($token))
            || !empty($response['hasNextPage'])
            || !array_is_list($response['data']) || count($response['data']) >= 100
            || (int) ($response['total'] ?? 0) > count($response['data'])
            || (int) ($response['pagesCount'] ?? 1) > 1) {
            throw new \UnexpectedValueException('Incomplete NOWPayments invoice lookup');
        }
        return $response['data'];
    }

    public static function validId(mixed $id): bool
    {
        return (is_int($id) || is_string($id)) && preg_match('/^[0-9]{1,40}$/D', (string) $id) === 1;
    }

    private function client(?string $mode = null): PendingRequest
    {
        $settings = app(NowPaymentsSettings::class);
        $mode ??= $settings->nowpayments_mode;
        [$key] = $settings->credentials($mode);
        if (blank($key)) throw new \UnexpectedValueException('Missing provider credentials');

        return Http::baseUrl($mode === 'live' ? 'https://api.nowpayments.io/v1' : self::API)
            ->withHeaders(['x-api-key' => $key])
            ->acceptJson()
            ->connectTimeout(3)
            ->timeout(8)
            ->withoutRedirecting();
    }

    private function validCheckoutUrl(string $url): bool
    {
        $parts = parse_url($url);
        $host = strtolower($parts['host'] ?? '');

        return ($parts['scheme'] ?? null) === 'https'
            && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['port'])
            && ($host === 'nowpayments.io' || str_ends_with($host, '.nowpayments.io'));
    }
}
