<?php

namespace App\Services\Ad;

use App\Models\Ad;
use App\Models\AdDelivery;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use App\Enums\Ad\AdApproval;

final class CampaignRelevanceRanker
{
    public const VERSION = 'relevance-v3';

    public static function version(): string { return config('campaign_delivery.enabled') ? 'goal-relevance-v4' : self::VERSION; }

    public static function bucket(string $key): int
    {
        return hexdec(substr(hash('sha256', $key), 0, 7)) % 100;
    }

    public static function mode(?User $viewer, string $placement): string
    {
        if (! $viewer || ! (app()->environment('staging', 'testing') || config('campaign_delivery.enabled') || app(\App\Services\Timeline\FeedPolicy::class)->enabled($viewer))
            || ! in_array($placement, ['feed', 'reels', 'sidebar'], true)
            || ! in_array((string) $viewer->id, array_map('strval', config('ads.campaign_ranking_pilot_users', [])), true)) {
            return 'off';
        }

        $mode = config('ads.campaign_relevance_mode');
        return match ($mode) {
            'shadow' => 'shadow',
            'pilot' => self::bucket('ad-relevance:'.$viewer->id) < (config('campaign_delivery.enabled') ? max(0,min(100,config('campaign_delivery.pilot_percent'))) : 10) ? 'pilot' : 'control',
            default => 'off',
        };
    }

    public static function enabled(): bool
    {
        return (app()->environment('staging', 'testing') || config('campaign_delivery.enabled') || app(\App\Services\Timeline\FeedPolicy::class)->enabled(auth()->user()))
            && in_array(config('ads.campaign_relevance_mode'), ['shadow', 'pilot'], true);
    }

    public function topics(Ad $ad): array
    {
        // Post-sourced campaigns store reviewed copy on the ad. Do not read later edits to the organic post.
        return AdRelevanceSignals::topics(implode(' ', [
            $ad->target_category, implode(' ', $ad->target_topics ?? []), $ad->title, mb_substr((string) $ad->content, 0, 600),
        ]));
    }

    public function index(Ad $ad): void
    {
        DB::transaction(function () use ($ad) {
            $current = Ad::query()->lockForUpdate()->find($ad->id);
            if (! $current) return;
            DB::table('ad_relevance_topics')->where('ad_id', $current->id)->delete();
            if ($current->approval !== AdApproval::APPROVED) return;
            $topics = $this->topics($current);
            if ($topics) {
                DB::table('ad_relevance_topics')->insert(array_map(
                    fn (string $topic) => ['ad_id' => $current->id, 'topic' => $topic], $topics));
            }
        }, 3);
    }

    public function rank(Collection $ads, array $profile, array $context, array $results, array $spend,
        string $viewerKey, string $placement, bool $forceAd): Ad
    {
        $ids = $ads->pluck('id')->all();
        $views = AdDelivery::query()->whereIn('ad_id', $ids)->where('viewer_key', $viewerKey)
            ->when(!config('campaign_delivery.enabled'),fn($q)=>$q->where('viewable_at','>=',now()->subDays(7)))->whereNotNull('viewable_at')->when(config('campaign_delivery.enabled'),fn($q)=>$q->where('traffic_class','real'))
            ->selectRaw('ad_id, COUNT(*) AS views')->groupBy('ad_id')->pluck('views', 'ad_id');
        $served = AdDelivery::query()->whereIn('ad_id', $ids)->where('placement', $placement)
            ->where('served_at', '>=', now()->subDays(14))->when(config('campaign_delivery.enabled'),fn($q)=>$q->where('traffic_class','real'))
            ->selectRaw('ad_id, COUNT(*) AS served')->groupBy('ad_id')->pluck('served', 'ad_id');
        $explore = ! $forceAd && self::bucket($viewerKey.'|'.$placement.'|'.now()->format('Y-m-d-H-i')) < 10;
        $budget = app(FixedViewCampaignBudget::class);
        $ranked = $ads->map(function (Ad $ad) use ($profile, $context, $results, $spend, $views, $served, $budget, $explore) {
            $topics = $this->topics($ad);
            $search = 5 * max([0, ...array_intersect_key($profile['search'], array_flip($topics))]);
            $interest = array_sum(array_intersect_key($profile['interest'], array_flip($topics)));
            $contextMatch = (bool) array_intersect($topics, $context);
            $viewsForUser = (int) ($views[$ad->id] ?? 0);
            $pacing = FixedViewCampaignBudget::applies($ad)
                ? ($budget->pacingScore($ad, (int) ($spend[$ad->id] ?? 0), now()) + 100) / 40 : 0;
            $counts = $results[$ad->id] ?? [];
            $counts['engaged_viewers'] ??= 0;
            $qualified = (int) ($counts['impression'] ?? 0);
            $outcome = match ($ad->objective) {
                'video', 'video_views' => (int) ($counts['completed_view'] ?? 0),
                default => CampaignOutcome::count($ad, [
                    'reach' => $counts['reach'] ?? 0, 'clicks' => $counts['cta_click'] ?? 0,
                    'landing_visits' => $counts['landing_visit'] ?? 0, 'first_messages' => $counts['first_message'] ?? 0,
                    'leads' => $counts['lead'] ?? 0, 'engaged_viewers' => $counts['engaged_viewers'],
                ]) ?? 0,
            };
            $performance = $qualified >= 30 ? min(10, 100 * $outcome / ($qualified + 30)) : 0;
            $score = min(40, $search) + ($contextMatch ? 25 : 0) + max(-20, min(20, 2 * $interest))
                + $performance + $pacing - min(20, 5 * $viewsForUser)
                - (config('campaign_delivery.enabled') ? min(30, 100 * (($counts['hide']??0)+($counts['report']??0))/($qualified+30)) : 0);
            $ad->setAttribute('selection_lane', $explore ? 'exploration' : ($search || $interest ? 'relevance' : 'contextual'));
            $ad->setAttribute('selection_reasons', array_values(array_filter([
                ! $explore && ($search > 0 || $interest > 0) ? 'interest_match' : null,
                ! $explore && $contextMatch ? 'context_match' : null,
            ])));

            return [
                'ad' => $ad,
                'order' => [config('campaign_delivery.enabled') && !$explore && $ad->objective === 'awareness' ? ($viewsForUser === 0 ? 0 : 1) : 0, $explore ? (int) ($served[$ad->id] ?? 0) : -$score,
                    $ad->objective === 'awareness' && $viewsForUser === 0 ? 0 : 1,
                    (int) ($served[$ad->id] ?? 0), $ad->id],
            ];
        });

        return $ranked->sort(fn (array $a, array $b) => $a['order'] <=> $b['order'])->first()['ad'];
    }
}
