<?php

namespace App\Services\Ad;

use App\Enums\Ad\AdApproval;
use App\Models\Ad;
use Illuminate\Support\Carbon;

class CampaignReviewBudget
{
    public function __construct(private AdRewardService $rewards) {}

    public function summarize(Ad $campaign, ?Ad $existing, array $form, ?Carbon $start, ?Carbon $end): array
    {
        $total = $this->minorUnits($form['total_budget']);
        $remaining = max(0, $total - $this->minorUnits($existing?->spent_budget));
        $policy = $form['billing_policy_version'] ?? null;
        $hybrid = $policy === FixedViewCampaignBudget::HYBRID_VERSION;
        $billsViews = in_array($policy, [FixedViewCampaignBudget::VERSION, FixedViewCampaignBudget::HYBRID_VERSION], true);
        $billsClicks = in_array($policy, [FixedViewCampaignBudget::CLICK_VERSION, FixedViewCampaignBudget::HYBRID_VERSION], true);
        $bid = $this->minorUnits($billsViews ? ($form['price_per_view'] ?? 0) : ($form['price_per_click'] ?? 0));
        $bangladesh = $policy === BangladeshAdBudget::VERSION;
        $fixed = $bangladesh || in_array($policy, FixedViewCampaignBudget::VERSIONS, true);
        $timezone = match ($policy) {
            BangladeshAdBudget::VERSION => BangladeshAdBudget::ZONE,
            FixedViewCampaignBudget::VERSION, FixedViewCampaignBudget::CLICK_VERSION, FixedViewCampaignBudget::HYBRID_VERSION => CampaignDeliverySchedule::zone($existing ?? $campaign),
            default => config('app.timezone', 'UTC'),
        };
        $minutes = $start && $end ? max(0, (int) $start->diffInMinutes($end, false)) : null;
        $funding = 'sufficient';
        $shortfall = 0;

        if ($existing && $remaining === 0) {
            $funding = 'exhausted';
        } elseif ($existing?->pause_reason === 'reward_unavailable') {
            $funding = 'reward_unavailable';
        } elseif ($existing?->pause_reason === 'insufficient_funds'
            || (! $existing?->funding_metadata && $existing?->approval !== AdApproval::APPROVED)) {
            $balance = $this->rewards->getWalletSummary($campaign->user)['balance']['raw'];
            $shortfall = max(0, $remaining - $this->minorUnits($balance));
            if ($fixed && ! $bangladesh && (config('ads.campaign_partial_funding')
                || ($existing && FixedViewCampaignBudget::usesPartialFunding($existing)))) {
                $shortfall = FixedViewCampaignBudget::fundingShortfall($existing ?? $campaign, $campaign->user, $bid);
            }
            $funding = $shortfall > 0 ? 'shortfall' : 'available';
        }

        return [
            'total' => $total / 100,
            'remaining' => $existing ? $remaining / 100 : null,
            'bid' => $bid / 100,
            'hybrid' => $hybrid,
            'bills_views' => $billsViews,
            'bills_clicks' => $billsClicks,
            'max_views' => $billsViews && ! $hybrid && $bid > 0 ? intdiv($remaining + ($fixed ? 0 : $bid - 1), $bid) : null,
            'max_clicks' => $billsClicks && ! $hybrid && $bid > 0 ? intdiv($remaining, $bid) : null,
            'viewable_percent' => (int) (AdDeliveryService::VIEWABLE_RATIO * 100),
            'image_viewable_seconds' => AdDeliveryService::IMAGE_VIEWABLE_SECONDS,
            'video_viewable_seconds' => AdDeliveryService::VIDEO_VIEWABLE_SECONDS,
            'daily_average' => ! $fixed && $minutes >= 1440 ? round($total * 1440 / $minutes) / 100 : null,
            'daily_budget' => $fixed ? $form['daily_budget'] : null,
            'duration_days' => $bangladesh ? $form['duration_days'] : null,
            'renewal_budget' => $fixed && ($form['renew_once'] ?? false) ? $total / 100 : null,
            'duration_minutes' => $minutes,
            'start' => $start?->copy()->setTimezone($timezone)->format('M j, Y · H:i T'),
            'end' => $end?->copy()->setTimezone($timezone)->format('M j, Y · H:i T'),
            'timezone' => $timezone,
            'funding' => $funding,
            'currency' => $fixed ? 'USD' : (config('app.default_currency') ?: 'USD'),
            'shortfall' => $shortfall / 100,
        ];
    }

    private function minorUnits(mixed $amount): int
    {
        return (int) round((float) $amount * 100);
    }
}
