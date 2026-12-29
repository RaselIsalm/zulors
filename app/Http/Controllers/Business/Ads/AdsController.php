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
use App\Enums\Ad\AdEventType;
use App\Enums\Ad\CampaignStatus;
use App\Services\Ad\CampaignLifecycle;
use App\Services\Ad\FixedViewCampaignBudget;
use App\Services\Ad\BangladeshAdBudget;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Services\Ad\CampaignRevisions;
use App\Models\Ad;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class AdsController extends Controller
{
    private const FILTERS = ['all', 'active', 'archived', 'draft', 'review', 'scheduled', 'attention', 'paused', 'completed', 'deleted'];

    public function index(Request $request)
    {
        $type = match ($request->input('type', 'all')) {
            'in_review' => 'review',
            'needs_attention' => 'attention',
            default => $request->input('type', 'all'),
        };
        $type = in_array($type, self::FILTERS, true) ? $type : 'all';
        $search = trim($request->string('q')->substr(0, 120)->toString());
        $campaigns = me()->advertising()->campaigns();
        $campaignCounts = $this->campaignCounts(clone $campaigns, $search);
        $draftCount = $campaignCounts['draft'];

        $request->attributes->set('campaignDraftCount', $draftCount);

        $ads = (clone $campaigns)->with(['media', 'sourcePost.media', 'reelsMedia', 'creativePublication', 'promotedProduct.media'])
            ->withCount(['revisions as working_updates_count' => fn ($q) => $q->where('state', 'draft'),
                'revisions as pending_updates_count' => fn ($q) => $q->where('state', 'submitted')]);
        $this->applyCampaignFilter($ads, $type);
        $this->applyCampaignSearch($ads, $search);

        return view('business::ads.index.index', [
            'type' => $type,
            'adsList' => $ads->orderByRaw('COALESCE(last_edited_at, created_at) DESC')->latest('id')->paginate(10),
            'draftCount' => $draftCount,
            'campaignCounts' => $campaignCounts,
        ]);
    }

    private function campaignCounts($campaigns, string $search): array
    {
        $allStatuses = $this->applyCampaignSearch((clone $campaigns)->whereNull('draft_deleted_at'), $search)
            ->selectRaw('campaign_status, COUNT(*) as aggregate')->groupBy('campaign_status')->pluck('aggregate', 'campaign_status');
        $visibleStatuses = $this->applyCampaignSearch((clone $campaigns)->whereNull('draft_deleted_at')->whereNull('archived_at'), $search)
            ->selectRaw('campaign_status, COUNT(*) as aggregate')->groupBy('campaign_status')->pluck('aggregate', 'campaign_status');
        $drafts = $this->applyCampaignSearch((clone $campaigns)->whereNull('archived_at')->savedDrafts(), $search)->count();
        $deleted = $this->applyCampaignSearch((clone $campaigns)->whereNull('archived_at')
            ->where('status', AdStatus::DRAFT)->where('draft_deleted_at', '>', now()->subDays(7)), $search)->count();

        return [
            'all' => (int) $allStatuses->sum(),
            'active' => (int) $visibleStatuses->get(CampaignStatus::ACTIVE->value, 0),
            'draft' => (int) $drafts,
            'review' => (int) $visibleStatuses->get(CampaignStatus::IN_REVIEW->value, 0),
            'archived' => (int) $allStatuses->get(CampaignStatus::ARCHIVED->value, 0),
            'scheduled' => (int) $visibleStatuses->get(CampaignStatus::SCHEDULED->value, 0),
            'paused' => (int) $visibleStatuses->get(CampaignStatus::PAUSED->value, 0),
            'completed' => (int) $visibleStatuses->get(CampaignStatus::COMPLETED->value, 0),
            'attention' => (int) $visibleStatuses->get(CampaignStatus::NEEDS_ATTENTION->value, 0),
            'deleted' => (int) $deleted,
        ];
    }

    private function applyCampaignFilter($query, string $type)
    {
        if ($type !== 'deleted') $query->whereNull('draft_deleted_at');
        if (! in_array($type, ['all', 'archived'], true)) $query->whereNull('archived_at');

        return match ($type) {
            'deleted' => $query->where('status', AdStatus::DRAFT)->where('draft_deleted_at', '>', now()->subDays(7)),
            'review' => $query->where('campaign_status', CampaignStatus::IN_REVIEW),
            'attention' => $query->where('campaign_status', CampaignStatus::NEEDS_ATTENTION),
            'draft' => $query->savedDrafts(),
            'active', 'scheduled', 'paused', 'completed', 'archived' => $query->where('campaign_status', $type),
            default => $query,
        };
    }

    private function applyCampaignSearch($query, string $search)
    {
        if ($search === '') return $query;

        $id = preg_match('/^#?([0-9]{1,18})$/D', $search, $match) ? (int) $match[1] : null;
        [$generatedName, $generatedDate] = array_pad(explode(' — ', $search, 2), 2, null);
        $objectives = collect(__('business/ads.form.objectives'))->filter(fn ($label) =>
            str_contains(mb_strtolower($label.' '.__('Campaign')), mb_strtolower($generatedName)))->keys()->all();
        $generatedDay = null;
        if ($generatedDate && preg_match('/^\d{2} [a-z]{3} \d{4}$/iD', $generatedDate)) {
            try {
                $generatedDay = \Illuminate\Support\Carbon::createFromFormat('!d M Y', $generatedDate, config('app.timezone', 'UTC'))->utc();
            } catch (\InvalidArgumentException) {
                $objectives = [];
            }
        } elseif ($generatedDate) {
            $objectives = [];
        }

        return $query->where(fn ($q) => $q->where('campaign_name', 'like', '%'.$search.'%')
            ->orWhere('title', 'like', '%'.$search.'%')
            ->when($id !== null, fn ($ids) => $ids->orWhere('id', $id))
            ->when($objectives, fn ($names) => $names->orWhere(fn ($generated) => $generated->whereNull('campaign_name')
                ->where('status', AdStatus::DRAFT)
                ->when($generatedDay, fn ($day) => $day->where('created_at', '>=', $generatedDay)
                    ->where('created_at', '<', $generatedDay->copy()->addDay()))
                ->where(fn ($objective) => $objective->whereIn('builder_payload->form->objective', $objectives)
                    ->orWhere(fn ($fallback) => $fallback->whereNull('builder_payload->form->objective')->where(fn ($legacy) => $legacy
                        ->whereIn('objective', $objectives)->when(in_array('traffic', $objectives, true), fn ($default) => $default->orWhereNull('objective'))))))));
    }

    public function create(Request $request)
    {
        $startedAt = hrtime(true);
        $token = $request->string('draft_session')->toString();
        if (\Illuminate\Support\Str::isUuid($token)) {
            $draft = me()->advertising()->savedDrafts()->where('creation_token', $token)->first();
            if ($draft) return redirect()->route('business.ads.edit', $draft);
        }

        return $this->editorResponse($request, 'business::ads.create', [], $startedAt);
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

    public function edit(Request $request, $adId)
    {
        $startedAt = hrtime(true);
        $adData = me()->advertising()->whereNull('draft_deleted_at')->with(['media', 'campaignRevision'])->findOrFail($adId);
        $adData->setRelation('user', me());
        if ($adData->campaign_status === CampaignStatus::IN_REVIEW || $adData->archived_at) {
            return redirect()->route('business.ads.show', $adData);
        }
        if ($adData->campaignRevision) {
            abort_unless(config('ads.campaign_revisions_enabled') && $adData->campaignRevision->state === 'draft', 404);
        } elseif (config('ads.campaign_revisions_enabled') && $adData->approval === AdApproval::APPROVED
            && $adData->status !== AdStatus::DRAFT) {
            $working = $adData->revisions()->where('state', 'draft')->first();
            if ($working) return redirect()->route('business.ads.edit', $working->draft_ad_id);

            $lastUpdate = $adData->revisions()->latest('id')->first();

            return $this->editorResponse($request, 'business::ads.revise', compact('adData', 'lastUpdate'), $startedAt);
        }

        return $this->editorResponse($request, 'business::ads.edit', compact('adData'), $startedAt);
    }

    private function editorResponse(Request $request, string $view, array $data, int $startedAt)
    {
        $editorShell = $request->headers->get('X-Business-Shell') === '1';
        $renderStartedAt = hrtime(true);
        $response = response()->view($view, $data + compact('editorShell'));
        $response->setVary('X-Business-Shell', false);
        $elapsed = static fn (int $from, int $to) => (int) round(($to - $from) / 1_000_000);

        return $response->header('Cache-Control', 'private, no-store')
            ->header('Server-Timing', sprintf('editor-load;dur=%d, editor-render;dur=%d',
                $elapsed($startedAt, $renderStartedAt), $elapsed($renderStartedAt, hrtime(true))));
    }

    public function updateDraft(Request $request, int $adId, \App\Services\Ad\AdBuilderPersistence $builder)
    {
        $ad = me()->advertising()->whereNull('draft_deleted_at')->where('status', AdStatus::DRAFT)->findOrFail($adId);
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

        return $this->listActionResponse($request, 'draft', __('Campaign renamed.'));
    }

    private function listActionResponse(Request $request, string $fallback, string $message)
    {
        if ($request->expectsJson()) return response()->json(['message' => $message]);

        $context = $request->validate([
            'type' => ['nullable', \Illuminate\Validation\Rule::in(self::FILTERS)],
            'q' => ['nullable', 'string', 'max:120'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        return redirect()->route('business.ads.index', array_filter($context + ['type' => $fallback]))
            ->with('campaign-action', $message);
    }

    public function restoreDraft(Request $request, int $adId)
    {
        DB::transaction(function () use ($adId) {
            $draft = me()->advertising()->campaigns()->where('status', AdStatus::DRAFT)
                ->where('draft_deleted_at', '>', now()->subDays(7))->lockForUpdate()->findOrFail($adId);
            $draft->update(['draft_deleted_at' => null, 'last_edited_at' => now()]);
            $draft->recordCampaignActivity('draft_restored');
        });

        return $this->listActionResponse($request, 'deleted', __('Draft restored.'));
    }

    public function archive(Request $request, int $adId)
    {
        app(CampaignLifecycle::class)->control($adId, 'archive', me()->id);

        return $this->listActionResponse($request, 'archived', __('Campaign archived.'));
    }

    public function restoreArchived(Request $request, int $adId)
    {
        app(CampaignLifecycle::class)->control($adId, 'restore', me()->id);

        return $this->listActionResponse($request, 'archived', __('Campaign restored.'));
    }

    public function duplicate(Request $request, int $adId)
    {
        abort_unless(config('ads.campaign_draft_writes_enabled'), 503);
        $token = $request->validate(['creation_token' => ['required', 'uuid']])['creation_token'];
        $copy = app(\App\Services\Ad\CampaignDrafts::class)->duplicate(me()->id, $adId, $token);

        return redirect()->route('business.ads.edit', $copy);
    }

    public function restorePost(Request $request, int $adId)
    {
        abort_unless(config('post_engagement.lifecycle'), 404);
        $ad = me()->advertising()->findOrFail($adId);
        $post = $ad->source_post_id ? $ad->sourcePost : $ad->engagementPost;
        abort_unless($post && $post->user_id === me()->id, 404);
        app(\App\Services\Ad\CampaignPostLifecycle::class)->restore($post);
        return redirect()->route('business.ads.show', $ad)->with('message', __('Post restored. Resume the campaign when ready.'));
    }

    public function show(Request $request, int $adId)
    {
        $adData = me()->advertising()->excludeDraft()->with(['media', 'promotedProduct.media'])->findOrFail($adId);
        $partialFunding = FixedViewCampaignBudget::usesPartialFunding($adData);
        $resumeBlockedByFunds = ! $partialFunding && $adData->pause_reason === 'insufficient_funds'
            && FixedViewCampaignBudget::applies($adData)
            && FixedViewCampaignBudget::fundingShortfall($adData, me()->load('wallet')) > 0;
        $deposit = null;
        $depositId = $request->query('deposit');
        if (is_string($depositId) && \Illuminate\Support\Str::isUuid($depositId)) {
            $deposit = me()->payments()->where('payment_uuid', $depositId)
                ->where('metadata->campaign_id', $adData->id)->first();
        }
        $range = $request->validate([
            'from' => ['nullable', 'required_with:to', 'date_format:Y-m-d'],
            'to' => ['nullable', 'required_with:from', 'date_format:Y-m-d', 'after_or_equal:from'],
            'format' => ['nullable', 'in:csv'],
        ]);
        $fixedView = \App\Services\Ad\FixedViewCampaignBudget::applies($adData);
        $zone = $fixedView ? 'UTC' : BangladeshAdBudget::ZONE;
        $window = isset($range['from'], $range['to']) ? [
            \Illuminate\Support\Carbon::parse($range['from'], $zone)->startOfDay()->utc(),
            \Illuminate\Support\Carbon::parse($range['to'], $zone)->addDay()->startOfDay()->utc(),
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
            'billable_impressions' => AdEventType::values(AdEventType::BILLABLE_IMPRESSION),
            'hide_report' => AdEventType::values(AdEventType::HIDE, AdEventType::REPORT),
            'video_views' => AdEventType::values(AdEventType::VIDEO_START),
            'three_second_views' => AdEventType::values(AdEventType::THREE_SECOND_VIEW),
            'completions' => AdEventType::values(AdEventType::COMPLETED_VIEW),
            'watch_seconds' => AdEventType::values(AdEventType::VIDEO_WATCH),
            'clicks' => AdEventType::values(AdEventType::CTA_CLICK),
            'landing_visits' => $adData->promoted_product_id ? AdEventType::values(AdEventType::LANDING_VISIT) : [],
        ];
        $events = $filter($adData->events(), 'created_at')->whereIn('event_type', array_merge(...array_values($eventTypes)))
            ->selectRaw('placement, event_type, COUNT(*) as total, SUM(watch_time_seconds) as seconds,
                SUM(CASE WHEN charged_cents > 0 THEN 1 ELSE 0 END) as billable_events')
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
                'reported_conversions' => (int) $conversions->get($placement, 0),
                'billable_clicks' => (int) ($data->get(AdEventType::CTA_CLICK->value)?->billable_events ?? 0),
                'frequency' => $reach ? round(($visible?->total ?? 0) / $reach, 2) : 0,
                'watch_seconds' => round((float) ($data->get(AdEventType::VIDEO_WATCH->value)?->seconds ?? 0), 1),
                'ctr' => $count ? round($clicks * 100 / $count, 2) : 0,
            ])];
        });

        $messenger = DB::table('ad_messenger_attributions')->where('ad_id', $adData->id);
        $opens = $filter(clone $messenger, 'opened_at')->count();
        $replies = $filter((clone $messenger)->join('messages', 'messages.id', '=', 'ad_messenger_attributions.first_message_id'),
            'messages.created_at')->count();
        $day = static fn (string $column): string => $fixedView ? "DATE($column)"
            : (DB::connection()->getDriverName() === 'sqlite'
                ? "date($column, '+6 hours')" : "DATE(DATE_ADD($column, INTERVAL 6 HOUR))");
        $dailyViews = (clone $viewable)->selectRaw($day('viewable_at').' as day, COUNT(*) as total')
            ->groupBy('day')->pluck('total', 'day');
        $dailyClicks = $filter($adData->events()->where('event_type', AdEventType::CTA_CLICK->value), 'created_at')
            ->selectRaw($day('created_at').' as day, COUNT(*) as total')->groupBy('day')->pluck('total', 'day');
        $dailySpend = (clone $viewable)->whereNotNull('charged_cents')
            ->selectRaw($day('viewable_at').' as day, SUM(charged_cents) as total')->groupBy('day')->pluck('total', 'day');
        if ($fixedView || $adData->billing_policy_version === BangladeshAdBudget::VERSION) {
            $dailySpend = DB::table('ad_daily_spend')->where('ad_id', $adData->id)
                ->when($window, fn ($query) => $query->whereBetween('day', [$range['from'], $range['to']]))
                ->pluck('spent_cents', 'day');
        }
        $days = $dailyViews->keys()->merge($dailyClicks->keys())->merge($dailySpend->keys())->unique()->sort()->values();
        $daily = $days->map(fn ($date) => [
            'day' => $date,
            'views' => (int) $dailyViews->get($date, 0),
            'clicks' => (int) $dailyClicks->get($date, 0),
            'spend' => $dailySpend->has($date) ? number_format($dailySpend->get($date) / 100, 2, '.', '') : null,
        ]);
        $views = $window ? $daily->sum('views') : (int) $adData->views_count;
        $clicks = $window ? $placements->sum('clicks') : (int) $adData->clicks_count;
        $reach = $fixedView || $window ? $viewable->distinct()->count('viewer_key') : $impressions->distinct()->count('fingerprint');
        $outcomes = \App\Services\Ad\CampaignOutcome::count($adData, [
            'reach' => $reach, 'clicks' => $clicks, 'landing_visits' => $placements->sum('landing_visits'),
            'engaged_viewers' => config('campaign_delivery.enabled') ? (app(\App\Services\Ad\CampaignGoalMetrics::class)->engaged([$adData->id],$window[0]??now()->subDays(14),$window[1]??null)[$adData->id]??0) : 0,
            'first_messages' => $replies, 'leads' => $adData->events()->where('event_type', AdEventType::LEAD->value)->count(),
        ]);

        if (($range['format'] ?? null) === 'csv') {
            return response()->streamDownload(function () use ($daily, $zone, $adData) {
                $stream = fopen('php://output', 'w');
                fputcsv($stream, ["Date ($zone)", 'Viewable impressions', 'CTA clicks', 'Recorded spend', ...(config('campaign_delivery.enabled') ? ['Verified unique reach','Verified engaged viewers'] : [])], escape: '');
                foreach ($daily as $row) fputcsv($stream, $row, escape: '');
                fclose($stream);
            }, 'campaign-'.$adData->id.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        return view('business::ads.show.index', [
            'adData' => $adData,
            'resumeBlockedByFunds' => $resumeBlockedByFunds,
            'partialFunding' => $partialFunding,
            'campaignDeposit' => $deposit,
            'deliveryQuality' => config('campaign_delivery.enabled') ? app(\App\Services\Ad\CampaignGoalMetrics::class)->summary($adData,$window) : null,
            'analyticsRange' => $range,
            'analyticsDays' => $daily,
            'analyticsTimezone' => $zone,
            'campaignActivity' => DB::table('ad_campaign_activity')->where('ad_id', $adData->id)->latest('id')->limit(50)->get(),
            'recordedSpend' => $dailySpend->isEmpty() ? null : $dailySpend->sum() / 100,
            'adAnalytics' => [
                'reach' => $reach,
                'ctr' => $views ? round($clicks * 100 / $views, 2) : 0,
                'outcomes' => $outcomes,
                'cost_per_outcome' => $outcomes && ($fixedView || $dailySpend->isNotEmpty())
                    ? $dailySpend->sum() / 100 / $outcomes : null,
                'views' => $views,
                'cta_clicks' => $clicks, 'chat_opens' => $opens, 'first_ad_messages' => $replies,
                'leads' => $adData->events()->where('event_type', AdEventType::LEAD->value)->count(),
                'landing_visits' => $placements->sum('landing_visits'),
                'placements' => $placements,
                'creatives' => app(\App\Services\Ad\CampaignCreativeAnalytics::class)->forCampaign($adData, $window),
            ],
        ]);
    }

    public function leads(Request $request, int $adId)
    {
        $adData = me()->advertising()->campaigns()->excludeDraft()->where('objective', 'lead')->findOrFail($adId);
        $leads = $adData->leads()->latest('id');

        if ($request->query('format') === 'csv') {
            return response()->streamDownload(function () use ($leads) {
                $stream = fopen('php://output', 'w');
                fputcsv($stream, ['Name', 'Email', 'Phone', 'Consent recorded (UTC)'], escape: '');
                $leads->reorder('id')->chunk(500, function ($rows) use ($stream) {
                    foreach ($rows as $lead) {
                        fputcsv($stream, [
                            $this->safeCsvCell($lead->name), $this->safeCsvCell($lead->email),
                            $this->safeCsvCell($lead->phone), $lead->consented_at?->utc()->toIso8601String(),
                        ], escape: '');
                    }
                });
                fclose($stream);
            }, 'campaign-'.$adData->id.'-leads.csv', [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Cache-Control' => 'private, no-store',
            ]);
        }

        return response()->view('business::ads.leads', [
            'adData' => $adData,
            'leads' => $leads->paginate(50)->withQueryString(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function deleteLeads(int $adId)
    {
        $adData = me()->advertising()->campaigns()->excludeDraft()->where('objective', 'lead')->findOrFail($adId);
        $adData->leads()->delete();

        return redirect()->route('business.ads.leads', $adData)->with('campaign-action', __('Lead details deleted. Aggregate campaign reporting is retained.'));
    }

    private function safeCsvCell(?string $value): string
    {
        $value = (string) $value;

        return preg_match('/\A[\x20\t\r]*[=+@-]/', $value) ? "'".$value : $value;
    }

    public function destroy(Request $request, $adId)
    {
        $adData = me()->advertising()->findOrFail($adId);

        if ($adData->campaignRevision) {
            app(CampaignRevisions::class)->deleteWorkingCopy(me()->id, $adData);

            return redirect()->route('business.ads.show', $adData->campaignRevision->ad_id);
        }

        if ($adData->status === AdStatus::DRAFT) {
            DB::transaction(function () use ($adId) {
                $draft = me()->advertising()->campaigns()->where('status', AdStatus::DRAFT)
                    ->lockForUpdate()->findOrFail($adId);
                abort_if($draft->creative_submitted_at, 409);
                if (! $draft->draft_deleted_at) {
                    $draft->update(['draft_deleted_at' => now()]);
                    $draft->recordCampaignActivity('draft_deleted');
                }
            }, 3);

            return $this->listActionResponse($request, 'draft', __('Draft moved to Recently deleted.'));
        }

        return $this->archive($request, (int) $adId);
    }

    public function pause($adId)
    {
        app(CampaignLifecycle::class)->control($adId, 'pause', me()->id);

        return redirect()->route('business.ads.show', $adId);
    }

    public function publish($adId)
    {
        $state = app(CampaignLifecycle::class)->control($adId, 'resume', me()->id);
        $adData = me()->advertising()->campaigns()->excludeDraft()->findOrFail($adId);

        return redirect()->route('business.ads.show', $adId)->with('campaign-action', match (true) {
            $state === CampaignStatus::ACTIVE => __('Campaign resumed.'),
            $state === CampaignStatus::SCHEDULED => __('Campaign scheduled.'),
            FixedViewCampaignBudget::usesPartialFunding($adData) && $state === CampaignStatus::COMPLETED
                => __('This campaign has ended or reached its spending limit.'),
            $adData->pause_reason === 'insufficient_funds' => FixedViewCampaignBudget::usesPartialFunding($adData)
                ? __('Your campaign is paused because there are not enough funds. Add funds, then select Resume.')
                : __('Add enough ad funds to cover the remaining campaign budget before resuming.'),
            default => __('Campaign was not resumed. Resolve the delivery issue before trying again.'),
        });
    }

    public function disableRenewal(int $adId, \App\Services\Ad\BangladeshAdRenewal $renewal)
    {
        $ad = me()->advertising()->campaigns()->excludeDraft()->findOrFail($adId);
        abort_unless($ad->billing_policy_version === BangladeshAdBudget::VERSION, 404);
        $renewal->disable($ad);

        return redirect()->route('business.ads.show', $ad);
    }
}
