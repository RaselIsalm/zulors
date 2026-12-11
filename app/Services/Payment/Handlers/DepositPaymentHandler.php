<?php

namespace App\Services\Payment\Handlers;

use Throwable;
use App\Jobs\Ad\NotifyCampaignFundsAvailable;
use Illuminate\Support\Facades\DB;
use App\Models\Payment;
use App\Enums\Payment\PaymentStatus;
use App\Enums\Wallet\TransactionType;
use App\Services\Wallet\WalletService;
use App\Enums\Wallet\TransactionStatus;
use App\Enums\Wallet\TransactionDirection;
use App\Services\Payment\Interfaces\PaymentHandlerInterface;
use App\Notifications\System\Deposit\DepositSuccessNotification;

class DepositPaymentHandler implements PaymentHandlerInterface
{
	private Payment $paymentData;

	public function __construct(Payment $paymentData)
	{
		$this->paymentData = $paymentData;
	}

	public function handleSuccess(): void
	{
		DB::transaction(function () {
			$payment = Payment::query()->lockForUpdate()->findOrFail($this->paymentData->id);
			if (! $payment->status->isPending()) return;

			$user = $payment->user;
			$wallet = $user->wallet()->lockForUpdate()->firstOrFail();
			if (data_get($payment->metadata, 'campaign_id') && strcasecmp($wallet->currency, $payment->currency) !== 0) {
				throw new \UnexpectedValueException('Campaign deposit currency does not match the wallet.');
			}
			$user->setRelation('wallet', $wallet);
			app(WalletService::class)->setUserData($user)->addWalletBalance($payment->amount)->addWalletTransaction([
				'amount' => $payment->amount,
				'transaction_type' => TransactionType::DEPOSIT,
				'status' => TransactionStatus::COMPLETED,
				'direction' => TransactionDirection::INCOMING,
				'currency' => $payment->currency,
				'metadata' => [
					'reference_id' => $payment->reference_id,
					'source' => ['name' => $payment->provider_name],
				],
			]);
			$checkCampaigns = config('ads.campaign_fixed_view_enabled');
			$payment->update([
				'status' => PaymentStatus::COMPLETED,
				...($checkCampaigns ? ['metadata' => array_replace($payment->metadata ?? [], ['campaign_funds_check' => 'pending'])] : []),
			]);
			DB::afterCommit(function () use ($user, $payment, $checkCampaigns) {
				try {
					if ($checkCampaigns) NotifyCampaignFundsAvailable::dispatch($payment->id);
					$user->notify(new DepositSuccessNotification());
				} catch (Throwable $error) {
					report($error);
				}
			});
		}, 3);
		$this->paymentData->refresh();
	}

	public function handleFailure(): void
	{
		if (Payment::whereKey($this->paymentData->id)->where('status', PaymentStatus::PENDING)
			->update(['status' => PaymentStatus::FAILED])) {
			$this->paymentData->status = PaymentStatus::FAILED;
			payment_log('Payment with id ' . $this->paymentData->id . ' failed');
		}
	}

	public function handleRefund(): void
	{
		try {
			if ($this->paymentData->status->isCompleted()) {	
				$walletService = app(WalletService::class);
				$walletService->setUserData($this->paymentData->user)
					->subtractWalletBalance($this->paymentData->amount)
					->addWalletTransaction([
						'amount' => $this->paymentData->amount,
						'transaction_type' => TransactionType::REFUND,
						'status' => TransactionStatus::COMPLETED,
						'direction' => TransactionDirection::OUTGOING,
						'currency' => $this->paymentData->currency,
						'metadata' => [
							'reference_id' => $this->paymentData->reference_id,
							'source' => ['name' => $this->paymentData->provider_name]
						]
					]);
			}

			// TODO: Notify user about refund
		} catch (Throwable $th) {
			payment_log($th->getMessage());
		}
	}

	public function handleExpiration(): void
	{
		if (Payment::whereKey($this->paymentData->id)->where('status', PaymentStatus::PENDING)
			->update(['status' => PaymentStatus::EXPIRED])) {
			$this->paymentData->status = PaymentStatus::EXPIRED;
			payment_log('Payment with id ' . $this->paymentData->id . ' expired');
		}
	}
}
