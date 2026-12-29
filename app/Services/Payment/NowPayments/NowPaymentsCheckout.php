<?php

namespace App\Services\Payment\NowPayments;

use App\Enums\Payment\PaymentStatus;
use App\Enums\Payment\PaymentType;
use App\Models\Payment;
use App\Models\User;
use App\Services\Payment\Drivers\NowPaymentsDriver;
use App\Services\Payment\DTO\PaymentIntent;
use App\Services\Payment\DTO\PaymentIntentResult;
use App\Services\Payment\Handlers\DepositPaymentHandler;
use App\Services\Payment\PaymentIntentService;
use App\Settings\Acquiring\NowPaymentsSettings;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class NowPaymentsCheckout
{
    public function initiate(User $user, float $amount, ?string $requestKey): PaymentIntentResult
    {
        $settings = app(NowPaymentsSettings::class);
        abort_unless(NowPaymentsSettings::available() && $settings->nowpayments_status && $settings->configured(), 404);

        if ($user->wallet?->currency !== 'USD') {
            throw ValidationException::withMessages(['provider' => __('nowpayments.usd_wallet_required')]);
        }

        validator(['amount' => $amount], [
            'amount' => ['required', 'numeric', 'gt:0', 'min:'.$settings->minimumUsd(), 'max:'.$settings->nowpayments_maximum_usd],
        ])->validate();

        if ($requestKey !== null && ! preg_match('/^[A-Za-z0-9._:-]{1,128}$/D', $requestKey)) {
            throw ValidationException::withMessages(['Idempotency-Key' => 'The deposit idempotency key is invalid.']);
        }

        $usd = number_format($amount, 2, '.', '');
        $charge = BigDecimal::of($usd)->multipliedBy((string) $settings->nowpayments_percent_charge)
            ->dividedBy(100, 8)->plus((string) $settings->nowpayments_fixed_charge)
            ->toScale(2, \Brick\Math\RoundingMode::HalfUp);
        $total = (string) BigDecimal::of($usd)->plus($charge);
        $payment = DB::transaction(function () use ($user, $requestKey, $usd, $total, $charge, $settings) {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $existing = $requestKey === null ? null : $user->payments()->where('request_idempotency_key', $requestKey)->first();

            if ($existing) {
                if ($existing->payment_method !== NowPaymentsSettings::DRIVER || ! $this->sameAmount($existing->amount, $usd)) {
                    throw ValidationException::withMessages(['Idempotency-Key' => 'This deposit key was already used with different deposit details.']);
                }

                return $existing;
            }

            return $user->payments()->create([
                'payment_uuid' => (string) Str::uuid(),
                'request_idempotency_key' => $requestKey,
                'payment_type' => PaymentType::DEPOSIT,
                'payment_method' => NowPaymentsSettings::DRIVER,
                'status' => PaymentStatus::PENDING,
                'amount' => $usd,
                'currency' => 'USD',
                'metadata' => ['nowpayments' => ['state' => 'creating', 'total_usd'=>$total, 'charge_usd'=>(string) $charge, 'mode'=>$settings->nowpayments_mode]],
            ]);
        }, 3);

        if (! $payment->wasRecentlyCreated) {
            $url = $payment->status->isPending() ? data_get($payment->metadata, 'nowpayments.checkout_url') : null;

            return $url
                ? new PaymentIntentResult($payment->reference_id, true, $url)
                : new PaymentIntentResult(null, false, message: __($payment->status->isPending()
                    ? 'nowpayments.checkout_review' : 'nowpayments.checkout_unavailable'));
        }

        $returnUrl = rtrim(config('app.url'), '/').route('callback.nowpayments', ['uuid' => $payment->payment_uuid], false);
        $intent = new PaymentIntent(
            __('payment.intents.deposit.title'),
            __('payment.intents.deposit.description', ['app_name' => config('app.name')]),
            $total,
            'USD',
            $returnUrl,
            $returnUrl.'?cancelled=1',
            ['payment_uuid' => $payment->payment_uuid],
        );

        try {
            $result = app(PaymentIntentService::class, ['driverName' => NowPaymentsSettings::DRIVER])->initiate($intent);
        } catch (ConnectionException) {
            $result = new PaymentIntentResult(null, false, message: __('nowpayments.checkout_review'), data: ['review' => true]);
        }

        $review = $result->data['review'] ?? false;
        $payment->update([
            'reference_id' => $result->referenceId,
            'status' => $result->success || $review ? PaymentStatus::PENDING : PaymentStatus::FAILED,
            'metadata' => ['nowpayments' => [
                'total_usd'=>$total, 'charge_usd'=>(string) $charge, 'mode'=>$settings->nowpayments_mode,
                'state' => $result->success ? 'open' : ($review ? 'needs_review' : 'failed'),
                'checkout_url' => $result->success ? $result->url : null,
            ]],
        ]);

        if ($review) {
            Log::warning('NOWPayments invoice creation needs review', ['payment_id' => $payment->id]);
        }

        return $result;
    }

    public function applyStatus(array $payload, ?Payment $knownPayment = null): bool
    {
        $orderId = $payload['order_id'] ?? null;
        $providerId = $payload['payment_id'] ?? null;
        if (! is_string($orderId) || ! Str::isUuid($orderId) || ! NowPaymentsDriver::validId($providerId)) {
            return false;
        }

        return DB::transaction(function () use ($payload, $orderId, $providerId, $knownPayment) {
            $payment = Payment::query()->where('payment_uuid', $orderId)
                ->where('payment_method', NowPaymentsSettings::DRIVER)
                ->where('payment_type', PaymentType::DEPOSIT->value)
                ->lockForUpdate()->first();

            $invoiceId = $payload['invoice_id'] ?? $knownPayment?->reference_id;
            if (! $payment || $payment->currency !== 'USD' || ! NowPaymentsDriver::validId($invoiceId)
                || ($knownPayment && $knownPayment->id !== $payment->id)) {
                return false;
            }

            $metadata = $payment->metadata ?? [];
            $checkout = $metadata['nowpayments'] ?? [];
            $sameQuote = is_string($payload['price_currency'] ?? null) && strtolower($payload['price_currency']) === 'usd'
                && $this->sameAmount($payload['price_amount'] ?? null, $checkout['total_usd'] ?? $payment->amount);
            $canRecoverInvoice = $payment->reference_id === null && ! $knownPayment && $sameQuote
                && ($checkout['state'] ?? null) === 'needs_review';
            if (! $canRecoverInvoice && (string) $invoiceId !== $payment->reference_id) {
                return false;
            }
            $providerId = (string) $providerId;
            if (isset($checkout['payment_id']) && $checkout['payment_id'] !== $providerId) {
                Log::warning('NOWPayments invoice received a second payment attempt', ['payment_id' => $payment->id]);

                return false;
            }

            if ($payment->status->isCompleted()) {
                return true;
            }

            $status = $payload['payment_status'] ?? null;
            $checkout['payment_id'] = $providerId;
            $checkout['last_checked_at'] = now()->toDateTimeString();
            $paidAsset = $payload['pay_currency'] ?? null;
            $sameAsset = is_string($paidAsset) && filled($paidAsset)
                && (! isset($checkout['pay_currency']) || $checkout['pay_currency'] === $paidAsset)
                && (! isset($payload['actually_paid_currency']) || $payload['actually_paid_currency'] === $paidAsset);
            if ($sameQuote && $sameAsset) {
                $checkout['pay_currency'] = $paidAsset;
            }
            $eligible = $sameQuote && $sameAsset
                && $this->sameAmount($payload['actually_paid'] ?? null, $payload['pay_amount'] ?? null);
            $needsReview = ! $sameQuote || ! $sameAsset || $status === 'partially_paid' || ($status === 'finished' && ! $eligible);
            if ($needsReview && $checkout['state'] !== 'needs_review') {
                Log::warning('NOWPayments payment needs review', ['payment_id' => $payment->id]);
            }
            $checkout['state'] = $needsReview ? 'needs_review' : ($status === 'finished' ? 'finished' : $checkout['state']);
            $metadata['nowpayments'] = $checkout;
            $payment->update(['reference_id' => (string) $invoiceId, 'metadata' => $metadata]);

            $handler = new DepositPaymentHandler($payment);
            if (! $needsReview) {
                match ($status) {
                    'finished' => $handler->handleSuccess(),
                    'failed' => $handler->handleFailure(),
                    'expired' => $handler->handleExpiration(),
                    default => null,
                };
            }

            return true;
        }, 3);
    }

    public function reconcile(Payment $payment, NowPaymentsDriver $driver): void
    {
        $providerId = data_get($payment->metadata, 'nowpayments.payment_id');
        if (! NowPaymentsDriver::validId($providerId)) {
            return;
        }

        try {
            $payload = $driver->retrievePayment($providerId, data_get($payment->metadata, 'nowpayments.mode', 'sandbox'));
            if ((string) ($payload['payment_id'] ?? '') === $providerId) {
                $this->applyStatus($payload, $payment);
            }
        } catch (ConnectionException|RequestException $error) {
            Log::warning('NOWPayments status request failed', ['payment_id' => $payment->id]);
        }
    }

    private function sameAmount(mixed $left, mixed $right): bool
    {
        if (! is_numeric($left) || ! is_numeric($right)) {
            return false;
        }

        try {
            $amount = BigDecimal::of((string) $left);

            return $amount->isPositive() && $amount->isEqualTo((string) $right);
        } catch (MathException) {
            return false;
        }
    }
}
