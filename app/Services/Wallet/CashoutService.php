<?php

namespace App\Services\Wallet;

use App\Enums\Wallet\CashoutStatus;
use App\Models\Cashout;
use App\Models\User;
use App\Models\Wallet;
use App\Enums\Wallet\TransactionDirection;
use App\Enums\Wallet\TransactionType;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;
use InvalidArgumentException;

class CashoutService
{
    private User $userData;

    public function __construct(int|User $user)
    {
        $this->userData = ($user instanceof User) ? $user : User::activeById($user)->first();

        if (!$this->userData) {
            throw new InvalidArgumentException('User not found or is not active.');
        }

        return $this;
    }

    public function isPendingRequestExists(): bool
    {
        return $this->userData->cashouts()->pending()->exists();
    }

    public function createCashout(array $data): Cashout|PendingWalletDebit
    {
        return DB::transaction(function () use ($data) {
            $wallet = Wallet::query()->where('user_id', $this->userData->id)->lockForUpdate()->firstOrFail();
            if (isset($data['request_key']) && ! Str::isUuid((string) $data['request_key'])) {
                throw ValidationException::withMessages(['formData.amount' => 'Invalid withdrawal request.']);
            }
            if (! empty($data['request_key'])) {
                $existing = $this->userData->cashouts()->where('request_key', $data['request_key'])->first();
                if ($existing) {
                    if ((int) round((float) $existing->amount * 100) !== (int) round((float) $data['amount'] * 100)
                        || $existing->payment_method !== ($data['payment_method'] ?? null)
                        || $existing->credentials !== ($data['credentials'] ?? null)) {
                        throw ValidationException::withMessages(['formData.amount' => 'This withdrawal request was already used with different details.']);
                    }
                    return $existing;
                }
            }
            if ($this->userData->cashouts()->pending()->exists()) {
                throw ValidationException::withMessages([
                    'formData.amount' => __('business/wallet.validation.amount.pending_request'),
                ]);
            }

            $amountCents = (int) round((float) $data['amount'] * 100);
            $minimumCents = (int) round((float) config('wallet.withdraw.min_amount') * 100);
            $maximumCents = (int) round((float) config('wallet.withdraw.max_amount') * 100);
            $allowedMethods = array_values(array_filter(array_map('trim', (array) config('wallet.cashout.methods'))));
            if ($amountCents < max(1, $minimumCents) || $amountCents > $maximumCents) {
                throw ValidationException::withMessages([
                    'formData.amount' => __('business/wallet.validation.amount.insufficient_balance'),
                ]);
            }
            if (! in_array($data['payment_method'] ?? null, $allowedMethods, true)
                || mb_strlen(trim((string) ($data['credentials'] ?? ''))) < 10) {
                throw ValidationException::withMessages([
                    'formData.payment_method' => 'Choose a valid withdrawal method and provide its payment details.',
                ]);
            }
            $key = isset($data['request_key']) ? 'withdraw:'.$wallet->id.':'.$data['request_key'] : null;
            if (LinkedWalletDebits::stage($wallet, $amountCents, $key, 'cashout', $data)) {
                return new PendingWalletDebit($key);
            }

            if ($amountCents > app(WalletPostingService::class)->availableCents($wallet)) {
                throw ValidationException::withMessages([
                    'formData.amount' => __('business/wallet.validation.amount.insufficient_balance'),
                ]);
            }

            $data['request_code'] = (string) random_int($this->userData->id, $this->userData->id + 999999);
            $data['commission_percentage'] = config('wallet.commission.withdraw');
            $data['to_pay'] = calculate_commission($data['amount'], $data['commission_percentage']);
            $data['currency'] = $wallet->currency;
            $cashout = $this->userData->cashouts()->create($data);

            app(WalletPostingService::class)->postLocked(
                $wallet,
                $amountCents,
                TransactionDirection::OUTGOING,
                TransactionType::WITHDRAW,
                ['cashout_id' => $cashout->id],
                'cashout:'.$cashout->id,
            );

            return $cashout;
        }, 3);
    }

    public function returnAmountToWallet(int $cashoutId, float $amount): void
    {
        app(WalletPostingService::class)->post(
            $this->userData,
            (int) round($amount * 100),
            TransactionDirection::INCOMING,
            TransactionType::REFUND,
            ['cashout_id' => $cashoutId, 'source' => ['name' => 'cashout_reversal']],
            'cashout-reversal:'.$cashoutId,
        );
    }

    public function rejectCashout(int $cashoutId): void
    {
        $this->finishCashout($cashoutId, CashoutStatus::REJECTED, true);
    }

    public function markAsPaid(int $cashoutId, ?string $paymentReference = null): void
    {
        if (! filled($paymentReference)) {
            throw ValidationException::withMessages(['payment_reference' => 'A payment reference is required.']);
        }
        $this->finishCashout($cashoutId, CashoutStatus::PAID, false, $paymentReference);
    }

    public function deletePendingCashout(int $cashoutId): void
    {
        DB::transaction(function () use ($cashoutId) {
            $wallet = Wallet::query()->where('user_id', $this->userData->id)->lockForUpdate()->firstOrFail();
            $cashout = $this->userData->cashouts()->lockForUpdate()->findOrFail($cashoutId);
            if (! $cashout->status->isPending()) return;

            app(WalletPostingService::class)->postLocked(
                $wallet,
                (int) round((float) $cashout->amount * 100),
                TransactionDirection::INCOMING,
                TransactionType::REFUND,
                ['cashout_id' => $cashout->id, 'source' => ['name' => 'cashout_cancelled']],
                'cashout-reversal:'.$cashout->id,
            );
            $cashout->delete();
        }, 3);
    }

    private function finishCashout(int $cashoutId, CashoutStatus $status, bool $refund, ?string $paymentReference = null): void
    {
        DB::transaction(function () use ($cashoutId, $status, $refund, $paymentReference) {
            $wallet = Wallet::query()->where('user_id', $this->userData->id)->lockForUpdate()->firstOrFail();
            $cashout = $this->userData->cashouts()->lockForUpdate()->findOrFail($cashoutId);
            if (! $cashout->status->isPending()) return;

            $cashout->update([
                'status' => $status,
                'payment_reference' => $paymentReference ?: $cashout->payment_reference,
            ]);
            if (! $refund) return;

            app(WalletPostingService::class)->postLocked(
                $wallet,
                (int) round((float) $cashout->amount * 100),
                TransactionDirection::INCOMING,
                TransactionType::REFUND,
                ['cashout_id' => $cashout->id, 'source' => ['name' => 'cashout_rejected']],
                'cashout-reversal:'.$cashout->id,
            );
        }, 3);
    }
}
