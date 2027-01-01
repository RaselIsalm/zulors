<?php

namespace App\Livewire\Admin\User;

use App\Models\User;
use App\Events\Wallet\CardChanged;
use App\Enums\Wallet\TransactionDirection;
use App\Enums\Wallet\TransactionType;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use App\Services\Ad\AdRewardService;
use App\Services\Wallet\WalletPostingService;
use App\Support\Views\Flash;
use Livewire\Component;

class Wallet extends Component
{
    public User $userData;
    public string $walletBalance = '0';
    public string $operation = 'add';
    #[Locked]
    public string $adjustmentId;
    public string $adsRewardCredit = '0';
    public bool $adsRewardActive = false;
    #[Locked]
    public string $initialCredit;
    #[Locked]
    public bool $initialActive;
    #[Locked]
    public string $walletCurrency;

    public function mount(User $userData)
    {
        $this->userData = $userData;
        $this->adjustmentId = (string) Str::uuid();
        $this->walletCurrency = $userData->wallet->balance->getCurrency();

        $rewardAccount = $userData->adRewardAccounts()
            ->where('period_month', app(AdRewardService::class)->currentPeriod())
            ->first();

        $this->adsRewardCredit = (string) ((float) ($rewardAccount?->available_amount ?? 0));
        $this->initialCredit = $this->adsRewardCredit;
        $this->initialActive = $this->adsRewardActive = $rewardAccount?->status === 'active';
    }

    public function render()
    {
        $wallet = $this->userData->wallet()->firstOrFail();

        return view('livewire.admin.user.wallet', [
            'posted' => $wallet->balance->getAmount(),
            'available' => app(WalletPostingService::class)->availableCents($wallet) / 100,
        ]);
    }

    public function submitForm()
    {
        $admin = auth()->user();
        abort_unless($admin && ($admin->isAdmin() || $admin->isRoot()), 403);
        $this->validate([
            'operation' => ['required', 'in:add,subtract'],
            'walletBalance' => ['required', 'numeric', 'regex:/^\d+(?:\.\d{1,2})?$/D', 'min:0', 'max:'.(config('wallet.deposit.max_amount') ?? 1000000)],
            'adsRewardCredit' => ['required', 'numeric', 'min:0', 'max:1000000'],
            'adsRewardActive' => ['nullable', 'bool'],
        ], attributes: [
            'walletBalance' => __('admin/users.form.wallet_amount'),
            'adsRewardCredit' => __('admin/users.form.ads_reward_credit'),
        ]);

        $cents = (int) round((float) $this->walletBalance * 100);
        if ($cents > 0) {
            $direction = $this->operation === 'add' ? TransactionDirection::INCOMING : TransactionDirection::OUTGOING;
            try {
                $posted = app(WalletPostingService::class)->post(
                    $this->userData, $cents, $direction, TransactionType::ADJUSTMENT,
                    ['source' => ['name' => 'admin_adjustment'], 'actor_id' => $admin->id],
                    'admin-adjustment:'.$this->adjustmentId, $this->walletCurrency
                );
            } catch (ValidationException $error) {
                throw ValidationException::withMessages(['walletBalance' => $error->validator->errors()->first()]);
            }
            if ($posted instanceof \App\Services\Wallet\PendingWalletDebit) {
                return redirect()->route('admin.users.wallet', $this->userData->id)
                    ->with('flashMessage', (new Flash(content: __('virtual_cards.debit_pending')))->get());
            }
            CardChanged::notify($this->userData->id);
        }

        $adRewardService = app(AdRewardService::class);

        if ($this->userData->isVerified() && $adRewardService->isEnabled()) {
            if ((float) $this->adsRewardCredit !== (float) $this->initialCredit) {
                $adRewardService->setCurrentCredit($this->userData, (float) $this->adsRewardCredit);
            }
            if ($this->adsRewardActive !== $this->initialActive) {
                $adRewardService->setCurrentStatus($this->userData, (bool) $this->adsRewardActive);
            }
        }

        $newBalance = number_format(app(WalletPostingService::class)->availableCents($this->userData->wallet()->firstOrFail()) / 100, 2);
        return redirect()->with('flashMessage', (new Flash(content: __('admin/flash.user.wallet_balance_success', ['amount' => $newBalance])))->get())
            ->route('admin.users.wallet', $this->userData->id);
    }
}
