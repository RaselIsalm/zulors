<?php

namespace App\Services\Ad;

use App\Enums\Ad\AdStatus;
use App\Models\Ad;
use App\Notifications\Business\AdRenewalFundsLow;
use Illuminate\Support\Facades\DB;

class BangladeshAdRenewal
{
    public function __construct(private AdRewardService $funds, private BangladeshAdBudget $budget)
    {
    }

    public static function periodCents(Ad $ad): int
    {
        return BangladeshAdBudget::cents($ad->daily_budget) * (int) $ad->duration_days;
    }

    public function runDue(): void
    {
        if (!config('ads.bangladesh.renewal_enabled') || !config('ads.bangladesh.delivery_enabled')) return;

        $now = now();
        Ad::query()->where('billing_policy_version', BangladeshAdBudget::VERSION)
            ->excludeDraft()->where('renew_once', true)->whereNull('renewal_outcome')
            ->where('end_at', '>', $now)
            ->where(function ($query) use ($now) {
                $query->where('end_at', '<=', $now->copy()->addMinutes(5))
                    ->orWhere(fn ($warning) => $warning->whereNull('renewal_warned_at')
                        ->where('status', AdStatus::PUBLISHED)->approved()
                        ->where('end_at', '<=', $now->copy()->addDay()));
            })->select('id')->eachById(fn (Ad $ad) => $this->process($ad->id));
    }

    private function process(int $id): void
    {
        DB::transaction(function () use ($id) {
            $ad = Ad::query()->lockForUpdate()->find($id);
            $now = now();
            if (!$ad?->renew_once || $ad->status === AdStatus::DRAFT || $ad->renewal_outcome
                || !$ad->end_at || $ad->end_at->lte($now)) return;

            $required = self::periodCents($ad);
            $canRenew = $ad->status->isPublished() && $ad->approval->isApproved()
                && $ad->start_at && $ad->start_at->lte($now)
                && $ad->country_code === 'BD' && $required > 0
                && !empty($ad->funding_metadata['total_amount']) && empty($ad->funding_metadata['settled_at'])
                && collect($ad->placement_flags ?: ['sidebar'])->every(fn ($placement) => $ad->isSourceAvailableForPlacement($placement));

            if ($ad->end_at->gt($now->copy()->addMinutes(5))) {
                if (!$canRenew || $ad->renewal_warned_at || !$ad->user) return;

                $wallet = $ad->user->wallet;
                $available = $wallet?->currency === 'USD'
                    ? BangladeshAdBudget::cents($this->funds->getWalletSummary($ad->user)['campaign_balance']['raw']) : 0;
                if ($available < $required) {
                    $ad->user->notify(new AdRenewalFundsLow($ad));
                    $ad->update(['renewal_warned_at' => $now]);
                }
                return;
            }

            if (!$canRenew) {
                $ad->update(['renewal_outcome' => 'not_eligible']);
                return;
            }

            $allocation = $ad->user?->wallet
                ? $this->funds->allocateAdBudget($ad->user, $ad, $required / 100, $ad->price_per_view, cycle: 2, before: $ad->end_at)
                : ['success' => false];
            if (!$allocation['success']) {
                $outcome = match ($allocation['reason'] ?? null) {
                    'window_closed' => 'missed',
                    'unsupported_currency' => 'not_eligible',
                    default => 'insufficient_funds',
                };
                $ad->update(['renewal_outcome' => $outcome]);
                return;
            }

            $firstEnd = $ad->end_at;
            $metadata = $ad->funding_metadata;
            $metadata['renewal'] = [
                'reward_amount' => $allocation['reward_amount'],
                'cash_amount' => $allocation['cash_amount'],
                'total_amount' => $required / 100,
            ];
            $ad->update([
                'renewal_outcome' => 'reserved',
                'renewal_at' => $firstEnd,
                'end_at' => $this->budget->endAt($firstEnd, (int) $ad->duration_days)->setTimezone(date_default_timezone_get()),
                'total_budget' => (BangladeshAdBudget::cents($ad->total_budget) + $required) / 100,
                'funding_metadata' => $metadata,
            ]);
        }, 3);
    }

    public function disable(Ad $ad): void
    {
        DB::transaction(function () use ($ad) {
            $current = Ad::query()->lockForUpdate()->findOrFail($ad->id);
            if ($current->renew_once && !$current->renewal_outcome && !$current->end_at?->lte(now())) {
                $current->update(['renew_once' => false, 'renewal_outcome' => 'disabled']);
            }
        }, 3);
    }
}
