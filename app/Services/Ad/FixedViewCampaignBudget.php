<?php

namespace App\Services\Ad;

use App\Enums\Ad\AdStatus;
use App\Enums\Ad\CampaignStatus;
use App\Models\Ad;
use App\Models\Wallet;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

final class FixedViewCampaignBudget
{
    public const VERSION = 'fixed-view-v1';
    public const CLICK_VERSION = 'fixed-click-v1';
    public const HYBRID_VERSION = 'fixed-hybrid-v1';
    public const VERSIONS = [self::VERSION, self::CLICK_VERSION, self::HYBRID_VERSION];

    public static function applies(Ad $ad): bool
    {
        return in_array($ad->billing_policy_version, self::VERSIONS, true);
    }

    public static function usesPartialFunding(Ad $ad): bool
    {
        return self::applies($ad) && (config('ads.campaign_partial_funding')
            || data_get($ad->funding_metadata, 'partial_funding', false));
    }

    public static function reserved(Ad $ad): int
    {
        if (filled(data_get($ad->funding_metadata, 'settled_at'))) return 0;

        return max(0, BangladeshAdBudget::cents(data_get($ad->funding_metadata, 'total_amount'))
            - BangladeshAdBudget::cents($ad->spent_budget));
    }

    public static function canResume(Ad $ad): bool
    {
        return self::applies($ad)
            && $ad->approval?->isApproved()
            && $ad->status?->isPaused()
            && ! $ad->archived_at
            && $ad->pause_reason !== 'admin_pause'
            && ! $ad->end_at?->lte(now())
            && self::rateCents($ad) > 0
            && self::remaining($ad) >= self::rateCents($ad);
    }

    public static function availableWalletFunds(User $user): int
    {
        $wallet = Wallet::query()->where('user_id', $user->id)->first();

        return $wallet?->currency === 'USD'
            ? BangladeshAdBudget::cents(app(AdRewardService::class)->getAvailableAdFunds($user))
            : 0;
    }

    public static function fundingShortfall(Ad $ad, User $user, ?int $requiredCents = null): int
    {
        $requiredCents ??= self::usesPartialFunding($ad) ? self::rateCents($ad) : self::remaining($ad);

        $usableReserve = $ad->pause_reason === 'reward_unavailable' && self::usesPartialFunding($ad)
            ? 0 : self::reserved($ad);

        return max(0, $requiredCents - $usableReserve - self::availableWalletFunds($user));
    }

    public static function deliveryRateCents(Ad $ad): int
    {
        return self::usesPartialFunding($ad) ? self::rateCents($ad) : self::minimumRateCents($ad);
    }

    public static function billsClicks(Ad $ad): bool
    {
        return in_array($ad->billing_policy_version, [self::CLICK_VERSION, self::HYBRID_VERSION], true);
    }

    public static function billsViews(Ad $ad): bool
    {
        return in_array($ad->billing_policy_version, [self::VERSION, self::HYBRID_VERSION], true);
    }

    public static function isHybrid(Ad $ad): bool
    {
        return $ad->billing_policy_version === self::HYBRID_VERSION;
    }

    public static function rateCents(Ad $ad, ?string $event = null): int
    {
        $event ??= self::billsViews($ad) ? 'view' : 'click';

        return match ($event) {
            'view' => self::billsViews($ad) ? BangladeshAdBudget::cents($ad->price_per_view) : 0,
            'click' => self::billsClicks($ad) ? BangladeshAdBudget::cents($ad->price_per_click) : 0,
            default => 0,
        };
    }

    public static function minimumRateCents(Ad $ad): int
    {
        return min(array_filter([
            self::rateCents($ad, 'view'),
            self::rateCents($ad, 'click'),
        ], fn (int $rate) => $rate > 0) ?: [0]);
    }

    public static function remaining(Ad $ad): int
    {
        return max(0, BangladeshAdBudget::cents($ad->total_budget) - BangladeshAdBudget::cents($ad->spent_budget));
    }

    public function dailySpend(iterable $campaigns, CarbonInterface $at): array
    {
        $groups = collect($campaigns)->groupBy(fn (Ad $ad) => $this->day($ad, $at));
        $spend = [];
        foreach ($groups as $day => $group) {
            $spend += DB::table('ad_daily_spend')->where('day', $day)
                ->whereIn('ad_id', $group->pluck('id'))->pluck('spent_cents', 'ad_id')->all();
        }

        return $spend;
    }

    public function blockReason(Ad $ad, int $spentToday, CarbonInterface $at, ?string $event = null, ?bool $walletUnderReview = null): ?string
    {
        $rate = self::rateCents($ad, $event);
        $remaining = self::remaining($ad);
        $walletUnderReview ??= Wallet::query()->where('user_id', $ad->user_id)
            ->where(function ($query): void {
                $query->where('payment_review_required', true)->orWhere('payment_hold_cents', '>', 0);
            })->exists();

        return match (true) {
            ! config('ads.campaign_fixed_view_enabled') => 'billing_disabled',
            $walletUnderReview => 'payment_review',
            $rate < 1 || $rate > $remaining => 'budget_exhausted',
            $rate > self::reserved($ad) => 'insufficient_funds',
            ! CampaignDeliverySchedule::allows($ad, $at) => 'outside_delivery_hours',
            $spentToday + $rate > BangladeshAdBudget::cents($ad->daily_budget) => 'daily_limit_reached',
            default => null,
        };
    }

    public function pacingScore(Ad $ad, int $spentToday, CarbonInterface $at): float
    {
        $local = $at->copy()->setTimezone(CampaignDeliverySchedule::zone($ad));
        $start = $local->copy()->startOfDay();
        $end = $start->copy()->addDay();
        if ($from = $ad->delivery_schedule['from'] ?? null) $start->setTimeFromTimeString($from);
        if ($until = $ad->delivery_schedule['until'] ?? null) $end = $local->copy()->setTimeFromTimeString($until);
        if ($ad->start_at?->gt($start)) $start = $ad->start_at;
        if ($ad->end_at?->lt($end)) $end = $ad->end_at;

        $elapsed = max(0, min(1, ($at->getTimestamp() - $start->getTimestamp()) / max(1, $end->getTimestamp() - $start->getTimestamp())));
        $budgetUsed = $spentToday / max(1, BangladeshAdBudget::cents($ad->daily_budget));

        return max(-100, min(100, 200 * ($elapsed - $budgetUsed)));
    }

    public function status(Ad $ad): array
    {
        $at = now();
        $zone = CampaignDeliverySchedule::zone($ad);
        $spent = $this->dailySpend([$ad], $at);
        $spentCents = BangladeshAdBudget::cents($ad->spent_budget);
        $reason = $ad->pause_reason;
        if ($ad->campaign_status === CampaignStatus::ACTIVE) {
            $reason = $this->blockReason($ad, (int) ($spent[$ad->id] ?? 0), $at);
        } elseif ($ad->campaign_status === CampaignStatus::COMPLETED) {
            $reason = self::remaining($ad) < self::deliveryRateCents($ad)
                ? 'budget_exhausted' : ($ad->end_at?->lte($at) ? 'schedule_expired' : $reason);
        }
        $next = match (true) {
            $ad->campaign_status === CampaignStatus::SCHEDULED => $ad->start_at,
            $reason === 'daily_limit_reached' => $at->copy()->setTimezone($zone)->addDay()->startOfDay(),
            $reason === 'outside_delivery_hours' => $at,
            default => null,
        };
        if ($next) $next = $this->nextWindow($ad, $next);

        return [
            'reason' => $reason,
            'timezone' => $zone,
            'next_eligible_at' => $next?->toIso8601String(),
            'spent_today_cents' => (int) ($spent[$ad->id] ?? 0),
            'reserved_cents' => self::reserved($ad),
            'spent_cents' => $spentCents,
            'remaining_cents' => self::remaining($ad),
            'refunded_cents' => BangladeshAdBudget::cents(data_get($ad->funding_metadata, 'refunded_amount')),
            'rate_cents' => self::rateCents($ad),
            'view_rate_cents' => self::rateCents($ad, 'view'),
            'click_rate_cents' => self::rateCents($ad, 'click'),
            'bills_views' => self::billsViews($ad),
            'bills_clicks' => self::billsClicks($ad),
            'hybrid' => self::isHybrid($ad),
        ];
    }

    private function nextWindow(Ad $ad, CarbonInterface $after): ?CarbonInterface
    {
        $after = $after->copy()->setTimezone(CampaignDeliverySchedule::zone($ad));
        $day = $after->copy()->startOfDay();
        for ($i = 0; $i <= 7; $i++, $day->addDay()) {
            $start = $day->copy()->setTimeFromTimeString($ad->delivery_schedule['from'] ?? '00:00');
            $candidate = $start->lt($after) ? $after : $start;
            if ($ad->end_at?->lte($candidate)) return null;
            if (CampaignDeliverySchedule::allows($ad, $candidate)) return $candidate;
        }

        return null;
    }

    // The caller holds the campaign row lock until the charge receipt commits.
    public function charge(Ad $ad, ?string $event = null): int
    {
        $at = now();
        $day = $this->day($ad, $at);
        $spentToday = (int) DB::table('ad_daily_spend')->where(['ad_id' => $ad->id, 'day' => $day])->value('spent_cents');
        if ($this->blockReason($ad, $spentToday, $at, $event) !== null) return 0;

        $rate = self::rateCents($ad, $event);
        if ($rate < 1) return 0;
        $remaining = self::remaining($ad) - $rate;
        $complete = $remaining < self::deliveryRateCents($ad);
        $outOfFunds = ! $complete && self::usesPartialFunding($ad)
            && self::reserved($ad) - $rate < self::rateCents($ad);
        DB::table('ad_daily_spend')->updateOrInsert(
            ['ad_id' => $ad->id, 'day' => $day],
            ['spent_cents' => $spentToday + $rate],
        );
        $ad->update([
            'spent_budget' => (BangladeshAdBudget::cents($ad->spent_budget) + $rate) / 100,
            'last_charge_at' => $at,
            'status' => match (true) {
                $complete => AdStatus::COMPLETED,
                $outOfFunds => AdStatus::PAUSED,
                default => $ad->status,
            },
            ...($outOfFunds ? ['pause_reason' => 'insufficient_funds'] : []),
        ]);
        if ($complete || $outOfFunds) {
            $ad->recordCampaignActivity($complete ? 'completed' : 'delivery_blocked', $complete ? 'budget_exhausted' : 'insufficient_funds');
            app(AdRewardService::class)->refundUnusedAdBudget($ad);
        } elseif ($ad->funding_metadata) {
            FixedCampaignFundingLedger::record($ad, $ad->funding_metadata);
        }

        return $rate;
    }

    private function day(Ad $ad, CarbonInterface $at): string
    {
        return $at->copy()->setTimezone(CampaignDeliverySchedule::zone($ad))->toDateString();
    }
}
