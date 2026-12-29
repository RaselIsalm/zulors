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
            $status = $payload['payment_status'] ?? null;
            if (! in_array($status, ['waiting', 'confirming', 'confirmed', 'sending', 'finished', 'failed', 'expired', 'partially_paid', 'refunded', 'wrong_asset_confirmed'], true)) {
                return false;
            }
            $attempts = $checkout['attempts'] ?? [];
            // Migrate the previously stored single attempt without losing its history.
            if (isset($checkout['payment_id']) && ! isset($attempts[$checkout['payment_id']])) {
                $attempts[$checkout['payment_id']] = [
                    'status' => $checkout['provider_status'] ?? 'waiting',
                    'funded' => in_array($checkout['state'] ?? '', ['processing', 'finished', 'needs_review'], true),
                ];
            }
            if (! isset($attempts[$providerId]) && count($attempts) >= 100) return false;
            $previous = $attempts[$providerId] ?? [];
            $funded = is_numeric($payload['actually_paid'] ?? null) && (float) $payload['actually_paid'] > 0;
            $sameAsset = is_string($payload['pay_currency'] ?? null) && filled($payload['pay_currency'])
                && (! isset($payload['actually_paid_currency']) || $payload['actually_paid_currency'] === $payload['pay_currency']);
            $eligible = $sameQuote && $sameAsset
                && $this->sameAmount($payload['actually_paid'] ?? null, $payload['pay_amount'] ?? null);
            $needsReview = ! $sameQuote || ($funded && ! $sameAsset)
                || in_array($status, ['partially_paid', 'wrong_asset_confirmed', 'refunded'], true)
                || ($status === 'finished' && ! $eligible);
            // Older notifications cannot undo evidence of funds or a final attempt.
            if (in_array($previous['status'] ?? '', ['finished', 'partially_paid', 'refunded'], true)
                && ! in_array($status, ['finished', 'partially_paid', 'refunded'], true)) return true;
            if (in_array($previous['status'] ?? '', ['confirming', 'confirmed', 'sending'], true) && $status === 'waiting') return true;
            $attempts[$providerId] = ['status' => $status, 'funded' => $funded || ($previous['funded'] ?? false),
                'review' => $needsReview, 'eligible' => $eligible, 'currency' => $payload['pay_currency'] ?? null];
            $checkout['attempts'] = $attempts;
            $checkout['last_checked_at'] = now()->toDateTimeString();
            $checkout['provider_status'] = $status;
            $fundedAttempts = array_filter($attempts, fn ($a) => ($a['funded'] ?? false)
                || in_array($a['status'], ['confirming', 'confirmed', 'sending', 'finished', 'partially_paid'], true));
            $needsReview = count($fundedAttempts) > 1 || collect($attempts)->contains(fn ($a) => $a['review'] ?? false);
            $processing = collect($attempts)->contains(fn ($a) => in_array($a['status'], ['confirming', 'confirmed', 'sending'], true));
            $finished = collect($attempts)->search(fn ($a) => $a['status'] === 'finished' && ($a['eligible'] ?? false));
            $allClosed = collect($attempts)->every(fn ($a) => in_array($a['status'], ['failed', 'expired'], true));
            $checkout['state'] = match (true) {
                $needsReview => 'needs_review',
                $finished !== false => 'finished',
                $processing => 'processing',
                $allClosed => $status,
                default => 'awaiting_payment',
            };
            $checkout['payment_id'] = $finished !== false ? (string) $finished : $providerId;
            $checkout['pay_currency'] = $payload['pay_currency'] ?? null;
            $metadata['nowpayments'] = $checkout;
            $payment->update(['reference_id' => (string) $invoiceId, 'metadata' => $metadata]);
            if ($payment->status->isCompleted()) return true;
            // A failed old attempt must not close a newer waiting/processing attempt.
            $status = $checkout['state'];
            if (in_array($status, ['awaiting_payment', 'processing', 'needs_review'], true) && ! $payment->status->isPending()) {
                $payment->update(['status' => PaymentStatus::PENDING]);
            }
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
        $mode = data_get($payment->metadata, 'nowpayments.mode', 'sandbox');
        $error = null;
        try {
            if (! NowPaymentsDriver::validId($payment->reference_id)) {
                throw new \UnexpectedValueException('Missing invoice ID');
            }
            $providerId = data_get($payment->metadata, 'nowpayments.payment_id');
            if (NowPaymentsDriver::validId($providerId)) {
                $ids = array_unique(array_merge([(string) $providerId], array_keys(data_get($payment->metadata, 'nowpayments.attempts', []))));
                foreach ($ids as $id) {
                    $payload = $driver->retrievePayment((string) $id, $mode);
                    if ((string) ($payload['payment_id'] ?? '') !== (string) $id || ! $this->applyStatus($payload, $payment)) {
                        throw new \UnexpectedValueException('Unmatched payment');
                    }
                }
            } else {
                $attempts = $driver->retrieveInvoicePayments($payment->reference_id, $mode);
                // Validate and register the whole batch before any credit can occur.
                foreach ($attempts as $payload) {
                    if (! is_array($payload) || ! NowPaymentsDriver::validId($payload['payment_id'] ?? null)
                        || (string) ($payload['invoice_id'] ?? '') !== $payment->reference_id
                        || ($payload['order_id'] ?? '') !== $payment->payment_uuid) {
                        throw new \UnexpectedValueException('Unmatched invoice lookup');
                    }
                }
                if ($attempts !== []) {
                    DB::transaction(function () use ($payment, $attempts) {
                        $fresh = Payment::lockForUpdate()->findOrFail($payment->id);
                        $metadata = $fresh->metadata ?? [];
                        foreach ($attempts as $payload) {
                            $id = (string) $payload['payment_id'];
                            if (! isset($metadata['nowpayments']['attempts'][$id])) {
                                $metadata['nowpayments']['attempts'][$id] = ['status' => 'waiting',
                                    'funded' => (is_numeric($payload['actually_paid'] ?? null) && (float) $payload['actually_paid'] > 0)
                                        || in_array($payload['payment_status'] ?? '', ['confirming', 'confirmed', 'sending', 'finished', 'partially_paid'], true)];
                            }
                        }
                        $fresh->update(['metadata' => $metadata]);
                    });
                }
                foreach ($attempts as $payload) {
                    if (! is_array($payload) || ! $this->applyStatus($payload, $payment)) {
                        throw new \UnexpectedValueException('Unmatched invoice attempt');
                    }
                }
                if ($attempts === [] && ! $payment->created_at->isGt(now()->subDays(7))) {
                    DB::transaction(function () use ($payment) {
                        $fresh = Payment::lockForUpdate()->findOrFail($payment->id);
                        // A webhook may have arrived while the lookup was in flight.
                        if ($fresh->status->isPending() && ! data_get($fresh->metadata, 'nowpayments.payment_id')) {
                            $metadata = $fresh->metadata;
                            $metadata['nowpayments']['state'] = 'expired';
                            $metadata['nowpayments']['expiry_reason'] = 'unpaid_invoice';
                            $fresh->update(['metadata' => $metadata]);
                            (new DepositPaymentHandler($fresh))->handleExpiration();
                        }
                    });
                }
            }
        } catch (ConnectionException|RequestException|\UnexpectedValueException $exception) {
            $error = $exception instanceof RequestException ? 'http_'.$exception->response->status() : 'lookup_failed';
            Log::warning('NOWPayments reconciliation incomplete', ['payment_id' => $payment->id, 'reason' => $error]);
        } finally {
            DB::transaction(function () use ($payment, $error) {
                $fresh = Payment::lockForUpdate()->find($payment->id);
                if (! $fresh) return;
                $metadata = $fresh->metadata ?? [];
                $metadata['nowpayments']['last_reconciled_at'] = now()->toDateTimeString();
                $metadata['nowpayments']['reconcile_error'] = $error;
                $metadata['nowpayments']['next_check_at'] = now()->addMinutes($error ? 60 : 5)->toDateTimeString();
                $fresh->update(['metadata' => $metadata]);
            });
        }
    }

    public static function detailState(Payment $payment): string
    {
        if (! $payment->status->isPending()) return $payment->status->value;
        return match (data_get($payment->metadata, 'nowpayments.state')) {
            'needs_review' => 'needs_review',
            'processing' => 'processing',
            default => 'awaiting_payment',
        };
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
