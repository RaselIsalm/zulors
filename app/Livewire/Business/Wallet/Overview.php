<?php

namespace App\Livewire\Business\Wallet;

use App\Services\Ad\AdRewardService;
use Livewire\Component;

class Overview extends Component
{
    public function render()
    {
        $user = me();
        $rewardService = app(AdRewardService::class);

        return view('livewire.business.wallet.overview', [
            'walletData' => $user->wallet,
            'walletSummary' => $rewardService->getWalletSummary($user),
            'fixedCampaignTotals' => $rewardService->getFixedCampaignTotals($user),
            'rewardProgress' => $rewardService->getRewardProgress($user),
        ]);
    }
}
