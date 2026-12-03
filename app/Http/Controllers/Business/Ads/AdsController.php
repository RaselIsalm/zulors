<?php
/*
|--------------------------------------------------------------------------
| Zulors - The Zulors Web Application.
|--------------------------------------------------------------------------
| Author: Mansur Terla. Full-Stack Web Developer, UI/UX Designer.
| Website: www.terla.me
| E-mail: mansurtl.contact@gmail.com
| Instagram: @mansur_terla
| Telegram: @mansurtl_contact
|--------------------------------------------------------------------------
| Copyright (c)  Zulors. All rights reserved.
|--------------------------------------------------------------------------
*/

namespace App\Http\Controllers\Business\Ads;

use App\Enums\Ad\AdStatus;
use App\Enums\Ad\AdApproval;
use Illuminate\Http\Request;
use App\Actions\Ad\DeleteAdAction;
use App\Http\Controllers\Controller;
use App\Services\Ad\AdRewardService;
use App\Services\Ad\BangladeshAdBudget;
use App\Services\Ad\BangladeshAdRenewal;
use App\Models\Ad;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class AdsController extends Controller
{
    public function index(Request $request)
    {
        $type = $request->string('type', 'all');
        $type = in_array($type, ['all', 'active', 'archived']) ? $type : 'all';
        
        $adsList = me()->advertising()->with(['user', 'media'])->excludeDraft()->when($type, function($query) use ($type) {
            if($type == 'active') {
                $query->where('status', AdStatus::PUBLISHED)->where('approval', AdApproval::APPROVED);
            }
            else if($type == 'archived') {
                $query->where(function($query) {
                    $query->whereIn('status', [AdStatus::COMPLETED, AdStatus::PAUSED])
                        ->orWhere('approval', AdApproval::REJECTED);
                });
            }
        })->latest('id')->paginate(10);

        return view('business::ads.index.index', [
            'type' => $type,
            'adsList' => $adsList,
            'hasDraft' => me()->advertising()->where('status', AdStatus::DRAFT)->whereNotNull('source_type')->exists()
        ]);
    }

    public function create()
    {
        return view('business::ads.create', [
            'adData' => $this->fetchOrInitializeDraftAd()
        ]);
    }

    public function edit($adId)
    {
        $adData = me()->advertising()->excludeDraft()->with(['media'])->findOrFail($adId);

        return view('business::ads.edit', [
            'adData' => $adData
        ]);
    }

    private function fetchOrInitializeDraftAd(): Ad
    {
        return DB::transaction(function () {
            $owner = User::query()->lockForUpdate()->findOrFail(me()->id);
            return $owner->advertising()->where('status', AdStatus::DRAFT)->oldest('id')->first()
                ?? $owner->advertising()->create(['status' => AdStatus::DRAFT]);
        });
    }

    public function show($adId)
    {
        $adData = me()->advertising()->excludeDraft()->with(['media', 'impressions', 'events'])->findOrFail($adId);

        $impressions = $adData->impressions;
        $deliveries = \App\Models\AdDelivery::query()->where('ad_id', $adData->id)->get();
        $views = (int) $adData->views_count;
        $clicks = (int) $adData->clicks_count;
        $placementStats = $impressions->groupBy('placement')->map(function($rows) {
            return [
                'impressions' => (int) $rows->sum('impressions_count'),
                'clicks' => (int) $rows->sum('clicks_count'),
                'reach' => $rows->where('impressions_count', '>', 0)->unique('fingerprint')->count(),
                'served' => 0,
                'viewable_impressions' => 0,
                'billable_impressions' => 0,
                'verified_conversions' => 0,
                'hide_report' => 0,
                'frequency' => 0,
            ];
        });
        $videoEvents = $adData->events->groupBy('placement');
        $deliveryStats = $deliveries->groupBy('placement');
        foreach($deliveryStats as $placement => $rows) {
            $stats = $placementStats->get($placement, [
                'impressions' => 0, 'clicks' => 0, 'reach' => 0, 'served' => 0,
                'viewable_impressions' => 0, 'billable_impressions' => 0, 'verified_conversions' => 0,
                'hide_report' => 0, 'frequency' => 0, 'video_views' => 0,
                'three_second_views' => 0, 'completions' => 0, 'watch_seconds' => 0, 'ctr' => 0,
            ]);
            $stats['served'] = $rows->count();
            $stats['viewable_impressions'] = $rows->whereNotNull('viewable_at')->count();
            $stats['billable_impressions'] = $adData->events->where('placement', $placement)->where('event_type', 'billable_impression')->count();
            $stats['reach'] = $rows->whereNotNull('viewable_at')->unique('viewer_key')->count();
            $stats['verified_conversions'] = $rows->whereNotNull('converted_at')->count();
            $stats['hide_report'] = $adData->events->where('placement', $placement)->whereIn('event_type', ['hide', 'report'])->count();
            $stats['frequency'] = $stats['reach'] > 0 ? round($stats['viewable_impressions'] / $stats['reach'], 2) : 0;
            $placementStats->put($placement, $stats);
        }
        $placementStats = $placementStats->map(function($stats, $placement) use ($videoEvents) {
            $events = $videoEvents->get($placement, collect());
            $stats['video_views'] = $events->where('event_type', 'video_start')->count();
            $stats['three_second_views'] = $events->where('event_type', 'three_second_view')->count();
            $stats['completions'] = $events->where('event_type', 'completed_view')->count();
            $stats['watch_seconds'] = round((float) $events->where('event_type', 'video_watch')->sum('watch_time_seconds'), 1);
            $stats['ctr'] = $stats['impressions'] > 0
                ? round(($stats['clicks'] / $stats['impressions']) * 100, 2)
                : 0;

            return $stats;
        });

        foreach($videoEvents->keys() as $placement) {
            if($placement && ! $placementStats->has($placement)) {
                $events = $videoEvents->get($placement, collect());
                $placementStats->put($placement, [
                    'impressions' => 0,
                    'clicks' => 0,
                    'reach' => 0,
                    'served' => 0,
                    'viewable_impressions' => 0,
                    'billable_impressions' => 0,
                    'verified_conversions' => 0,
                    'hide_report' => 0,
                    'frequency' => 0,
                    'video_views' => $events->where('event_type', 'video_start')->count(),
                    'three_second_views' => $events->where('event_type', 'three_second_view')->count(),
                    'completions' => $events->where('event_type', 'completed_view')->count(),
                    'watch_seconds' => round((float) $events->where('event_type', 'video_watch')->sum('watch_time_seconds'), 1),
                    'ctr' => 0,
                ]);
            }
        }

        foreach($adData->placement_flags ?: [] as $placement) {
            if(! $placementStats->has($placement)) {
                $placementStats->put($placement, [
                    'impressions' => 0,
                    'clicks' => 0,
                    'reach' => 0,
                    'served' => 0,
                    'viewable_impressions' => 0,
                    'billable_impressions' => 0,
                    'verified_conversions' => 0,
                    'hide_report' => 0,
                    'frequency' => 0,
                    'video_views' => 0,
                    'three_second_views' => 0,
                    'completions' => 0,
                    'watch_seconds' => 0,
                    'ctr' => 0,
                ]);
            }
        }

        $messenger = \Illuminate\Support\Facades\DB::table('ad_messenger_attributions')->where('ad_id', $adData->id)
            ->selectRaw('COUNT(*) as opens, COUNT(first_message_id) as replies')->first();

        return view('business::ads.show.index', [
            'adData' => $adData,
            'adAnalytics' => [
                'reach' => $impressions->unique('fingerprint')->count(),
                'ctr' => $views > 0 ? round(($clicks / $views) * 100, 2) : 0,
                'cta_clicks' => $clicks,
                'chat_opens' => (int) $messenger->opens,
                'first_ad_messages' => (int) $messenger->replies,
                'placements' => $placementStats,
            ],
        ]);
    }

    public function destroy($adId)
    {
        $adData = me()->advertising()->findOrFail($adId);

        (new DeleteAdAction($adData))->execute();

        return redirect()->route('business.ads.index');
    }

    public function pause($adId)
    {
        $adData = me()->advertising()->findOrFail($adId);

        if($adData->status->isPublished()) {
            $adData->update([
                'status' => AdStatus::PAUSED,
                'pause_reason' => null,
            ]);
        }

        return redirect()->route('business.ads.show', $adId);
    }

    public function disableRenewal(int $adId, BangladeshAdRenewal $renewal)
    {
        $ad = me()->advertising()->excludeDraft()->findOrFail($adId);
        abort_unless($ad->billing_policy_version === BangladeshAdBudget::VERSION, 404);

        $renewal->disable($ad);

        return redirect()->route('business.ads.show', $adId);
    }

    public function publish($adId)
    {
        $adData = me()->advertising()->findOrFail($adId);

        if($adData->status->isPaused() && $adData->approval->isApproved()) {
            if ($adData->billing_policy_version === BangladeshAdBudget::VERSION) {
                app(BangladeshAdBudget::class)->activate($adData, approve: false);
                return redirect()->route('business.ads.show', $adId);
            }
            $funding = app(AdRewardService::class)->fundAdForDelivery($adData);

            if(empty($funding['success'])) {
                $adData->update([
                    'status' => AdStatus::PAUSED,
                    'pause_reason' => 'insufficient_funds',
                    'funding_metadata' => null,
                ]);
            }
            else {
                $adData->update([
                    'status' => AdStatus::PUBLISHED,
                    'pause_reason' => null,
                    'funding_metadata' => $funding['metadata'],
                ]);
            }
        }

        return redirect()->route('business.ads.show', $adId);
    }
}
