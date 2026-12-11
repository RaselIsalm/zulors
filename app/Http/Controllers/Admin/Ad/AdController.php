<?php

namespace App\Http\Controllers\Admin\Ad;

use App\Models\Ad;
use App\Enums\Ad\AdEventType;
use App\Support\Views\Flash;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Actions\Ad\DeleteAdAction;
use App\Http\Controllers\Controller;
use App\Enums\Ad\CampaignStatus;
use App\Enums\Flash\FlashType;
use App\Services\Ad\CampaignLifecycle;
use App\Services\Ad\CampaignCreativeList;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class AdController extends Controller
{
    public function index(Request $request)
    {
        $legacy = $request->string('approval')->toString();
        $type = $request->string('type', match ($legacy) {
            'pending' => 'in_review',
            'rejected' => 'needs_attention',
            'approved' => 'approved',
            default => 'all',
        })->toString();
        $state = CampaignStatus::tryFrom($type);
        $search = trim($request->string('search')->substr(0, 120)->toString());
        $ads = Ad::query()->campaigns()->whereNull('draft_deleted_at')
            ->when($state && $state !== CampaignStatus::IN_REVIEW,
            fn ($query) => $query->where('campaign_status', $state))
            ->when($type === 'approved', fn ($query) => $query->approved())
            ->when($search !== '', function ($query) use ($search) {
                $term = '%'.$search.'%';
                $id = preg_match('/^#?(\d{1,18})$/D', $search, $match) ? (int) $match[1] : null;
                $query->where(fn ($rows) => $rows->where('campaign_name', 'like', $term)
                    ->orWhere('title', 'like', $term)
                    ->orWhereHas('user', function ($user) use ($term, $search) {
                        $user->where('username', 'like', $term)->orWhere(function ($name) use ($search) {
                            foreach (preg_split('/\s+/', $search, 5) as $part) {
                                $name->where(fn ($word) => $word->where('first_name', 'like', '%'.$part.'%')
                                    ->orWhere('last_name', 'like', '%'.$part.'%'));
                            }
                        });
                    })
                    ->when($id, fn ($ids) => $ids->orWhere('id', $id)));
            });

        $pending = $state === CampaignStatus::IN_REVIEW
            ? app(CampaignLifecycle::class)->pendingItems($ads)->orderBy('submitted_at')->orderBy('review_id')->orderBy('kind')->paginate(10)->withQueryString()
            : null;
        if ($pending && $pending->currentPage() > $pending->lastPage()) {
            $request->session()->keep(['campaignBulkResults']);

            return redirect()->route('admin.ads.index', ['type' => 'in_review', 'search' => $search, 'page' => $pending->lastPage()]);
        }
        $campaigns = $pending
            ? Ad::with('user')->whereKey($pending->pluck('ad_id')->unique()->values()->all())->get()->keyBy('id')
            : $ads->with(['user', 'media'])->withCount([
                'revisions as pending_updates_count' => fn ($query) => $query->where('state', 'submitted'),
                'events as reports_count' => fn ($query) => $query->where('event_type', AdEventType::REPORT->value),
                'creativeVariants as pending_variants_count' => fn ($query) => $query->where('state', 'pending'),
            ])->latest('id')->paginate(10)->withQueryString();

        return response()->view('admin::ads.index.index', [
            'ads' => $campaigns,
            'pending' => $pending,
            'filters' => ['search' => $search, 'type' => $state?->value ?? $type],
        ])->header('Cache-Control', 'private, no-store');
    }

    public function pending()
    {
        return response()->json(['count' => app(CampaignLifecycle::class)->pendingCount()])
            ->header('Cache-Control', 'private, no-store');
    }

    public function show(int $adId)
    {
        $adData = Ad::query()->campaigns()->whereNull('draft_deleted_at')->with(['user.wallet', 'media', 'reelsMedia'])->findOrFail($adId);

        return view('admin::ads.show.index', [
            'adData' => $adData,
            'preview' => $this->preview($adData),
            'walletSummary' => app(\App\Services\Ad\AdRewardService::class)->getWalletSummary($adData->user),
            'pendingUpdate' => $adData->revisions()->where('state', 'submitted')->with('draft.media')->first(),
            'pendingVariants' => config('ads.campaign_advanced') ? $adData->creativeVariants()->where('state', 'pending')->get() : collect(),
        ]);
    }

    private function preview(Ad $ad): array
    {
        $feed = Request::create('/', 'GET', ['placement' => 'feed']);
        $preview = \App\Http\Resources\Ad\AdResource::make($ad)->resolve($feed);
        unset($preview['click_url'], $preview['delivery_id']);
        $reelsItems = $ad->mediaForPlacement('reels');
        $reels = $reelsItems->first();

        return $preview + [
            'reels_media_type' => $reels?->type->value,
            'reels_media_url' => $reels?->source_url,
            'reels_thumbnail_url' => $reels?->thumbnail_url,
            'reels_metadata' => $reels?->metadata,
            'reels_items' => $reelsItems->map(CampaignCreativeList::presentation(...))->values()->all(),
            'sidebar_items' => $ad->mediaForPlacement('sidebar')->map(CampaignCreativeList::presentation(...))->values()->all(),
        ];
    }

    public function decideVariant(int $adId, int $variantId, Request $request)
    {
        abort_unless(config('ads.campaign_advanced'), 404);
        $data = $request->validate([
            'decision' => ['required', 'in:approved,rejected'],
            'reason' => ['required_if:decision,rejected', 'nullable', 'string', 'max:1000'],
        ]);
        DB::transaction(function () use ($adId, $variantId, $data) {
            $ad = Ad::campaigns()->excludeDraft()->lockForUpdate()->findOrFail($adId);
            $variant = \App\Models\CampaignCreativeVariant::query()->whereIn('campaign_ad_set_id', $ad->adSets()->select('id'))
                ->where('state', 'pending')->lockForUpdate()->findOrFail($variantId);
            $variant->update(['state' => $data['decision'], 'rejection_reason' => $data['reason'] ?? null]);
            $ad->recordCampaignActivity('variant_'.$data['decision'], $data['reason'] ?? null);
        }, 3);

        return back();
    }

    public function decideRevision(int $adId, int $revisionId, Request $request)
    {
        abort_unless(config('ads.campaign_revisions_enabled'), 404);
        $data = $request->validate([
            'decision' => ['required', 'in:approve,reject,request_changes'],
            'reason' => ['required_if:decision,reject,request_changes', 'nullable', 'string', 'max:1000'],
        ]);
        app(\App\Services\Ad\CampaignRevisions::class)->decide(
            $adId, $revisionId, $data['decision'] === 'approve' ? null : $data['reason'],
            $data['decision'] === 'request_changes',
        );

        return back();
    }

    public function destroy(int $adId)
    {
        $adData = Ad::excludeDraft()->findOrFail($adId);

        (new DeleteAdAction($adData))->execute();

        return redirect()->route('admin.ads.index')->with('flashMessage', (new Flash(content: __('admin/flash.ad.delete_success')))->get());
    }

    public function approve(int $adId, Request $request, CampaignLifecycle $campaigns)
    {
        $data = $request->validate(['version' => ['sometimes', 'string', 'size:64']]);
        $result = $campaigns->moderate($adId, 'approved', version: $data['version'] ?? null);
        $message = match (true) {
            $result === 'creative_unavailable' => __('admin/flash.ad.approval_blocked_creative'),
            Ad::query()->findOrFail($adId)->pause_reason === 'insufficient_funds' => __('admin/flash.ad.approve_waiting_for_funds'),
            default => __('admin/flash.ad.approve_success'),
        };

        return back()->with('flashMessage', (new Flash(content: $message,
            type: $result === 'creative_unavailable' ? FlashType::ERROR : FlashType::SUCCESS))->get());
    }

    public function bulkApprove(Request $request, CampaignLifecycle $campaigns)
    {
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:10'],
            'items.*' => ['required', 'array:id,version'],
            'items.*.id' => ['required', 'integer', 'min:1', 'distinct'],
            'items.*.version' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'search' => ['nullable', 'string', 'max:120'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $results = ['active' => 0, 'scheduled' => 0, 'waiting' => 0, 'items' => []];
        foreach ($data['items'] as $item) {
            $id = (int) $item['id'];
            try {
                $status = $campaigns->approveFromQueue($id, $item['version']);
            } catch (Throwable $exception) {
                if ($exception instanceof ModelNotFoundException && $exception->getModel() === Ad::class) {
                    $results['items'][] = ['id' => $id, 'kind' => 'skipped', 'reason' => __('Campaign is no longer available for review.')];
                } elseif ($exception instanceof HttpException && $exception->getStatusCode() === 409) {
                    $results['items'][] = ['id' => $id, 'kind' => 'skipped', 'reason' => __('Campaign changed or was already reviewed. Open Review to see its current state.')];
                } else {
                    report($exception);
                    $results['items'][] = ['id' => $id, 'kind' => 'failed', 'reason' => __('Approval could not be completed. Try again from Review.')];
                }
                continue;
            }

            if ($status === null) {
                $results['items'][] = ['id' => $id, 'kind' => 'skipped', 'reason' => __('Campaign creative is unavailable. It remains in Pending Approval.')];
                continue;
            }

            match ($status) {
                CampaignStatus::ACTIVE => $results['active']++,
                CampaignStatus::SCHEDULED => $results['scheduled']++,
                default => $results['waiting']++,
            };
        }

        return redirect()->route('admin.ads.index', [
            'type' => 'in_review',
            'search' => $data['search'] ?? null,
            'page' => $data['page'] ?? null,
        ])->with('campaignBulkResults', $results);
    }

    public function reject(int $adId, Request $request, CampaignLifecycle $campaigns)
    {
        $request->merge(['reason' => trim($request->string('reason')->toString())]);
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
            'decision' => ['sometimes', 'in:rejected,changes_requested'],
            'version' => ['sometimes', 'string', 'size:64'],
        ]);
        $decision = $data['decision'] ?? 'rejected';
        $campaigns->moderate($adId, $decision, $data['reason'], $data['version'] ?? null);
        $message = $decision === 'changes_requested'
            ? __('admin/flash.ad.changes_requested_success')
            : __('admin/flash.ad.reject_success');

        return back()->with('flashMessage', (new Flash(content: $message))->get());
    }

    public function control(int $adId, Request $request, CampaignLifecycle $campaigns)
    {
        $action = $request->validate(['action' => ['required', 'in:pause,resume,archive,restore']])['action'];
        $campaigns->control($adId, $action);

        return back();
    }
}
