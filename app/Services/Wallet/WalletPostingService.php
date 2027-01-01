<?php

namespace App\Services\Wallet;

use App\Enums\Wallet\TransactionDirection;
use App\Enums\Wallet\TransactionStatus;
use App\Enums\Wallet\TransactionType;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class WalletPostingService
{
    public function post(
        User $user,
        int $amountCents,
        TransactionDirection $direction,
        TransactionType $type,
        array $metadata = [],
        ?string $idempotencyKey = null,
        ?string $currency = null,
        float $commission = 0,
    ): WalletTransaction|PendingWalletDebit {
        return DB::transaction(function () use (
            $user, $amountCents, $direction, $type, $metadata, $idempotencyKey, $currency, $commission
        ) {
            $wallet = Wallet::query()->where('user_id', $user->id)->lockForUpdate()->firstOrFail();

            if ($direction->isOutgoing() && $type === TransactionType::ADJUSTMENT
                && ($currency === null || strcasecmp($wallet->currency, $currency) === 0)
                && (!$idempotencyKey || ! WalletTransaction::where('idempotency_key', $idempotencyKey)->exists())
                && LinkedWalletDebits::stage($wallet, $amountCents, $idempotencyKey, 'adjustment',
                    compact('metadata', 'currency', 'commission'))) {
                return new PendingWalletDebit($idempotencyKey);
            }

            return $this->postLocked(
                $wallet,
                $amountCents,
                $direction,
                $type,
                $metadata,
                $idempotencyKey,
                $currency,
                $commission,
            );
        }, 3);
    }

    public function postLocked(
        Wallet $wallet,
        int $amountCents,
        TransactionDirection $direction,
        TransactionType $type,
        array $metadata = [],
        ?string $idempotencyKey = null,
        ?string $currency = null,
        float $commission = 0,
        bool $allowIssuerSettlementOverdraft = false,
    ): WalletTransaction {
        if ($amountCents < 1) {
            throw new \InvalidArgumentException('Wallet postings must use a positive amount.');
        }

        if ($idempotencyKey !== null && strlen($idempotencyKey) > 160) {
            throw new \InvalidArgumentException('Wallet posting idempotency keys may not exceed 160 characters.');
        }

        $currency ??= $wallet->currency;
        if (strcasecmp($wallet->currency, $currency) !== 0) {
            throw new \UnexpectedValueException('Wallet transaction currency does not match the wallet.');
        }

        if ($idempotencyKey && ($existing = WalletTransaction::query()
            ->where('idempotency_key', $idempotencyKey)->first())) {
            $samePosting = (int) $existing->wallet_id === (int) $wallet->id
                && (int) round((float) $existing->amount * 100) === $amountCents
                && $existing->direction === $direction
                && $existing->transaction_type === $type
                && strcasecmp((string) $existing->currency, $currency) === 0
                && (float) $existing->commission === $commission;
            if (! $samePosting) {
                throw new \UnexpectedValueException('Wallet posting idempotency key was reused with different posting details.');
            }

            return $existing;
        }

        $currentCents = (int) round((float) $wallet->balance->getAmount() * 100);
        $heldCents = (int) $wallet->payment_hold_cents;
        $issuerDebtCents = (int) $wallet->virtual_card_debt_cents;
        if ($direction->isOutgoing() && $wallet->payment_review_required && $type !== TransactionType::REFUND) {
            throw ValidationException::withMessages([
                'formData.amount' => __('business/wallet.validation.amount.insufficient_balance'),
            ]);
        }
        $debtRecoveredCents = $direction->isIncoming() ? min($amountCents, $issuerDebtCents) : 0;
        $holdRecoveredCents = $direction->isIncoming() ? min($amountCents - $debtRecoveredCents, $heldCents) : 0;
        $walletDelta = $direction->isIncoming() ? $amountCents - $debtRecoveredCents - $holdRecoveredCents : -$amountCents;
        $shortfallCents = $direction->isOutgoing() && $allowIssuerSettlementOverdraft ? max(0, -($currentCents + $walletDelta)) : 0;
        $nextCents = $currentCents + $walletDelta + $shortfallCents;
        if ($direction->isOutgoing() && ! $allowIssuerSettlementOverdraft
            && ($nextCents < 0 || $nextCents < $heldCents + (int) $wallet->virtual_card_reserved_cents)) {
            throw ValidationException::withMessages([
                'formData.amount' => __('business/wallet.validation.amount.insufficient_balance'),
            ]);
        }

        // Unstaged debits must never bypass the issuer check through a lower-level caller.
        $isOrderFee = $type === TransactionType::PAYMENT && data_get($metadata, 'reason') === 'virtual_card_order'
            && $idempotencyKey === 'virtual-card:fee:'.($metadata['card_id'] ?? '');
        if ($direction->isOutgoing() && !$allowIssuerSettlementOverdraft && !$isOrderFee
            && LinkedWalletDebits::cards($wallet)->exists()
            && !DB::table('linked_wallet_debits')->where('wallet_id', $wallet->id)
                ->where('status', 'posting')->where('amount_cents', $amountCents)->exists()) {
            throw ValidationException::withMessages(['amount' => __('virtual_cards.debit_busy')]);
        }

        $wallet->balance = $nextCents / 100;
        $wallet->payment_hold_cents = $heldCents - $holdRecoveredCents;
        $wallet->virtual_card_debt_cents = $issuerDebtCents + $shortfallCents - $debtRecoveredCents;
        $wallet->save();

        if ($holdRecoveredCents > 0) {
            $metadata['payment_hold_recovered_cents'] = $holdRecoveredCents;
        }
        if ($shortfallCents > 0) $metadata['virtual_card_debt_added_cents'] = $shortfallCents;
        if ($debtRecoveredCents > 0) $metadata['virtual_card_debt_recovered_cents'] = $debtRecoveredCents;

        $transaction = $wallet->transactions()->create([
            'amount' => $amountCents / 100,
            'transaction_type' => $type,
            'status' => TransactionStatus::COMPLETED,
            'direction' => $direction,
            'currency' => $currency,
            'commission' => $commission,
            'metadata' => $metadata,
            'idempotency_key' => $idempotencyKey,
        ]);

        if ($holdRecoveredCents > 0) {
            $wallet->transactions()->create([
                'amount' => $holdRecoveredCents / 100,
                'transaction_type' => TransactionType::ADJUSTMENT,
                'status' => TransactionStatus::COMPLETED,
                'direction' => TransactionDirection::OUTGOING,
                'currency' => $currency,
                'metadata' => ['reason' => 'payment_adjustment_recovery'],
                'idempotency_key' => $idempotencyKey ? $idempotencyKey.':hold-recovery' : null,
            ]);
        }
        if ($shortfallCents > 0) {
            $wallet->transactions()->create([
                'amount' => $shortfallCents / 100, 'transaction_type' => TransactionType::ADJUSTMENT,
                'status' => TransactionStatus::COMPLETED, 'direction' => TransactionDirection::INCOMING,
                'currency' => $currency, 'metadata' => ['reason' => 'virtual_card_issuer_debt'],
                'idempotency_key' => $idempotencyKey ? $idempotencyKey.':issuer-debt' : null,
            ]);
        }
        if ($debtRecoveredCents > 0) {
            $wallet->transactions()->create([
                'amount' => $debtRecoveredCents / 100, 'transaction_type' => TransactionType::ADJUSTMENT,
                'status' => TransactionStatus::COMPLETED, 'direction' => TransactionDirection::OUTGOING,
                'currency' => $currency, 'metadata' => ['reason' => 'virtual_card_debt_recovery'],
                'idempotency_key' => $idempotencyKey ? $idempotencyKey.':issuer-debt-recovery' : null,
            ]);
        }

        LinkedWalletDebits::resync($wallet);

        return $transaction;
    }

    /** @return array{debited_cents:int, held_cents:int} */
    public function recoverPaymentAdjustment(
        Wallet $wallet,
        int $amountCents,
        string $key,
        array $metadata = [],
    ): array {
        if ($amountCents < 1) return ['debited_cents' => 0, 'held_cents' => 0];

        $balanceCents = (int) round((float) $wallet->balance->getAmount() * 100);
        // A forced payment reversal belongs to the provider even when a card can still spend.
        // Keep the recovery on hold and let the issuer reconcile the new spendable amount.
        $availableCents = LinkedWalletDebits::cards($wallet)->exists() ? 0 : max(0, $balanceCents - (int) $wallet->payment_hold_cents
            - (int) $wallet->virtual_card_reserved_cents - (int) $wallet->virtual_card_debt_cents);
        $debitedCents = min($amountCents, $availableCents);
        $heldCents = $amountCents - $debitedCents;

        if ($debitedCents > 0) {
            $this->postLocked(
                $wallet,
                $debitedCents,
                TransactionDirection::OUTGOING,
                TransactionType::REFUND,
                $metadata + ['reason' => 'provider_adjustment_recovery'],
                $key.':debit',
            );
        }

        if ($heldCents > 0) {
            $wallet->payment_hold_cents = (int) $wallet->payment_hold_cents + $heldCents;
            $wallet->save();
            LinkedWalletDebits::resync($wallet);
        }

        return ['debited_cents' => $debitedCents, 'held_cents' => $heldCents];
    }

    public function releasePaymentAdjustment(
        Wallet $wallet,
        int $debitedCents,
        int $heldCents,
        string $key,
        array $metadata = [],
    ): void {
        if ($heldCents > 0) {
            $wallet->payment_hold_cents = max(0, (int) $wallet->payment_hold_cents - $heldCents);
            $wallet->save();
            LinkedWalletDebits::resync($wallet);
        }

        if ($debitedCents > 0) {
            $this->postLocked(
                $wallet,
                $debitedCents,
                TransactionDirection::INCOMING,
                TransactionType::REFUND,
                $metadata + ['reason' => 'dispute_won_reversal'],
                $key.':credit',
            );
        }
    }

    public function availableCents(Wallet $wallet): int
    {
        if ($wallet->payment_review_required) return 0;

        return max(0, (int) round((float) $wallet->balance->getAmount() * 100) - (int) $wallet->payment_hold_cents
            - (int) $wallet->virtual_card_reserved_cents - (int) $wallet->virtual_card_debt_cents);
    }

    public function transfer(
        User $sender,
        Wallet $recipientWallet,
        int $amountCents,
        float $commissionPercentage,
        ?string $requestKey = null,
        ?string $message = null,
    ): int|PendingWalletDebit|null {
        $requestKey ??= (string) Str::uuid();
        $requestKey = trim($requestKey);
        if ($requestKey === '' || strlen($requestKey) > 128) {
            throw ValidationException::withMessages(['Idempotency-Key' => 'The transfer idempotency key is invalid.']);
        }
        $keyPrefix = 'transfer:'.$sender->id.':'.hash('sha256', $requestKey);
        $recipientCents = (int) round($amountCents - ($amountCents * $commissionPercentage / 100));
        if ($amountCents < 1 || $commissionPercentage < 0 || $commissionPercentage > 100 || $recipientCents < 1) {
            throw ValidationException::withMessages(['amount' => __('wallet.validation.transfer.amount.can_afford')]);
        }

        return DB::transaction(function () use ($sender, $recipientWallet, $amountCents, $recipientCents, $commissionPercentage, $keyPrefix, $message, $requestKey) {
            $walletIds = [$recipientWallet->id, Wallet::query()->where('user_id', $sender->id)->value('id')];
            sort($walletIds);
            $locked = Wallet::query()->whereIn('id', $walletIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $senderWallet = $locked->first(fn (Wallet $wallet) => (int) $wallet->user_id === (int) $sender->id);
            $receiverWallet = $locked->get($recipientWallet->id);

            if (! $senderWallet || ! $receiverWallet || $senderWallet->id === $receiverWallet->id) {
                throw new \UnexpectedValueException('Wallet transfer endpoints are invalid.');
            }

            $existingOut = WalletTransaction::query()->where('idempotency_key', $keyPrefix.':out')->first();
            $existingIn = WalletTransaction::query()->where('idempotency_key', $keyPrefix.':in')->first();
            if ($existingOut || $existingIn) {
                if (! $existingOut || ! $existingIn) {
                    throw new \UnexpectedValueException('Wallet transfer idempotency records are incomplete.');
                }
                $matches = (int) data_get($existingOut->metadata, 'request.amount_cents') === $amountCents
                    && (int) data_get($existingOut->metadata, 'request.recipient_wallet_id') === (int) $receiverWallet->id
                    && (int) data_get($existingOut->metadata, 'request.recipient_cents') === $recipientCents;
                if (! $matches) {
                    throw ValidationException::withMessages([
                        'Idempotency-Key' => 'This transfer key was already used with different transfer details.',
                    ]);
                }

                return null;
            }

            $currency = $senderWallet->currency;
            if (strcasecmp($currency, $receiverWallet->currency) !== 0) {
                throw new \UnexpectedValueException('Wallet transfer currencies do not match.');
            }

            if (LinkedWalletDebits::stage($senderWallet, $amountCents, $keyPrefix.':out', 'transfer', [
                'recipient' => $receiverWallet->id, 'owner' => $receiverWallet->user_id,
                'commissionPercentage' => $commissionPercentage, 'requestKey' => $requestKey, 'message' => $message,
            ])) {
                return new PendingWalletDebit($keyPrefix.':out');
            }

            $this->postLocked($senderWallet, $amountCents, TransactionDirection::OUTGOING, TransactionType::TRANSFER, [
                'wallet_number' => $receiverWallet->wallet_number,
                'source' => ['name' => $receiverWallet->user?->name],
                'request' => [
                    'amount_cents' => $amountCents,
                    'recipient_wallet_id' => $receiverWallet->id,
                    'recipient_cents' => $recipientCents,
                ],
            ], $keyPrefix.':out', $currency, $commissionPercentage);

            $this->postLocked($receiverWallet, $recipientCents, TransactionDirection::INCOMING, TransactionType::TRANSFER, [
                'wallet_number' => $senderWallet->wallet_number,
                'source' => ['name' => $sender->name],
                'message' => $message,
            ], $keyPrefix.':in', $currency, $commissionPercentage);

            return $recipientCents;
        }, 3);
    }
}
