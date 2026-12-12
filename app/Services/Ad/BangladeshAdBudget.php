<?php

namespace App\Services\Ad;

use App\Enums\Ad\AdApproval;
use App\Enums\Ad\AdStatus;
use App\Models\Ad;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\IpUtils;

final class BangladeshAdBudget
{
    public const VERSION = 'bd-view-v1';
    public const ZONE = 'Asia/Dhaka';

    public static function cents(mixed $amount): int
    {
        return (int) round((float) $amount * 100);
    }

    public static function rateCents(): int
    {
        return max(1, self::cents(config('ads.bangladesh.rate', '0.01')));
    }

    public function isBangladesh(Request $request): bool
    {
        return $this->trustedCountry($request) === 'BD';
    }

    public function trustedCountry(Request $request): ?string
    {
        $ranges = config('ads.bangladesh.trusted_country_proxies', []);
        $peer = $request->server('REMOTE_ADDR');
        $country = strtoupper((string) ($peer && $ranges && IpUtils::checkIp($peer, $ranges)
            ? $request->headers->get('CF-IPCountry') : $request->server('ZULORS_TRUSTED_COUNTRY')));

        return preg_match('/^[A-Z]{2}$/D', $country) && ! in_array($country, ['XX', 'ZZ', 'T1'], true) ? $country : null;
    }

    public function today(?Carbon $at = null): string
    {
        return ($at ?? now())->copy()->setTimezone(self::ZONE)->toDateString();
    }

    public function spentToday(Ad $ad): int
    {
        return (int) DB::table('ad_daily_spend')->where('ad_id', $ad->id)
            ->where('day', $this->today())->value('spent_cents');
    }

    public function canCharge(Ad $ad, int $dailySpent, ?Carbon $at = null): bool
    {
        $at ??= now();
        $rate = self::cents($ad->price_per_view);
        $spent = self::cents($ad->spent_budget);
        $allocated = self::cents(data_get($ad->funding_metadata, 'total_amount'));
        if ($ad->renewal_at?->lte($at) && !isset($ad->funding_metadata['spent_at_allocation'])) {
            $allocated += self::cents(data_get($ad->funding_metadata, 'renewal.total_amount'));
        }

        [$elapsed, $length] = $this->dailyWindow($ad, $at);
        $hours = max(1, (int) ceil($length / 3600));
        $bucket = min($hours, 1 + (int) floor($elapsed / 3600));
        $pacedCap = max($rate, intdiv(self::cents($ad->daily_budget) * $bucket, $hours));

        return config('ads.bangladesh.delivery_enabled')
            && $ad->country_code === 'BD'
            && $this->withinSchedule($ad, $at)
            && !data_get($ad->funding_metadata, 'settled_at')
            && $dailySpent + $rate <= $pacedCap
            && $rate > 0
            && $dailySpent + $rate <= self::cents($ad->daily_budget)
            && $spent + $rate <= min(self::cents($ad->total_budget), $allocated);
    }

    // The caller holds the campaign row lock for the duration of the delivery transaction.
    public function charge(Ad $ad): bool
    {
        $at = now();
        $day = $this->today($at);
        $daily = (int) DB::table('ad_daily_spend')->where(['ad_id' => $ad->id, 'day' => $day])->value('spent_cents');
        if (!$this->canCharge($ad, $daily, $at)) return false;

        $rate = self::cents($ad->price_per_view);
        $spent = self::cents($ad->spent_budget) + $rate;
        DB::table('ad_daily_spend')->updateOrInsert(['ad_id' => $ad->id, 'day' => $day], ['spent_cents' => $daily + $rate]);
        $ad->update([
            'spent_budget' => $spent / 100,
            'views_count' => $ad->views_count + 1,
            'last_show_at' => $at,
            'last_charge_at' => $at,
            'status' => !$ad->renew_once && $spent + $rate > self::cents($ad->total_budget)
                ? AdStatus::COMPLETED : $ad->status,
        ]);
        return true;
    }

    private function withinSchedule(Ad $ad, Carbon $at): bool
    {
        return $ad->start_at && $ad->end_at && $ad->start_at->lte($at) && $ad->end_at->gt($at);
    }

    private function dailyWindow(Ad $ad, ?Carbon $at = null): array
    {
        $local = ($at ?? now())->copy()->setTimezone(self::ZONE);
        $start = $ad->start_at?->copy()->setTimezone(self::ZONE);
        $end = $ad->end_at?->copy()->setTimezone(self::ZONE);
        $from = $start && $start->gt($local->copy()->startOfDay()) ? $start : $local->copy()->startOfDay();
        $until = $end && $end->lt($local->copy()->startOfDay()->addDay()) ? $end : $local->copy()->startOfDay()->addDay();
        return [max(0, $local->timestamp - $from->timestamp), max(1, $until->timestamp - $from->timestamp)];
    }

    public function pacingScore(Ad $ad, int $dailySpent): float
    {
        [$seconds, $length] = $this->dailyWindow($ad);
        $elapsed = min(1, $seconds / $length);
        $utilization = $dailySpent / max(1, self::cents($ad->daily_budget));

        return max(-300, min(180, ($elapsed - $utilization) * 480));
    }

    public function activate(Ad $ad, bool $approve): void
    {
        DB::transaction(function () use ($ad, $approve) {
            $current = Ad::query()->lockForUpdate()->findOrFail($ad->id);
            if ($current->status === AdStatus::DRAFT || $current->status === AdStatus::COMPLETED
                || (!$approve && (!$current->status->isPaused() || !$current->approval->isApproved()))) return;

            $status = AdStatus::PAUSED;
            $funding = $current->funding_metadata;
            $pause = 'delivery_unavailable';
            $start = $current->start_at;
            $end = $current->end_at;

            $at = now();
            if ($end && $end->lte($at)) {
                $status = AdStatus::COMPLETED;
                if ($current->renew_once && !$current->renewal_outcome) $current->renewal_outcome = 'missed';
                $pause = null;
                app(AdRewardService::class)->refundUnusedAdBudget($current);
                $funding = $current->funding_metadata;
            } elseif (config('ads.bangladesh.delivery_enabled')) {
                $allocation = app(AdRewardService::class)->fundAdForDelivery($current);
                $pause = $allocation['reason'] ?? 'insufficient_funds';
                if ($allocation['success']) {
                    $status = AdStatus::PUBLISHED;
                    $pause = null;
                    $funding = $allocation['metadata'];
                    $start ??= $at;
                    $end ??= $this->endAt($start, (int) $current->duration_days)->setTimezone(date_default_timezone_get());
                }
            }

            $current->update([
                'approval' => AdApproval::APPROVED,
                'status' => $status,
                'pause_reason' => $pause,
                'funding_metadata' => $funding,
                'start_at' => $start,
                'end_at' => $end,
            ]);
        }, 3);
    }

    public function scheduleStatus(Ad $ad): string
    {
        $at = now();

        return match (true) {
            $ad->end_at?->lte($at) === true => 'ended',
            $ad->status === AdStatus::COMPLETED => 'completed',
            $ad->approval->isRejected() => 'rejected',
            !$ad->approval->isApproved() => 'in_review',
            $ad->pause_reason === 'insufficient_funds' => 'insufficient_funds',
            !config('ads.bangladesh.delivery_enabled') || $ad->pause_reason === 'unsupported_currency' => 'delivery_unavailable',
            $ad->status->isPaused() => 'paused',
            $ad->start_at?->gt($at) === true => 'scheduled_status',
            $this->withinSchedule($ad, $at) => 'running',
            default => 'delivery_unavailable',
        };
    }

    public function completeExpired(): void
    {
        Ad::query()->where('billing_policy_version', self::VERSION)->where('approval', AdApproval::APPROVED)
            ->whereIn('status', [AdStatus::PUBLISHED, AdStatus::PAUSED])->where('end_at', '<=', now())
            ->select('id')->eachById(function (Ad $ad) {
                DB::transaction(function () use ($ad) {
                    $current = Ad::query()->lockForUpdate()->find($ad->id);
                    if (!$current?->end_at || $current->end_at->gt(now()) || !$current->approval->isApproved()
                        || !in_array($current->status, [AdStatus::PUBLISHED, AdStatus::PAUSED], true)) return;
                    app(AdRewardService::class)->refundUnusedAdBudget($current);
                    $current->update([
                        'status' => AdStatus::COMPLETED, 'pause_reason' => null,
                        'renewal_outcome' => $current->renewal_outcome ?? ($current->renew_once ? 'missed' : null),
                    ]);
                }, 3);
            });
    }

    public function historicalRange(string $objective, array $placements): ?array
    {
        sort($placements);
        $day = $this->today();

        $range = Cache::remember('bd-ad-range:' . $day . ':' . $objective . ':' . implode('-', $placements), 3600,
            function () use ($objective, $placements, $day) {
                $samples = DB::table('ad_daily_spend as spend')->join('ads', 'ads.id', '=', 'spend.ad_id')
                    ->where('ads.billing_policy_version', self::VERSION)->where('ads.country_code', 'BD')
                    ->where('ads.objective', $objective)->whereNull('ads.target_category')
                    ->whereBetween('spend.day', [now(self::ZONE)->subDays(14)->toDateString(), $day])
                    ->where('spend.day', '<', $day)
                    ->where('spend.spent_cents', '>', 0)
                    ->get(['spend.day', 'spend.spent_cents', 'ads.price_per_view', 'ads.placement_flags', 'ads.target_topics'])
                    ->filter(function ($sample) use ($placements) {
                        $flags = json_decode($sample->placement_flags ?? '[]', true) ?: [];
                        sort($flags);
                        return $flags === $placements && !json_decode($sample->target_topics ?? '[]', true);
                    });
                if ($samples->pluck('day')->unique()->count() < 7) return [];

                $views = $samples->map(fn ($sample) => intdiv((int) $sample->spent_cents, max(1, self::cents($sample->price_per_view))))
                    ->sort()->values();
                if ($views->sum() < 100) return [];

                return [$views[(int) floor(($views->count() - 1) * 0.2)], $views[(int) ceil(($views->count() - 1) * 0.8)]];
            });

        return $range ?: null;
    }

    public function endAt(Carbon $start, int $days): Carbon
    {
        return $start->copy()->setTimezone(self::ZONE)->startOfDay()->addDays($days);
    }
}
