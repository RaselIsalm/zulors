<?php

namespace App\Jobs\Ad;

use App\Models\Payment;
use App\Notifications\Business\CampaignReviewDecision;
use App\Services\Ad\AdRewardService;
use App\Services\Ad\BangladeshAdBudget;
use App\Services\Ad\FixedViewCampaignBudget;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

class NotifyCampaignFundsAvailable implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $paymentId) {}

    public function handle(AdRewardService $funds): void
    {
        DB::transaction(function () use ($funds) {
            $payment = Payment::query()->lockForUpdate()->find($this->paymentId);
            if (! $payment?->status->isCompleted() || data_get($payment->metadata, 'campaign_funds_check') !== 'pending') return;

            $user = $payment->user;
            if ($user->wallet?->currency === 'USD') {
                $available = BangladeshAdBudget::cents($funds->getAvailableAdFunds($user));
                $user->advertising()->approved()->whereNull('archived_at')
                    ->where('billing_policy_version', FixedViewCampaignBudget::VERSION)
                    ->where('pause_reason', 'insufficient_funds')
                    ->where(fn ($query) => $query->whereNull('end_at')->orWhere('end_at', '>', now()))
                    ->eachById(function ($ad) use ($available, $user) {
                        $remaining = FixedViewCampaignBudget::remaining($ad);
                        if ($remaining > 0 && $available >= $remaining) {
                            $user->notify(new CampaignReviewDecision($ad, 'funds_available', null));
                        }
                    });
            }
            $payment->update(['metadata' => array_replace($payment->metadata ?? [], ['campaign_funds_check' => 'done'])]);
        }, 3);
    }
}
