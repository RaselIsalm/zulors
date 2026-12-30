<?php

namespace App\Services\Payment\NowPayments;

use App\Enums\Payment\PaymentStatus;
use App\Events\Wallet\DepositChanged;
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
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class NowPaymentsCheckout
{
    public function initiate(User $user, float $amount, ?string $requestKey, ?string $payCurrency = null): PaymentIntentResult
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

        if ($payCurrency !== null) {
            try {
                $coins = app(NowPaymentsDriver::class)->currencies();
            } catch (\Illuminate\Http\Client\HttpClientException|\UnexpectedValueException) {
                return new PaymentIntentResult(null, false, message: __('nowpayments.checkout_unavailable'));
            }
            if (!in_array($payCurrency, array_column($coins, 'code'), true)) {
                throw ValidationException::withMessages(['provider' => __('nowpayments.network_unavailable')]);
            }
        }

        $usd = number_format($amount, 2, '.', '');
        $charge = BigDecimal::of($usd)->multipliedBy((string) $settings->nowpayments_percent_charge)
            ->dividedBy(100, 8)->plus((string) $settings->nowpayments_fixed_charge)
            ->toScale(2, \Brick\Math\RoundingMode::HalfUp);
        $total = (string) BigDecimal::of($usd)->plus($charge);
        $payment = DB::transaction(function () use ($user, $requestKey, $usd, $total, $charge, $settings, $payCurrency) {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $existing = $requestKey === null ? null : $user->payments()->where('request_idempotency_key', $requestKey)->first();

            if ($existing) {
                if ($existing->payment_method !== NowPaymentsSettings::DRIVER
                    || data_get($existing->metadata, 'nowpayments.mode','sandbox') !== $settings->nowpayments_mode
                    || data_get($existing->metadata, 'nowpayments.requested_currency') !== $payCurrency
                    || !$this->sameAmount($existing->amount, $usd)) {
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
                'metadata' => ['nowpayments' => ['state' => 'creating', 'requested_currency' => $payCurrency, 'total_usd'=>$total, 'charge_usd'=>(string) $charge, 'mode'=>$settings->nowpayments_mode]],
            ]);
        }, 3);

        if (! $payment->wasRecentlyCreated) {
            $url = $payment->status->isPending()
                && in_array(data_get($payment->metadata, 'nowpayments.state'), ['open','awaiting_payment'], true)
                ? data_get($payment->metadata, 'nowpayments.checkout_url') : null;

            return $url
                ? new PaymentIntentResult($payment->reference_id, true, $url, data: [
                    'order_id' => $payment->payment_uuid,
                    'quote' => Cache::get('nowpayments:quote:'.$payment->payment_uuid),
                ])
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
            ['payment_uuid' => $payment->payment_uuid, 'pay_currency' => $payCurrency],
        );

        try {
            $result = app(PaymentIntentService::class, ['driverName' => NowPaymentsSettings::DRIVER])->initiate($intent);
        } catch (ConnectionException) {
            $result = new PaymentIntentResult(null, false, message: __('nowpayments.checkout_review'), data: ['review' => true]);
        }

        $result->data['order_id'] = $payment->payment_uuid;
        $review = $result->data['review'] ?? false;
        $payment->update([
            'reference_id' => $result->referenceId,
            'status' => $result->success || $review ? PaymentStatus::PENDING : PaymentStatus::FAILED,
            'metadata' => ['nowpayments' => [
                'total_usd'=>$total, 'charge_usd'=>(string) $charge, 'mode'=>$settings->nowpayments_mode,
                'requested_currency' => $payCurrency,
                'pay_currency' => $payCurrency,
                'payment_id' => $result->data['payment_id'] ?? null,
                'state' => $result->success ? 'open' : ($review ? 'needs_review' : 'failed'),
                'checkout_url' => $result->success ? $result->url : null,
            ]],
        ]);

        // Keep the address out of the permanent ledger. A retry can reuse the
        // same invoice even after the short-lived QR quote leaves the cache.
        if (!empty($result->data['quote'])) {
            $result->data['quote']['deposit_usd'] = $usd;
            $result->data['quote']['charge_usd'] = (string) $charge;
            $result->data['quote']['total_usd'] = $total;
        }

        $quote = $result->data['quote'] ?? null;
        if ($quote && $quote['expires_at'] > time()) {
            Cache::put('nowpayments:quote:'.$payment->payment_uuid, $quote, $quote['expires_at'] - time());
        }

        if ($review) {
            Log::warning('NOWPayments invoice creation needs review', ['payment_id' => $payment->id]);
        }

        return $result;
    }

    public static function walletReceipt(Payment $payment): array
    {
        $checkout = $payment->metadata['nowpayments'] ?? [];
        $id = $checkout['credited_id'] ?? $checkout['payment_id'] ?? null;
        $attempt = $checkout['attempts'][$id] ?? [];
        $details = array_intersect_key($attempt['details'] ?? [], array_flip([
            'pay_amount','actually_paid','network','txid','difference','actually_paid_currency',
        ]));
        $reason = $checkout['review_reason'] ?? null;
        if ($payment->status === PaymentStatus::REFUNDED) $reason = null;

        return $details + [
            'charge_usd' => $checkout['charge_usd'] ?? '0.00',
            'total_usd' => $checkout['total_usd'] ?? $payment->amount,
            'credited_usd' => $checkout['credited_usd'] ?? ($payment->status->isCompleted() ? $payment->amount : '0.00'),
            'credited_at' => $checkout['credited_at'] ?? null,
            'payment_id' => $id,
            'currency' => $attempt['currency'] ?? $checkout['pay_currency'] ?? null,
            'review' => $reason ? __('nowpayments.reasons.'.$reason) : null,
        ];
    }

    public function applyStatus(array $payload, ?Payment $knownPayment = null): bool
    {
        $orderId = $payload['order_id'] ?? null;
        $providerId = $payload['payment_id'] ?? null;
        if (! is_string($orderId) || ! Str::isUuid($orderId) || ! NowPaymentsDriver::validId($providerId)) {
            return false;
        }

        return $this->applyBatch([$payload], $orderId, $knownPayment);
    }

    private function applyBatch(array $batch, string $orderId, ?Payment $known): bool
    {
        return DB::transaction(function () use ($batch, $orderId, $known) {
            $payment = Payment::where('payment_uuid', $orderId)->where('payment_method', 'nowpayments')
                ->where('payment_type', PaymentType::DEPOSIT)->lockForUpdate()->first();
            if (!$payment || $payment->currency !== 'USD' || ($known && $known->id !== $payment->id)) return false;
            $metadata = $payment->metadata ?? [];
            $checkout = $metadata['nowpayments'] ?? [];
            $attempts = $checkout['attempts'] ?? [];
            if (isset($checkout['payment_id']) && !isset($attempts[$checkout['payment_id']])) {
                $attempts[$checkout['payment_id']] = [
                    'status' => $checkout['provider_status'] ?? ($payment->status->isCompleted() ? 'finished' : 'waiting'),
                    'currency' => $checkout['pay_currency'] ?? null,
                    'funded' => in_array($checkout['state'] ?? '', ['processing','finished','needs_review'], true),
                ];
            }
            $invoice = $payment->reference_id;
            $before = [$attempts, $checkout['state'] ?? null];
            // Validate the entire response before deciding whether a single funded attempt is eligible.
            $quotes = [];
            foreach ($batch as $payload) {
                if (!is_array($payload)) return false;
                $id = $payload['payment_id'] ?? null;
                if (!NowPaymentsDriver::validId($id)) return false;
                $invoiceId = $payload['invoice_id'] ?? ($known && isset($attempts[$id]) ? $invoice : null);
                if (!NowPaymentsDriver::validId($invoiceId)
                    || ($payload['order_id'] ?? null) !== $orderId || isset($quotes[$id])
                    || !in_array($payload['payment_status'] ?? null, NowPaymentsAttempt::STATUSES, true)) return false;

                $quotes[$id] = is_string($payload['price_currency'] ?? null) && strtolower($payload['price_currency']) === 'usd'
                    && $this->sameAmount($payload['price_amount'] ?? null, $checkout['total_usd'] ?? $payment->amount);
                if ($invoice === null && !$known && $quotes[$id] && ($checkout['state'] ?? '') === 'needs_review') {
                    $invoice = (string) $invoiceId;
                }
                if ($invoice !== (string) $invoiceId) return false;
            }
            if (count($attempts + $quotes) > 100) return false;
            $mode = $checkout['mode'] ?? 'sandbox';
            if (DB::table('nowpayment_attempts')->where('mode',$mode)->whereIn('provider_id',array_map('strval',array_keys($quotes)))
                ->where('payment_id','!=',$payment->id)->exists()) return false;
            foreach ($batch as $payload) {
                $id = (string) $payload['payment_id'];
                $attempt = NowPaymentsAttempt::record($payment, $payload, $quotes[$id], $attempts[$id] ?? []);
                if ($attempt === null) throw new \UnexpectedValueException('Payment attempt already bound');
                $attempts[$id] = $attempt;
                if ($known) {
                    $body = NowPaymentsInbox::safePayload($payload);
                    DB::table('payment_webhook_events')->insertOrIgnore([
                        'provider' => 'nowpayments', 'provider_event_id' => hash('sha256', 'api|'.$mode.'|'.$body),
                        'object_id' => $orderId, 'event_type' => 'api.'.$payload['payment_status'],
                        'payload' => $body, 'status' => 'processed', 'attempts' => 1, 'processed_at' => now(),
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
            }
            $funded = array_filter($attempts, fn ($a) => ($a['funded'] ?? false)
                || in_array($a['status'], [...NowPaymentsAttempt::PROCESSING,'finished','partially_paid'], true));
            $problems = array_filter($attempts, fn ($a) => $a['review'] ?? false);
            $finished = collect($attempts)->search(fn ($a) => $a['status'] === 'finished' && ($a['eligible'] ?? false));
            $processing = collect($attempts)->contains(fn ($a) => in_array($a['status'], NowPaymentsAttempt::PROCESSING, true));
            $closed = collect($attempts)->every(fn ($a) => in_array($a['status'], NowPaymentsAttempt::CLOSED, true));
            $review = count($funded) > 1 || $problems !== [];
            $selected = (string) ($checkout['credited_id'] ?? array_key_first($funded) ?? array_key_first($problems) ?? $id);
            $active = $attempts[$selected];
            $checkout['state'] = match (true) {
                $payment->status === PaymentStatus::REFUNDED => 'refunded',
                $review => 'needs_review',
                $finished !== false => 'finished',
                $processing => 'processing',
                $closed => $attempts[$id]['status'],
                default => 'awaiting_payment',
            };
            $checkout['review_reason'] = count($funded) > 1 ? 'multiple_payments'
                : ($problems ? (reset($problems)['reason'] ?? 'needs_review') : ($active['reason'] ?? null));
            $checkout['attempts'] = $attempts;
            $checkout['provider_status'] = $active['status'];
            $checkout['payment_id'] = $selected;
            $checkout['pay_currency'] = $active['currency'] ?? null;
            $checkout['last_checked_at'] = now()->toDateTimeString();
            $settle = !$review && $finished !== false && in_array($payment->status, [
                PaymentStatus::PENDING, PaymentStatus::EXPIRED, PaymentStatus::FAILED, PaymentStatus::CANCELLED,
            ], true);
            if ($settle) {
                $checkout['credited_id'] = (string) $finished;
                $checkout['credited_at'] = now()->toIso8601String();
                $checkout['credited_usd'] = $payment->amount;
            }
            $metadata['nowpayments'] = $checkout;
            $payment->update(['reference_id' => $invoice, 'metadata' => $metadata]);
            if ($settle) {
                (new DepositPaymentHandler($payment))->handleSuccess();
            } elseif (in_array($payment->status, [PaymentStatus::PENDING,PaymentStatus::FAILED,PaymentStatus::EXPIRED,PaymentStatus::CANCELLED], true)) {
                $payment->update(['status' => match ($checkout['state']) {
                    'failed' => PaymentStatus::FAILED,
                    'expired' => PaymentStatus::EXPIRED,
                    'cancelled' => PaymentStatus::CANCELLED,
                    default => PaymentStatus::PENDING,
                }]);
            }
            if ($settle || $before !== [$attempts, $checkout['state']]) {
                DB::afterCommit(fn () => DepositChanged::notify($payment->user_id, $orderId));
            }

            return true;
        }, 3);
    }

    public function reconcile(Payment $payment, NowPaymentsDriver $driver, ?string $manualId = null, ?string $requiredStatus = null): bool
    {
        $mode = data_get($payment->metadata, 'nowpayments.mode', 'sandbox');
        $error = null;
        try {
            if ($manualId !== null && !NowPaymentsDriver::validId($manualId)) throw new \UnexpectedValueException('Invalid provider ID');
            if (!NowPaymentsDriver::validId($payment->reference_id)) throw new \UnexpectedValueException('Missing invoice ID');
            $providerId = data_get($payment->metadata, 'nowpayments.payment_id');
            $batch = [];
            if ($manualId !== null || NowPaymentsDriver::validId($providerId)) {
                $ids = array_unique(array_filter([$manualId, $providerId, ...array_keys(data_get($payment->metadata, 'nowpayments.attempts', []))],
                    fn ($id) => NowPaymentsDriver::validId($id)));
                // Bound sequential requests within the queue timeout. A list must cover every known attempt.
                if (count($ids) > 10) {
                    $batch = $driver->retrieveInvoicePayments($payment->reference_id, $mode);
                    if (array_diff($ids, array_column($batch, 'payment_id'))) {
                        throw new \UnexpectedValueException('Missing invoice attempts');
                    }
                    $ids = [];
                }
                $ids = array_values(array_map('strval', $ids));
                for ($i = 0; $i < count($ids); $i++) {
                    $id = $ids[$i];
                    $payload = $driver->retrievePayment((string) $id, $mode);
                    if ((string) ($payload['payment_id'] ?? '') !== (string) $id) throw new \UnexpectedValueException('Unmatched payment');
                    // A different asset can settle under a child ID while the original stays waiting.
                    $extra = $payload['payment_extra_ids'] ?? [];
                    if (!is_array($extra) || count($extra) > 10 || ($payload['order_id'] ?? null) !== $payment->payment_uuid
                        || (string) ($payload['invoice_id'] ?? $payment->reference_id) !== $payment->reference_id) {
                        throw new \UnexpectedValueException('Unmatched payment links');
                    }
                    foreach ($extra as $linked) {
                        if (!NowPaymentsDriver::validId($linked)) throw new \UnexpectedValueException('Invalid payment link');
                        if (!in_array((string) $linked, $ids, true)) $ids[] = (string) $linked;
                    }
                    if (count($ids) > 10) throw new \UnexpectedValueException('Too many payment links');
                    $batch[] = $payload;
                }
            } else {
                $batch = $driver->retrieveInvoicePayments($payment->reference_id, $mode);
                if ($batch === [] && !$payment->created_at->isGt(now()->subDays(7))) {
                    DB::transaction(function () use ($payment) {
                        $fresh = Payment::lockForUpdate()->findOrFail($payment->id);
                        if ($fresh->status->isPending() && !data_get($fresh->metadata, 'nowpayments.payment_id')
                            && in_array(data_get($fresh->metadata,'nowpayments.state'), ['open','awaiting_payment'], true)) {
                            $metadata = $fresh->metadata;
                            $metadata['nowpayments']['state'] = 'expired';
                            $metadata['nowpayments']['expiry_reason'] = 'unpaid_invoice';
                            $fresh->update(['metadata' => $metadata]);
                            (new DepositPaymentHandler($fresh))->handleExpiration();
                            DB::afterCommit(fn () => DepositChanged::notify($fresh->user_id, $fresh->payment_uuid));
                        }
                    });
                }
            }
            if ($requiredStatus !== null && ($manualId === null || !collect($batch)->contains(
                fn ($row) => (string) ($row['payment_id'] ?? '') === $manualId && ($row['payment_status'] ?? null) === $requiredStatus
            ))) {
                throw new \UnexpectedValueException('Unverified provider status');
            }
            if ($batch !== [] && !$this->applyBatch($batch, $payment->payment_uuid, $payment)) {
                throw new \UnexpectedValueException('Unmatched invoice lookup');
            }
        } catch (ConnectionException|RequestException|\UnexpectedValueException $exception) {
            $error = $exception instanceof RequestException ? 'http_'.$exception->response->status() : 'lookup_failed';
            Log::warning('NOWPayments reconciliation incomplete', ['payment_id' => $payment->id, 'reason' => $error]);
        }
        DB::transaction(function () use ($payment, $error) {
            $fresh = Payment::lockForUpdate()->find($payment->id);
            if (!$fresh) return;
            $metadata = $fresh->metadata ?? [];
            $metadata['nowpayments']['last_reconciled_at'] = now()->toDateTimeString();
            $metadata['nowpayments']['reconcile_error'] = $error;
            $recent = $fresh->status->isPending() && $fresh->created_at->isGt(now()->subMinutes(30))
                && isset($metadata['nowpayments']['payment_id']) && empty($metadata['nowpayments']['review_reason']);
            $delay = $recent ? ($error ? 60 : 15) : ($error ? 3600 : 300);
            $metadata['nowpayments']['next_check_at'] = now()->addSeconds($delay)->toDateTimeString();
            $fresh->update(['metadata' => $metadata]);
        });

        return $error === null;
    }

    public static function detailState(Payment $payment): string
    {
        if ($payment->status->isCompleted() && data_get($payment->metadata, 'nowpayments.state') === 'needs_review') {
            return 'credited_review';
        }
        if (! $payment->status->isPending()) return $payment->status->value;
        return match (data_get($payment->metadata, 'nowpayments.state')) {
            'needs_review' => 'needs_review',
            'processing' => 'processing',
            default => 'awaiting_payment',
        };
    }

    private function sameAmount(mixed $left, mixed $right): bool
    {
        $amount = NowPaymentsAmounts::amount($left);
        $other = NowPaymentsAmounts::amount($right);

        return $amount?->isPositive() && $other && $amount->isEqualTo($other);
    }
}
