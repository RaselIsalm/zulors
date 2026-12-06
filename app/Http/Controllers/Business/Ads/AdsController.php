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
use App\Http\Controllers\Controller;
use App\Services\Ad\AdRewardService;
use App\Services\Ad\CampaignRevisions;
use App\Models\Ad;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class AdsController extends Controller
{
    private const FILTERS = ['all', 'active', 'archived', 'draft', 'review', 'scheduled', 'attention', 'paused', 'completed', 'deleted'];

    public function index(Request $request)
    {
        $type = $request->input('type', 'all');
        $type = in_array($type, self::FILTERS, true) ? $type : 'all';
        $ads = me()->advertising()->campaigns()->with(['media', 'sourcePost.media', 'reelsMedia', 'creativePublication', 'promotedProduct.media'])
            ->withCount(['revisions as working_updates_count' => fn ($q) => $q->where('state', 'draft'),
                'revisions as pending_updates_count' => fn ($q) => $q->where('state', 'submitted')]);
        $draftCount = (clone $ads)->savedDrafts()->count();

        $request->attributes->set('campaignDraftCount', $draftCount);

        if ($type !== 'deleted') $ads->whereNull('draft_deleted_at');
        if (! in_array($type, ['all', 'archived'], true)) $ads->whereNull('archived_at');

        match ($type) {
            'deleted' => $ads->where('status', AdStatus::DRAFT)->where('draft_deleted_at', '>', now()->subDays(7)),
            'paused' => $ads->where('status', AdStatus::PAUSED),
            'completed' => $ads->where(fn ($q) => $q->where('status', AdStatus::COMPLETED)
                ->orWhere(fn ($live) => $live->where('status', AdStatus::PUBLISHED)->where('approval', AdApproval::APPROVED)
                    ->where(fn ($ended) => $ended->where('end_at', '<=', now())->orWhereColumn('spent_budget', '>=', 'total_budget')))),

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
                ->orWhereIn('pause_reason', ['insufficient_funds', 'schedule_expired', 'delivery_unavailable', 'unsupported_currency', 'product_unavailable'])
                ->orWhere(fn ($products) => $products->whereNotNull('promoted_product_id')
                    ->whereDoesntHave('promotedProduct', fn ($product) => $product->listable()))
                ->orWhereHas('creativePublication', fn ($upload) => $upload->whereIn('status', ['failed', 'cancelled']))),
            'archived' => $ads->whereNotNull('archived_at'),
            default => null,
        };

        $search = trim($request->string('q')->substr(0, 120)->toString());
        if ($search !== '') {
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
            $ads->where(fn ($q) => $q->where('campaign_name', 'like', '%'.$search.'%')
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

        return view('business::ads.index.index', [
            'type' => $type,
            'adsList' => $ads->orderByRaw('COALESCE(last_edited_at, created_at) DESC')->latest('id')->paginate(10),
            'draftCount' => $draftCount,
        ]);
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
        if ($adData->campaignRevision) {
            abort_unless(config('ads.campaign_revisions_enabled') && $adData->campaignRevision->state === 'draft', 404);
        } elseif (config('ads.campaign_revisions_enabled') && $adData->approval === AdApproval::APPROVED
            && $adData->status !== AdStatus::DRAFT) {
            $working = $adData->revisions()->where('state', 'draft')->first();
            if ($working) return redirect()->route('business.ads.edit', $working->draft_ad_id);

            $lastUpdate = $adData->revisions()->latest('id')->first();

            return response()->view('business::ads.revise', compact('adData', 'lastUpdate'))->header('Cache-Control', 'private, no-store');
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
        DB::transaction(function () use ($adId) {
            $ad = me()->advertising()->campaigns()->excludeDraft()->lockForUpdate()->findOrFail($adId);
            if ($ad->archived_at) return;

            $ad->update(['archived_at' => now(), ...($ad->status->isPublished() ? ['status' => AdStatus::PAUSED] : [])]);
            $ad->recordCampaignActivity('archived');
        }, 3);

        return $this->listActionResponse($request, 'archived', __('Campaign archived.'));
    }

    public function restoreArchived(Request $request, int $adId)
    {
        DB::transaction(function () use ($adId) {
            $ad = me()->advertising()->campaigns()->excludeDraft()->lockForUpdate()->findOrFail($adId);
            if ($ad->archived_at) {
                $ad->update(['archived_at' => null]);
                $ad->recordCampaignActivity('restored');
            }
        }, 3);

        return $this->listActionResponse($request, 'archived', __('Campaign restored.'));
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
        $adData = me()->advertising()->excludeDraft()->with(['media', 'promotedProduct.media'])->findOrFail($adId);
        $range = $request->validate([
            'from' => ['nullable', 'required_with:to', 'date_format:Y-m-d'],
            'to' => ['nullable', 'required_with:from', 'date_format:Y-m-d', 'after_or_equal:from'],
            'format' => ['nullable', 'in:csv'],
        ]);
        $zone = \App\Services\Ad\BangladeshAdBudget::ZONE;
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
            'billable_impressions' => ['billable_impression'], 'hide_report' => ['hide', 'report'],
            'video_views' => ['video_start'], 'three_second_views' => ['three_second_view'],
            'completions' => ['completed_view'], 'watch_seconds' => ['video_watch'], 'clicks' => ['cta_click'],
            'landing_visits' => $adData->promoted_product_id ? ['landing_visit'] : [],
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
                'reported_conversions' => (int) $conversions->get($placement, 0),
                'frequency' => $reach ? round(($visible?->total ?? 0) / $reach, 2) : 0,
                'watch_seconds' => round((float) ($data->get('video_watch')?->seconds ?? 0), 1),
                'ctr' => $count ? round($clicks * 100 / $count, 2) : 0,
            ])];
        });

        $messenger = DB::table('ad_messenger_attributions')->where('ad_id', $adData->id);
        $opens = $filter(clone $messenger, 'opened_at')->count();
        $replies = $filter((clone $messenger)->join('messages', 'messages.id', '=', 'ad_messenger_attributions.first_message_id'),
            'messages.created_at')->count();
        $day = static fn (string $column): string => DB::connection()->getDriverName() === 'sqlite'
            ? "date($column, '+6 hours')" : "DATE(DATE_ADD($column, INTERVAL 6 HOUR))";
        $dailyViews = (clone $viewable)->selectRaw($day('viewable_at').' as day, COUNT(*) as total')
            ->groupBy('day')->pluck('total', 'day');
        $dailyClicks = $filter($adData->events()->where('event_type', 'cta_click'), 'created_at')
            ->selectRaw($day('created_at').' as day, COUNT(*) as total')->groupBy('day')->pluck('total', 'day');
        $dailySpend = (clone $viewable)->whereNotNull('charged_cents')
            ->selectRaw($day('viewable_at').' as day, SUM(charged_cents) as total')->groupBy('day')->pluck('total', 'day');
        if ($adData->billing_policy_version === \App\Services\Ad\BangladeshAdBudget::VERSION) {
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

        if (($range['format'] ?? null) === 'csv') {
            return response()->streamDownload(function () use ($daily) {
                $stream = fopen('php://output', 'w');
                fputcsv($stream, ['Date (Asia/Dhaka)', 'Viewable impressions', 'CTA clicks', 'Recorded spend'], escape: '');
                foreach ($daily as $row) fputcsv($stream, $row, escape: '');
                fclose($stream);
            }, 'campaign-'.$adData->id.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        return view('business::ads.show.index', [
            'adData' => $adData,
            'analyticsRange' => $range,
            'analyticsDays' => $daily,
            'campaignActivity' => DB::table('ad_campaign_activity')->where('ad_id', $adData->id)->latest('id')->limit(50)->get(),
            'recordedSpend' => $dailySpend->isEmpty() ? null : $dailySpend->sum() / 100,
            'adAnalytics' => [
                'reach' => $window ? $viewable->distinct()->count('viewer_key') : $impressions->distinct()->count('fingerprint'),
                'ctr' => $views ? round($clicks * 100 / $views, 2) : 0,
                'views' => $views,
                'cta_clicks' => $clicks, 'chat_opens' => $opens, 'first_ad_messages' => $replies,
                'landing_visits' => $placements->sum('landing_visits'),
                'placements' => $placements,
                'creatives' => app(\App\Services\Ad\CampaignCreativeAnalytics::class)->forCampaign($adData, $window),
            ],
        ]);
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
        DB::transaction(function () use ($adId) {
            $adData = me()->advertising()->lockForUpdate()->findOrFail($adId);
            if ($adData->status->isPublished()) {
                $adData->update(['status' => AdStatus::PAUSED, 'pause_reason' => null]);
                $adData->recordCampaignActivity('paused');
            }
        }, 3);

        return redirect()->route('business.ads.show', $adId);
    }

    public function publish($adId)
    {
        $adData = me()->advertising()->findOrFail($adId);
        if ($adData->status->isPaused() && ! $adData->archived_at && $adData->isSourceAvailable()) {
            app(AdRewardService::class)->activate($adData);
        }
        $adData->refresh();

        return redirect()->route('business.ads.show', $adId)->with('campaign-action',
            $adData->status->isPublished() ? __('Campaign resumed.') : __('Campaign remains paused. Check its delivery status.'));
    }

    public function disableRenewal(int $adId, \App\Services\Ad\BangladeshAdRenewal $renewal)
    {
        $ad = me()->advertising()->campaigns()->excludeDraft()->findOrFail($adId);
        abort_unless($ad->billing_policy_version === \App\Services\Ad\BangladeshAdBudget::VERSION, 404);
        $renewal->disable($ad);

        return redirect()->route('business.ads.show', $ad);
    }
}
