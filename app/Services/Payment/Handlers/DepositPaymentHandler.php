<?php

namespace App\Services\Payment\Handlers;

use Throwable;
use App\Jobs\Ad\NotifyCampaignFundsAvailable;
use Illuminate\Support\Facades\DB;
use App\Models\Payment;
use App\Enums\Payment\PaymentStatus;
use App\Enums\Wallet\TransactionType;
use App\Enums\Wallet\TransactionDirection;
use App\Models\Wallet;
use App\Services\Wallet\WalletPostingService;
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
			if (! in_array($payment->status, [
				PaymentStatus::PENDING,
				PaymentStatus::FAILED,
				PaymentStatus::EXPIRED,
				PaymentStatus::CANCELLED,
			], true)) return;

            if ($payment->payment_method === 'nowpayments') {
                $checkout = data_get($payment->metadata, 'nowpayments', []);
                $verified = $checkout['attempts'][$checkout['credited_id'] ?? ''] ?? [];
                if (($checkout['state'] ?? '') !== 'finished' || !($verified['eligible'] ?? false)
                    || ($verified['status'] ?? null) !== 'finished' || $payment->currency !== 'USD') {
                    throw new \UnexpectedValueException('A verified NOWPayments receipt is required.');
                }
            }
            $reviewed = null;
            if ($payment->payment_method === 'binance') {
                $reviewed = \App\Models\BinanceDeposit::where('payment_id', $payment->id)
                    ->where('state', 'credited')->whereNotNull('reviewed_by')->first();
                $receipt = $reviewed && DB::table('binance_deposit_receipts')
                    ->where('payment_id', $payment->id)->where('network', $reviewed->network)
                    ->where('kind', $reviewed->binance_reference ? 'internal' : 'bsc_tx')
                    ->where('transaction_hash', $reviewed->binance_reference ?: $reviewed->transaction_hash)->exists();
                if (! $receipt) throw new \UnexpectedValueException('Binance deposits require a verified receipt and ownership review.');
            }

			$user = $payment->user;
			$wallet = $user->wallet()->lockForUpdate()->firstOrFail();
            if ($reviewed && ($wallet->currency !== 'USD' || $payment->currency !== 'USD')) {
                throw new \UnexpectedValueException('Binance deposits require a USD wallet.');
            }
			if (data_get($payment->metadata, 'campaign_id') && strcasecmp($wallet->currency, $payment->currency) !== 0) {
				throw new \UnexpectedValueException('Campaign deposit currency does not match the wallet.');
			}
			app(WalletPostingService::class)->postLocked(
				$wallet,
                \Brick\Math\BigDecimal::of((string) $payment->amount)->multipliedBy(100)->toScale(0, \Brick\Math\RoundingMode::HalfUp)->toInt(),
				TransactionDirection::INCOMING,
				TransactionType::DEPOSIT,
				[
					'reference_id' => $payment->reference_id,
					'source' => ['name' => $payment->provider_name],
                    ...($payment->payment_method === 'nowpayments' ? [
                        'nowpayments_order_id' => $payment->payment_uuid, 'nowpayments_detail' => 'completed',
                    ] : []),
                    ...($reviewed?->binance_reference ? [
                        'binance_reference' => $reviewed->binance_reference,
                        'binance_paid_at' => $reviewed->binance_paid_at->timestamp,
                        'binance_order_id' => $payment->payment_uuid,
                    ] : []),
				],
				'deposit:'.$payment->id,
				$payment->currency,
			);
			$checkCampaigns = config('ads.campaign_fixed_view_enabled');
			$payment->update([
				'status' => PaymentStatus::COMPLETED,
				...($checkCampaigns ? ['metadata' => array_replace($payment->metadata ?? [], ['campaign_funds_check' => 'pending'])] : []),
			]);
			$this->settlePendingAdjustments($payment, $wallet);
			$payment->refresh();
			$checkCampaigns = $checkCampaigns && $payment->status->isCompleted();
			$notifyDepositSuccess = $payment->status->isCompleted();
			if (! $checkCampaigns && data_get($payment->metadata, 'campaign_funds_check') === 'pending') {
				$payment->update(['metadata' => array_replace($payment->metadata ?? [], ['campaign_funds_check' => 'done'])]);
			}
			DB::afterCommit(function () use ($user, $payment, $checkCampaigns, $notifyDepositSuccess) {
				try {
					if ($checkCampaigns) NotifyCampaignFundsAvailable::dispatch($payment->id);
					if ($notifyDepositSuccess) $user->notify(new DepositSuccessNotification());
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
			$this->applyRefund(
				(int) round((float) $this->paymentData->amount * 100),
				'provider-refund:'.$this->paymentData->payment_method.':'.$this->paymentData->reference_id,
				['reference_id' => $this->paymentData->reference_id],
			);
		} catch (Throwable $th) {
			payment_log($th->getMessage());
		}
	}

	public function applyRefund(int $amountCents, string $providerAdjustmentId, array $metadata = []): void
	{
		DB::transaction(function () use ($amountCents, $providerAdjustmentId, $metadata) {
			$payment = Payment::query()->lockForUpdate()->findOrFail($this->paymentData->id);
			if (in_array($payment->status, [PaymentStatus::PENDING, PaymentStatus::FAILED, PaymentStatus::EXPIRED], true)) {
				$this->recordDeferredAdjustment($payment, $amountCents, $providerAdjustmentId, 'refund', $metadata);
				return;
			}
			if (! in_array($payment->status, [
				PaymentStatus::COMPLETED,
				PaymentStatus::REFUNDED,
				PaymentStatus::CHARGEBACK,
				PaymentStatus::CHARGEBACK_REVERSED,
			], true)) return;
			if ($payment->status === PaymentStatus::REFUNDED
				&& ! DB::table('payment_adjustments')->where('payment_id', $payment->id)->where('kind', 'refund')->exists()) return;
			if ($amountCents < 1 || strcasecmp($payment->currency, (string) ($metadata['currency'] ?? $payment->currency)) !== 0) {
				throw new \UnexpectedValueException('Payment refund amount or currency is invalid.');
			}
			if (DB::table('payment_adjustments')->where('provider_adjustment_id', $providerAdjustmentId)->exists()) return;

			$wallet = Wallet::query()->where('user_id', $payment->user_id)->lockForUpdate()->firstOrFail();
			$collectibleCents = $this->collectibleAdjustmentCents($payment, $amountCents, $providerAdjustmentId);
			$recovery = app(WalletPostingService::class)->recoverPaymentAdjustment(
				$wallet,
				$collectibleCents,
				'provider-adjustment:'.$providerAdjustmentId,
				['payment_id' => $payment->id, 'reference_id' => $payment->reference_id],
			);
			DB::table('payment_adjustments')->insert([
				'payment_id' => $payment->id,
				'provider_adjustment_id' => $providerAdjustmentId,
				'kind' => 'refund',
				'amount_cents' => $amountCents,
				'currency' => strtoupper($payment->currency),
				'wallet_debited_cents' => $recovery['debited_cents'],
				'wallet_held_cents' => $recovery['held_cents'],
				'status' => 'completed',
				'metadata' => json_encode($metadata),
				'created_at' => now(),
				'updated_at' => now(),
			]);
			$refundedCents = (int) DB::table('payment_adjustments')->where('payment_id', $payment->id)
				->where('kind', 'refund')->where('status', 'completed')->sum('amount_cents');
			if ($refundedCents > (int) round((float) $payment->amount * 100)) {
				throw new \UnexpectedValueException('Cumulative provider refunds exceed the original deposit.');
			}
			if ($refundedCents >= (int) round((float) $payment->amount * 100)) {
				$payment->update(['status' => PaymentStatus::REFUNDED]);
			}
		}, 3);
	}

	public function openDispute(int $amountCents, string $disputeId, array $metadata = []): void
	{
		DB::transaction(function () use ($amountCents, $disputeId, $metadata) {
			$payment = Payment::query()->lockForUpdate()->findOrFail($this->paymentData->id);
			if (in_array($payment->status, [PaymentStatus::PENDING, PaymentStatus::FAILED, PaymentStatus::EXPIRED], true)) {
				$this->recordDeferredAdjustment($payment, $amountCents, 'stripe:dispute:'.$disputeId, 'dispute', $metadata);
				return;
			}
			if (! in_array($payment->status, [
				PaymentStatus::COMPLETED,
				PaymentStatus::REFUNDED,
				PaymentStatus::CHARGEBACK,
				PaymentStatus::CHARGEBACK_REVERSED,
			], true)) return;
			if ($amountCents < 1 || $amountCents > (int) round((float) $payment->amount * 100)
				|| strcasecmp($payment->currency, (string) ($metadata['currency'] ?? $payment->currency)) !== 0) {
				throw new \UnexpectedValueException('Payment dispute amount or currency is invalid.');
			}
			$providerId = 'stripe:dispute:'.$disputeId;
			if (DB::table('payment_adjustments')->where('provider_adjustment_id', $providerId)->exists()) return;

			$wallet = Wallet::query()->where('user_id', $payment->user_id)->lockForUpdate()->firstOrFail();
			$collectibleCents = $this->collectibleAdjustmentCents($payment, $amountCents, $providerId);
			$recovery = app(WalletPostingService::class)->recoverPaymentAdjustment(
				$wallet,
				$collectibleCents,
				'provider-adjustment:'.$providerId,
				['payment_id' => $payment->id, 'dispute_id' => $disputeId],
			);
			$wallet->payment_review_required = true;
			$wallet->save();
			DB::table('payment_adjustments')->insert([
				'payment_id' => $payment->id,
				'provider_adjustment_id' => $providerId,
				'kind' => 'dispute',
				'amount_cents' => $amountCents,
				'currency' => strtoupper($payment->currency),
				'wallet_debited_cents' => $recovery['debited_cents'],
				'wallet_held_cents' => $recovery['held_cents'],
				'status' => 'open',
				'metadata' => json_encode($metadata),
				'created_at' => now(),
				'updated_at' => now(),
			]);
			if ($payment->status !== PaymentStatus::REFUNDED) {
				$payment->update(['status' => PaymentStatus::CHARGEBACK]);
			}
		}, 3);
	}

	public function closeDispute(string $disputeId, bool $won): void
	{
		DB::transaction(function () use ($disputeId, $won) {
			$payment = Payment::query()->lockForUpdate()->findOrFail($this->paymentData->id);
			$adjustment = DB::table('payment_adjustments')->where('payment_id', $payment->id)
				->where('provider_adjustment_id', 'stripe:dispute:'.$disputeId)->lockForUpdate()->first();
			if ($adjustment && $adjustment->status === 'pending_payment') {
				$metadata = json_decode($adjustment->metadata ?: '{}', true) ?: [];
				$metadata['closed_status'] = $won ? 'won' : 'lost';
				DB::table('payment_adjustments')->where('id', $adjustment->id)->update([
					'metadata' => json_encode($metadata), 'updated_at' => now(),
				]);

				return;
			}
			if (! $adjustment || $adjustment->status !== 'open') return;

			$wallet = Wallet::query()->where('user_id', $payment->user_id)->lockForUpdate()->firstOrFail();
			if ($won) {
				app(WalletPostingService::class)->releasePaymentAdjustment(
					$wallet,
					(int) $adjustment->wallet_debited_cents,
					(int) $adjustment->wallet_held_cents,
					'provider-adjustment:stripe:dispute:'.$disputeId.':release',
					['payment_id' => $this->paymentData->id, 'dispute_id' => $disputeId],
				);
			}
			DB::table('payment_adjustments')->where('id', $adjustment->id)->update([
				'status' => $won ? 'won' : 'lost', 'updated_at' => now(),
			]);
			if ($won) {
				$this->reconcileRefundRecoveries($payment, $wallet);
			}
			$hasOpenDisputes = DB::table('payment_adjustments')->join('payments', 'payments.id', '=', 'payment_adjustments.payment_id')
				->where('payments.user_id', $wallet->user_id)->where('payment_adjustments.kind', 'dispute')
				->where('payment_adjustments.status', 'open')->exists();
			if (! $hasOpenDisputes) {
				$wallet->payment_review_required = false;
				$wallet->save();
			}
			if ($payment->status !== PaymentStatus::REFUNDED) {
				$hasUnresolvedDispute = DB::table('payment_adjustments')->where('payment_id', $payment->id)
					->where('kind', 'dispute')->whereIn('status', ['open', 'lost'])->exists();
				$payment->update([
					'status' => $hasUnresolvedDispute
						? PaymentStatus::CHARGEBACK
						: ($won ? PaymentStatus::CHARGEBACK_REVERSED : PaymentStatus::CHARGEBACK),
				]);
			}
		}, 3);
	}

	private function recordDeferredAdjustment(Payment $payment, int $amountCents, string $providerId, string $kind, array $metadata): void
	{
		if ($amountCents < 1 || DB::table('payment_adjustments')->where('provider_adjustment_id', $providerId)->exists()) return;
		if ($amountCents > (int) round((float) $payment->amount * 100)) {
			throw new \UnexpectedValueException('Payment adjustment exceeds the original deposit.');
		}
		if (strcasecmp($payment->currency, (string) ($metadata['currency'] ?? $payment->currency)) !== 0) {
			throw new \UnexpectedValueException('Payment adjustment currency does not match the deposit.');
		}

		DB::table('payment_adjustments')->insert([
			'payment_id' => $payment->id,
			'provider_adjustment_id' => $providerId,
			'kind' => $kind,
			'amount_cents' => $amountCents,
			'currency' => strtoupper($payment->currency),
			'wallet_debited_cents' => 0,
			'wallet_held_cents' => 0,
			'status' => 'pending_payment',
			'metadata' => json_encode($metadata),
			'created_at' => now(),
			'updated_at' => now(),
		]);
	}

	private function collectibleAdjustmentCents(Payment $payment, int $requestedCents, string $currentProviderId): int
	{
		$hasRecordedRefund = DB::table('payment_adjustments')->where('payment_id', $payment->id)
			->where('kind', 'refund')->exists();
		if ($payment->status === PaymentStatus::REFUNDED && ! $hasRecordedRefund) return 0;

		$alreadyCollectedCents = (int) DB::table('payment_adjustments')
			->where('payment_id', $payment->id)
			->where('provider_adjustment_id', '!=', $currentProviderId)
			->whereIn('status', ['completed', 'open', 'lost'])
			->sum(DB::raw('wallet_debited_cents + wallet_held_cents'));
		$paymentCents = (int) round((float) $payment->amount * 100);

		return min(max(0, $requestedCents), max(0, $paymentCents - $alreadyCollectedCents));
	}

	private function reconcileRefundRecoveries(Payment $payment, Wallet $wallet): void
	{
		$refunds = DB::table('payment_adjustments')->where('payment_id', $payment->id)
			->where('kind', 'refund')->where('status', 'completed')->orderBy('id')->lockForUpdate()->get();
		foreach ($refunds as $refund) {
			$currentCents = (int) $refund->wallet_debited_cents + (int) $refund->wallet_held_cents;
			$targetCents = $this->collectibleAdjustmentCents(
				$payment,
				(int) $refund->amount_cents,
				(string) $refund->provider_adjustment_id,
			);
			$additionalCents = max(0, $targetCents - $currentCents);
			if ($additionalCents < 1) continue;

			$recovery = app(WalletPostingService::class)->recoverPaymentAdjustment(
				$wallet,
				$additionalCents,
				'provider-adjustment:'.$refund->provider_adjustment_id.':recovery-'.$currentCents,
				['payment_id' => $payment->id, 'provider_adjustment_id' => $refund->provider_adjustment_id],
			);
			DB::table('payment_adjustments')->where('id', $refund->id)->update([
				'wallet_debited_cents' => $currentCents > 0
					? (int) $refund->wallet_debited_cents + $recovery['debited_cents']
					: $recovery['debited_cents'],
				'wallet_held_cents' => (int) $refund->wallet_held_cents + $recovery['held_cents'],
				'updated_at' => now(),
			]);
		}
	}

	private function settlePendingAdjustments(Payment $payment, Wallet $wallet): void
	{
		$adjustments = DB::table('payment_adjustments')->where('payment_id', $payment->id)
			->where('status', 'pending_payment')->orderBy('id')->lockForUpdate()->get();
		foreach ($adjustments as $adjustment) {
			$adjustmentMetadata = json_decode($adjustment->metadata ?: '{}', true) ?: [];
			if ($adjustment->kind === 'dispute' && data_get($adjustmentMetadata, 'closed_status') === 'won') {
				DB::table('payment_adjustments')->where('id', $adjustment->id)->update([
					'status' => 'won', 'updated_at' => now(),
				]);

				continue;
			}

			$recovery = app(WalletPostingService::class)->recoverPaymentAdjustment(
				$wallet,
				$this->collectibleAdjustmentCents(
					$payment,
					(int) $adjustment->amount_cents,
					(string) $adjustment->provider_adjustment_id,
				),
				'provider-adjustment:'.$adjustment->provider_adjustment_id,
				['payment_id' => $payment->id, 'provider_adjustment_id' => $adjustment->provider_adjustment_id],
			);
			$closedStatus = data_get($adjustmentMetadata, 'closed_status');
			if ($adjustment->kind === 'dispute' && $closedStatus !== 'lost') {
				$wallet->payment_review_required = true;
				$wallet->save();
			}
			DB::table('payment_adjustments')->where('id', $adjustment->id)->update([
				'wallet_debited_cents' => $recovery['debited_cents'],
				'wallet_held_cents' => $recovery['held_cents'],
				'status' => $adjustment->kind === 'dispute' ? ($closedStatus === 'lost' ? 'lost' : 'open') : 'completed',
				'updated_at' => now(),
			]);
		}

		$hasOpenDisputes = DB::table('payment_adjustments')->join('payments', 'payments.id', '=', 'payment_adjustments.payment_id')
			->where('payments.user_id', $wallet->user_id)->where('payment_adjustments.kind', 'dispute')
			->where('payment_adjustments.status', 'open')->exists();
		if ((bool) $wallet->payment_review_required !== $hasOpenDisputes) {
			$wallet->payment_review_required = $hasOpenDisputes;
			$wallet->save();
		}

		$refundedCents = (int) DB::table('payment_adjustments')->where('payment_id', $payment->id)
			->where('kind', 'refund')->where('status', 'completed')->sum('amount_cents');
		if ($refundedCents >= (int) round((float) $payment->amount * 100)) {
			$payment->update([
				'status' => PaymentStatus::REFUNDED,
				'metadata' => array_replace($payment->metadata ?? [], ['campaign_funds_check' => 'done']),
			]);
		} elseif (DB::table('payment_adjustments')->where('payment_id', $payment->id)
			->where('kind', 'dispute')->whereIn('status', ['open', 'lost'])->exists()) {
			$payment->update(['status' => PaymentStatus::CHARGEBACK]);
		} elseif (DB::table('payment_adjustments')->where('payment_id', $payment->id)
			->where('kind', 'dispute')->where('status', 'won')->exists()) {
			$payment->update(['status' => PaymentStatus::CHARGEBACK_REVERSED]);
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
