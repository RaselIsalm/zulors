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
use App\Services\Ad\CampaignRevisions;
use App\Models\Ad;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class AdsController extends Controller
{
    public function index(Request $request)
    {
        $type = $request->input('type', 'all');
        $type = in_array($type, ['all', 'active', 'archived', 'draft', 'review', 'scheduled', 'attention'], true) ? $type : 'all';
        $ads = me()->advertising()->campaigns()->with(['media', 'sourcePost.media', 'reelsMedia', 'creativePublication'])
            ->withCount(['revisions as working_updates_count' => fn ($q) => $q->where('state', 'draft'),
                'revisions as pending_updates_count' => fn ($q) => $q->where('state', 'submitted')]);
        $draftCount = (clone $ads)->savedDrafts()->count();

        $request->attributes->set('campaignDraftCount', $draftCount);

        match ($type) {
            'draft' => $ads->savedDrafts(),
            'review' => $ads->where(fn ($q) => $q
                ->where(fn ($pending) => $pending->where('status', AdStatus::PUBLISHED)->where('approval', AdApproval::PENDING))
                ->orWhere(fn ($preparing) => $preparing->whereNotNull('creative_submitted_at')
                    ->whereHas('creativePublication', fn ($upload) => $upload->whereIn('status', ['uploading', 'processing', 'ready'])))
                ->orWhereHas('revisions', fn ($revision) => $revision->where('state', 'submitted'))),
            'active' => $ads->where('status', AdStatus::PUBLISHED)->where('approval', AdApproval::APPROVED)
                ->where(fn ($q) => $q->whereNull('start_at')->orWhere('start_at', '<=', now()))
                ->where(fn ($q) => $q->whereNull('end_at')->orWhere('end_at', '>', now()))
                ->whereColumn('spent_budget', '<', 'total_budget'),
            'scheduled' => $ads->where('status', AdStatus::PUBLISHED)->where('approval', AdApproval::APPROVED)
                ->where('start_at', '>', now()),
            'attention' => $ads->where(fn ($q) => $q->where('approval', AdApproval::REJECTED)
                ->orWhereIn('pause_reason', ['insufficient_funds', 'schedule_expired', 'delivery_unavailable', 'unsupported_currency'])
                ->orWhereHas('creativePublication', fn ($upload) => $upload->whereIn('status', ['failed', 'cancelled']))),
            'archived' => $ads->whereIn('status', [AdStatus::COMPLETED, AdStatus::PAUSED]),
            default => null,
        };

        $search = trim($request->string('q')->substr(0, 120)->toString());
        if ($search !== '') {
            $ads->where(fn ($q) => $q->where('campaign_name', 'like', '%'.$search.'%')
                ->orWhere('title', 'like', '%'.$search.'%')
                ->when(ctype_digit($search), fn ($ids) => $ids->orWhere('id', $search)));
        }

        return view('business::ads.index.index', [
            'type' => $type,
            'adsList' => $ads->orderByRaw('COALESCE(last_edited_at, created_at) DESC')->latest('id')->paginate(10),
            'draftCount' => $draftCount,
        ]);
    }

    public function create()
    {
        return response()->view('business::ads.create')->header('Cache-Control', 'private, no-store');
    }

    public function storeDraft(Request $request)
    {
        abort_unless(config('ads.campaign_draft_writes_enabled'), 503);
        $token = $request->validate(['creation_token' => ['required', 'uuid']])['creation_token'];
        $ad = DB::transaction(function () use ($token) {
            $owner = User::query()->lockForUpdate()->findOrFail(me()->id);

            return $owner->advertising()->firstOrCreate(
                ['creation_token' => $token],
                ['status' => AdStatus::DRAFT, 'last_edited_at' => now()],
            );
        });

        return redirect()->route('business.ads.edit', $ad);
    }

    public function edit($adId)
    {
        $adData = me()->advertising()->with(['media', 'campaignRevision'])->findOrFail($adId);
        if ($adData->campaignRevision) {
            abort_unless(config('ads.campaign_revisions_enabled') && $adData->campaignRevision->state === 'draft', 404);
        } elseif (config('ads.campaign_revisions_enabled') && $adData->approval === AdApproval::APPROVED
            && $adData->status !== AdStatus::DRAFT) {
            $working = $adData->revisions()->where('state', 'draft')->first();
            if ($working) return redirect()->route('business.ads.edit', $working->draft_ad_id);

            $lastUpdate = $adData->revisions()->latest('id')->first();

            return response()->view('business::ads.revise', compact('adData', 'lastUpdate'))->header('Cache-Control', 'private, no-store');
        }

        return response()->view('business::ads.edit', compact('adData'))->header('Cache-Control', 'private, no-store');
    }

    public function updateDraft(Request $request, int $adId, \App\Services\Ad\AdBuilderPersistence $builder)
    {
        $ad = me()->advertising()->where('status', AdStatus::DRAFT)->findOrFail($adId);
        $patch = $request->validate([
            'version' => ['required', 'string', 'size:64'],
            'mutation' => ['required', 'uuid'],
            'step' => ['required', 'integer', 'between:1,6'],
            'completed' => ['required', 'integer', 'between:0,5'],
            'name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'form' => ['present', 'array'],
            'topics' => ['sometimes', 'array', 'max:30'],
            'topics.*' => ['string', 'max:320'],
        ]);

        try {
            $saved = $builder->patchDraft($ad, $patch);
        } catch (\Illuminate\Validation\ValidationException $error) {
            if ($error->errors() === ['save' => [__('business/ads.builder.conflict')]]) {
                return response()->json(['message' => $error->getMessage(), 'code' => 'draft_conflict'], 409);
            }
            throw $error;
        }

        return response()->json(['version' => $builder->version($saved), 'saved_at' => $saved->last_edited_at->toISOString()]);
    }

    public function startRevision(int $adId, CampaignRevisions $revisions)
    {
        abort_unless(config('ads.campaign_revisions_enabled') && config('ads.campaign_draft_writes_enabled'), 503);
        $draft = $revisions->start(me()->id, $adId);

        return redirect()->route('business.ads.edit', $draft);
    }

    public function renameDraft(Request $request, int $adId)
    {
        abort_unless(config('ads.campaign_draft_writes_enabled'), 503);
        $data = $request->validate(['campaign_name' => ['nullable', 'string', 'max:120']]);
        DB::transaction(function () use ($data, $adId) {
            $draft = me()->advertising()->campaigns()->savedDrafts()->lockForUpdate()->findOrFail($adId);
            $draft->update(['campaign_name' => $data['campaign_name'] ?? null, 'last_edited_at' => now()]);
        });

        return redirect()->route('business.ads.index', ['type' => 'draft']);
    }

    public function duplicate(Request $request, int $adId)
    {
        abort_unless(config('ads.campaign_draft_writes_enabled'), 503);
        $token = $request->validate(['creation_token' => ['required', 'uuid']])['creation_token'];
        $copy = app(\App\Services\Ad\CampaignDrafts::class)->duplicate(me()->id, $adId, $token);

        return redirect()->route('business.ads.edit', $copy);
    }

    public function show(Request $request, int $adId)
    {
        $adData = me()->advertising()->excludeDraft()->with('media')->findOrFail($adId);
        $range = $request->validate([
            'from' => ['nullable', 'required_with:to', 'date_format:Y-m-d'],
            'to' => ['nullable', 'required_with:from', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $window = isset($range['from'], $range['to']) ? [
            \Illuminate\Support\Carbon::parse($range['from'])->startOfDay(),
            \Illuminate\Support\Carbon::parse($range['to'])->addDay()->startOfDay(),
        ] : null;
        $filter = static fn ($query, string $column) => $window
            ? $query->where($column, '>=', $window[0])->where($column, '<', $window[1])
            : $query;

        $impressions = $adData->impressions();
        $legacy = $window ? collect() : (clone $impressions)->groupBy('placement')
            ->selectRaw('placement, SUM(impressions_count) as impressions, SUM(clicks_count) as clicks, COUNT(DISTINCT CASE WHEN impressions_count > 0 THEN fingerprint END) as reach')
            ->get()->keyBy('placement');

        $deliveries = \App\Models\AdDelivery::query()->where('ad_id', $adData->id);
        $served = $filter(clone $deliveries, 'served_at')->groupBy('placement')
            ->selectRaw('placement, COUNT(*) as total')->pluck('total', 'placement');
        $viewable = $filter((clone $deliveries)->whereNotNull('viewable_at'), 'viewable_at');
        $viewers = (clone $viewable)->groupBy('placement')
            ->selectRaw('placement, COUNT(*) as total, COUNT(DISTINCT viewer_key) as reach')->get()->keyBy('placement');
        $conversions = $filter((clone $deliveries)->whereNotNull('converted_at'), 'converted_at')->groupBy('placement')
            ->selectRaw('placement, COUNT(*) as total')->pluck('total', 'placement');

        $eventTypes = [
            'billable_impressions' => ['billable_impression'], 'hide_report' => ['hide', 'report'],
            'video_views' => ['video_start'], 'three_second_views' => ['three_second_view'],
            'completions' => ['completed_view'], 'watch_seconds' => ['video_watch'], 'clicks' => ['cta_click'],
        ];
        $events = $filter($adData->events(), 'created_at')->whereIn('event_type', array_merge(...array_values($eventTypes)))
            ->selectRaw('placement, event_type, COUNT(*) as total, SUM(watch_time_seconds) as seconds')
            ->groupBy('placement', 'event_type')->get()->toBase()->groupBy('placement')->map->keyBy('event_type');

        $placements = collect($adData->placement_flags ?: [])->merge($legacy->keys())->merge($served->keys())
            ->merge($viewers->keys())->merge($conversions->keys())->merge($events->keys())->filter()->unique();
        $placements = $placements->mapWithKeys(function ($placement) use ($served, $viewers, $conversions, $legacy, $events, $eventTypes, $window) {
            $data = $events->get($placement, collect());
            $counts = collect($eventTypes)->map(fn ($types) => (int) $data->only($types)->sum('total'))->all();
            $visible = $viewers->get($placement);
            $raw = $legacy->get($placement);
            $count = (int) ($window ? ($visible?->total ?? 0) : ($raw?->impressions ?? 0));
            $clicks = (int) ($window ? $counts['clicks'] : ($raw?->clicks ?? 0));
            $reach = (int) ($visible?->reach ?? $raw?->reach ?? 0);

            return [$placement => array_replace($counts, [
                'impressions' => $count, 'clicks' => $clicks, 'reach' => $reach,
                'served' => (int) $served->get($placement, 0), 'viewable_impressions' => (int) ($visible?->total ?? 0),
                'verified_conversions' => (int) $conversions->get($placement, 0),
                'frequency' => $reach ? round(($visible?->total ?? 0) / $reach, 2) : 0,
                'watch_seconds' => round((float) ($data->get('video_watch')?->seconds ?? 0), 1),
                'ctr' => $count ? round($clicks * 100 / $count, 2) : 0,
            ])];
        });

        $messenger = DB::table('ad_messenger_attributions')->where('ad_id', $adData->id);
        $opens = $filter(clone $messenger, 'opened_at')->count();
        $replies = $filter((clone $messenger)->join('messages', 'messages.id', '=', 'ad_messenger_attributions.first_message_id'),
            'messages.created_at')->count();
        $views = $window ? $placements->sum('viewable_impressions') : (int) $adData->views_count;
        $clicks = $window ? $placements->sum('clicks') : (int) $adData->clicks_count;

        return view('business::ads.show.index', [
            'adData' => $adData,
            'analyticsRange' => $range,
            'adAnalytics' => [
                'reach' => $window ? $viewable->distinct()->count('viewer_key') : $impressions->distinct()->count('fingerprint'),
                'ctr' => $views ? round($clicks * 100 / $views, 2) : 0,
                'cta_clicks' => $clicks, 'chat_opens' => $opens, 'first_ad_messages' => $replies,
                'placements' => $placements,
            ],
        ]);
    }

    public function destroy($adId)
    {
        $adData = me()->advertising()->findOrFail($adId);

        if ($adData->campaignRevision) {
            app(CampaignRevisions::class)->deleteWorkingCopy(me()->id, $adData);

            return redirect()->route('business.ads.show', $adData->campaignRevision->ad_id);
        }

        if ($adData->status === AdStatus::DRAFT) {
            app(\App\Services\Ad\CampaignDrafts::class)->delete(me()->id, $adData->id);

            return redirect()->route('business.ads.index', ['type' => 'draft']);
        }

        (new DeleteAdAction($adData))->execute();

        return redirect()->route('business.ads.index');
    }

    public function pause($adId)
    {
        DB::transaction(function () use ($adId) {
            $adData = me()->advertising()->lockForUpdate()->findOrFail($adId);
            if ($adData->status->isPublished()) {
                $adData->update(['status' => AdStatus::PAUSED, 'pause_reason' => null]);
            }
        }, 3);

        return redirect()->route('business.ads.show', $adId);
    }

    public function publish($adId)
    {
        $adData = me()->advertising()->findOrFail($adId);
        if ($adData->status->isPaused()) app(AdRewardService::class)->activate($adData);

        return redirect()->route('business.ads.show', $adId);
    }

    public function disableRenewal(int $adId, \App\Services\Ad\BangladeshAdRenewal $renewal)
    {
        $ad = me()->advertising()->campaigns()->excludeDraft()->findOrFail($adId);
        abort_unless($ad->billing_policy_version === \App\Services\Ad\BangladeshAdBudget::VERSION, 404);
        $renewal->disable($ad);

        return redirect()->route('business.ads.show', $ad);
    }
}
