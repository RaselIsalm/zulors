<?php

namespace App\Services\Wallet;

use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\URL;
use App\Enums\Payment\PaymentType;
use App\Enums\Payment\PaymentStatus;
use App\Services\Payment\DTO\PaymentIntent;
use App\Services\Payment\PaymentIntentService;
use App\Services\Payment\DTO\PaymentIntentResult;
use App\Models\Wallet;
use App\Enums\Wallet\TransactionDirection;
use App\Enums\Wallet\TransactionType;
use Illuminate\Support\Facades\DB;

class WalletService
{
	private User $userData;

	public function setUserData(User $userData)
	{
		$this->userData = $userData;

		return $this;
	}

	public function initiateDeposit(float $amount, array $providerData, ?int $campaignId = null): PaymentIntentResult
	{
        if ($providerData['driver'] === 'nowpayments') {
            return app(\App\Services\Payment\NowPayments\NowPaymentsCheckout::class)
                ->initiate($this->userData, $amount, $providerData['request_idempotency_key'] ?? null, $providerData['pay_currency'] ?? null);
        }

		$paymentIntentService = app(PaymentIntentService::class, ['driverName' => $providerData['driver']]);

		$currency = $providerData['currency'] ?? (config('app.default_currency') ?: 'USD');
        if (($providerData['driver'] ?? null) === 'binance') {
            \App\Services\Payment\Binance\BinanceDepositService::validateAmount((string) $amount);
            if (empty($providerData['status']) || ! \App\Services\Payment\Binance\BinanceDepositService::configured($providerData)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['provider' => __('binance.not_configured')]);
            }
            if ($currency !== 'USD' || $this->userData->wallet?->currency !== 'USD') {
                throw \Illuminate\Validation\ValidationException::withMessages(['provider' => __('binance.usd_wallet_required')]);
            }
        }
		$requestKey = $providerData['request_idempotency_key'] ?? null;
		if ($requestKey !== null && ($providerData['driver'] ?? null) !== 'stripe') {
			throw \Illuminate\Validation\ValidationException::withMessages([
				'Idempotency-Key' => 'Deposit idempotency is currently supported for Stripe checkout only.',
			]);
		}
		if ($requestKey !== null && (! preg_match('/^[A-Za-z0-9._:-]{1,128}$/', $requestKey))) {
			throw \Illuminate\Validation\ValidationException::withMessages([
				'Idempotency-Key' => 'The deposit idempotency key is invalid.',
			]);
		}

		$payment = DB::transaction(function () use ($amount, $currency, $campaignId, $providerData, $requestKey) {
			User::query()->whereKey($this->userData->id)->lockForUpdate()->firstOrFail();
			$existing = $requestKey === null ? null : $this->userData->payments()
				->where('request_idempotency_key', $requestKey)->lockForUpdate()->first();
			if ($existing) {
				$sameRequest = (int) round((float) $existing->amount * 100) === (int) round($amount * 100)
					&& strcasecmp($existing->currency, $currency) === 0
					&& $existing->payment_method === $providerData['driver']
					&& (int) data_get($existing->metadata, 'campaign_id', 0) === (int) ($campaignId ?? 0);
				if (! $sameRequest) {
					throw \Illuminate\Validation\ValidationException::withMessages([
						'Idempotency-Key' => 'This deposit key was already used with different deposit details.',
					]);
				}

				return $existing;
			}

			return $this->userData->payments()->create([
				'payment_uuid' => (string) Str::uuid(),
				'request_idempotency_key' => $requestKey,
				'reference_id' => null,
				'payment_type' => PaymentType::DEPOSIT,
				'payment_method' => $providerData['driver'],
				'status' => PaymentStatus::PENDING,
				'amount' => $amount,
				'currency' => $currency,
				'metadata' => $campaignId === null ? [] : ['campaign_id' => $campaignId],
			]);
		}, 3);

		if (in_array($payment->status, [
			PaymentStatus::COMPLETED,
			PaymentStatus::REFUNDED,
			PaymentStatus::CHARGEBACK,
			PaymentStatus::CHARGEBACK_REVERSED,
		], true)) {
			return new PaymentIntentResult($payment->reference_id, true, data: ['status' => $payment->status->value]);
		}

		if ($requestKey !== null && $payment->reference_id) {
			$session = app(\App\Services\Payment\StripeCheckoutPayment::class)->retrieve($payment->reference_id);
			if ($session->payment_status === 'paid') {
				app(\App\Services\Payment\StripeCheckoutPayment::class)->confirm($session);
				return new PaymentIntentResult($payment->reference_id, true, data: ['status' => $payment->fresh()->status->value]);
			}
			if ($session->status === 'open' && filled($session->url)) {
				if ($payment->status !== PaymentStatus::PENDING) {
					$payment->update(['status' => PaymentStatus::PENDING]);
				}

				return new PaymentIntentResult($payment->reference_id, true, $session->url);
			}
			if ($session->status === 'complete' && $session->payment_status !== 'paid') {
				if ($payment->status !== PaymentStatus::PENDING) {
					$payment->update(['status' => PaymentStatus::PENDING]);
				}

				return new PaymentIntentResult($payment->reference_id, true, data: ['status' => PaymentStatus::PENDING->value]);
			}

			if (in_array($payment->status, [PaymentStatus::PENDING, PaymentStatus::FAILED], true)) {
				$payment->update(['status' => PaymentStatus::EXPIRED]);
			}

			return new PaymentIntentResult($payment->reference_id, false, message: 'This deposit checkout is no longer available. Start a new deposit attempt.');
		}

		$payment->update(['status' => PaymentStatus::PENDING]);
		$paymentUuid = $payment->payment_uuid;

		$paymentIntentDTO = new PaymentIntent(
			title: __('payment.intents.deposit.title'),
			description: __('payment.intents.deposit.description', ['app_name' => config('app.name')]),
			amount: $amount,
			currency: $currency,
			returnUrl: route($providerData['redirect_route']),
			cancelUrl: $campaignId === null
                ? route($providerData['cancel_route'])
				: URL::signedRoute($providerData['cancel_route'], ['campaign' => $campaignId]),
			metadata: ['payment_uuid' => $paymentUuid, 'idempotency_key' => $paymentUuid],
		);

		$paymentIntentResult = $paymentIntentService->initiate($paymentIntentDTO);

		$payment->update($paymentIntentResult->success && $paymentIntentResult->referenceId
			? ['reference_id' => $paymentIntentResult->referenceId]
			: ['status' => PaymentStatus::FAILED]);

		return $paymentIntentResult;
	}

	public function addWalletBalance(float $amount)
	{
		$this->changeWalletBalance($amount, true);

		return $this;
	}

    public function setWalletBalance(float $amount)
    {
        DB::transaction(function () use ($amount) {
            $wallet = Wallet::query()->where('user_id', $this->userData->id)->lockForUpdate()->firstOrFail();
            $currentCents = (int) round((float) $wallet->balance->getAmount() * 100);
            $targetCents = (int) round($amount * 100);
            if ($currentCents === $targetCents) return;

            app(WalletPostingService::class)->postLocked(
                $wallet,
                abs($targetCents - $currentCents),
                $targetCents > $currentCents ? TransactionDirection::INCOMING : TransactionDirection::OUTGOING,
                TransactionType::ADJUSTMENT,
                ['source' => ['name' => 'admin_adjustment'], 'actor_id' => auth()->id()],
                'admin-adjustment:'.(string) Str::uuid(),
            );
        }, 3);

        return $this;
    }

	public function subtractWalletBalance(float $amount)
	{
		$this->changeWalletBalance($amount, false);

		return $this;
	}

	private function changeWalletBalance(float $amount, bool $incoming): void
	{
		$amountCents = (int) round($amount * 100);
		app(WalletPostingService::class)->post(
			$this->userData,
			$amountCents,
			$incoming ? TransactionDirection::INCOMING : TransactionDirection::OUTGOING,
			TransactionType::ADJUSTMENT,
			['source' => ['name' => 'wallet_service_adjustment']],
			'wallet-service-adjustment:'.(string) Str::uuid(),
		);
	}
}
