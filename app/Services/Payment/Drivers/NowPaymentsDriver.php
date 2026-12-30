<?php

namespace App\Services\Payment\Drivers;

use App\Services\Payment\NowPayments\NowPaymentsAmounts;
use App\Services\Payment\DTO\PaymentIntent;
use App\Services\Payment\DTO\PaymentIntentResult;
use App\Services\Payment\Interfaces\PaymentGatewayInterface;
use App\Settings\Acquiring\NowPaymentsSettings;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class NowPaymentsDriver implements PaymentGatewayInterface
{
    public const API = 'https://api-sandbox.nowpayments.io/v1';

    private const WALLET_COINS = ['usdtbsc' => 'USDT', 'bnbbsc' => 'BNB'];

    public function currencies(): array
    {
        $settings = app(NowPaymentsSettings::class);
        $mode = $settings->nowpayments_mode;
        [$key] = $settings->credentials($mode);

        return Cache::remember('nowpayments:wallet-bsc:'.$mode.':'.hash('sha256', $key), 300, function () {
            $selected = $this->client()->get('merchant/coins')->throw()->json('selectedCurrencies');
            $currencies = $this->client()->get('full-currencies')->throw()->json('currencies');
            if (!is_array($selected) || !is_array($currencies)) throw new \UnexpectedValueException('Invalid currency list');

            $coins = [];
            foreach ($currencies as $coin) {
                $code = strtolower($coin['code'] ?? '');
                if (!isset(self::WALLET_COINS[$code]) || !($coin['enable'] ?? false)
                    || !($coin['available_for_payment'] ?? false) || !in_array(strtoupper($code), $selected, true)) continue;

                $ticker = self::WALLET_COINS[$code];
                $network = NowPaymentsAmounts::details(['pay_currency' => $code])['network'];
                $coins[$code] = ['code' => $code, 'ticker' => $ticker, 'network' => $network, 'label' => $ticker.' · '.$network];
            }
            if (!$coins) throw new \UnexpectedValueException('No payment networks available');

            return array_values(array_replace(array_intersect_key(self::WALLET_COINS, $coins), $coins));
        });
    }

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

        $currency = $intent->metadata['pay_currency'] ?? null;
        if (!$currency) return new PaymentIntentResult((string) $id, true, $url);

        // Bind the hosted session before redirecting, even when invoice listing requires a JWT.
        try {
            $response = $this->client()->post('invoice-payment', ['iid' => (string) $id, 'pay_currency' => $currency]);
        } catch (\Illuminate\Http\Client\ConnectionException) {
            return new PaymentIntentResult((string) $id, false, message: __('nowpayments.checkout_review'), data: ['review' => true]);
        }
        if ($response->clientError()) {
            return new PaymentIntentResult((string) $id, false, message: __('nowpayments.network_unavailable'));
        }
        try {
            $payment = NowPaymentsAmounts::decode($response->body());
        } catch (\UnexpectedValueException) {
            $payment = [];
        }
        $paymentId = $payment['payment_id'] ?? null;
        if (!$response->successful() || !self::validId($paymentId)
            || ($payment['payment_status'] ?? null) !== 'waiting'
            || ($payment['order_id'] ?? null) !== $intent->metadata['payment_uuid']
            || (string) ($payment['invoice_id'] ?? $id) !== (string) $id
            || ($payment['pay_currency'] ?? null) !== $currency
            || strtolower($payment['price_currency'] ?? '') !== 'usd'
            || !NowPaymentsAmounts::amount($payment['price_amount'] ?? null)?->isEqualTo($intent->amount)) {
            return new PaymentIntentResult((string) $id, false, message: __('nowpayments.checkout_review'), data: ['review' => true]);
        }
        // The trailing slash redirects through HTTP and is blocked in secure embedded checkouts.
        $url = preg_replace('~^https://nowpayments\.io/payment/\?~', 'https://nowpayments.io/payment?', $url);
        $url .= (str_contains($url, '?') ? '&' : '?').'paymentId='.$paymentId;

        return new PaymentIntentResult((string) $id, true, $url, data: [
            'payment_id' => (string) $paymentId,
            'quote' => $this->walletQuote($payment),
        ]);
    }

    private function walletQuote(array $payment): ?array
    {
        $code = $payment['pay_currency'];
        $address = $payment['pay_address'] ?? null;
        $network = $payment['network'] ?? 'bsc';
        $amount = NowPaymentsAmounts::amount($payment['pay_amount'] ?? null);
        if (!isset(self::WALLET_COINS[$code]) || !$amount?->isPositive()
            || !is_string($address) || !preg_match('/^0x[0-9a-fA-F]{40}$/D', $address)
            || $address === '0x'.str_repeat('0', 40)
            || filled($payment['payin_extra_id'] ?? null) || filled($payment['pay_extra_id'] ?? null)
            || !is_string($network) || !in_array(strtolower($network), ['bsc', 'bep20'], true)) {
            return null;
        }

        // Never display an estimate beyond the earlier provider deadline.
        $deadlines = [];
        foreach (['expiration_estimate_date', 'valid_until'] as $key) {
            if (empty($payment[$key])) continue;
            if (!is_string($payment[$key]) || !($timestamp = strtotime($payment[$key]))) return null;
            $deadlines[] = $timestamp;
        }
        if (!$deadlines || min($deadlines) <= time()) return null;

        return [
            'payment_id' => (string) $payment['payment_id'],
            'code' => $code,
            'ticker' => self::WALLET_COINS[$code],
            'network' => NowPaymentsAmounts::details(['pay_currency' => $code])['network'],
            'address' => $address,
            'amount' => (string) $amount,
            'expires_at' => min($deadlines),
        ];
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
