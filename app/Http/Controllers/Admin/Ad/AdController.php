<?php

namespace App\Http\Controllers\Admin\Ad;

use App\Models\Ad;
use App\Enums\Ad\AdStatus;
use App\Enums\Ad\AdApproval;
use App\Support\Views\Flash;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Actions\Ad\DeleteAdAction;
use App\Http\Controllers\Controller;
use App\Services\Ad\AdRewardService;

class AdController extends Controller
{
    private $filters = [];

    public function index(Request $request)
    {
        $approval = $request->string('approval')->value;
        $approval = in_array($approval, array_column(AdApproval::cases(), 'value')) ? $approval : 'all';
        $this->filters = [
            'search' => $request->string('search')->value,
            'approval' => $approval,
        ];

        $ads = Ad::excludeDraft()
            ->withCount(['revisions as pending_updates_count' => fn ($q) => $q->where('state', 'submitted'),
                'events as reports_count' => fn ($q) => $q->where('event_type', 'report'),
                'creativeVariants as pending_variants_count' => fn ($q) => $q->where('state', 'pending')])
            ->when(($this->filters['approval'] != 'all'), function($query) {
            $approval = AdApproval::tryFrom($this->filters['approval']);
            $query->where(fn ($ads) => $ads->where('approval', $approval)
                ->when($approval === AdApproval::PENDING, fn ($pending) => $pending
                    ->orWhereHas('revisions', fn ($revisions) => $revisions->where('state', 'submitted'))
                    ->orWhereHas('creativeVariants', fn ($variants) => $variants->where('state', 'pending'))));
        })->when((! empty($this->filters['search'])), function ($query) {
            $query->where(function($query) {
                $query->where('title', 'like', "%{$this->filters['search']}%")
                    ->orWhere('content', 'like', "%{$this->filters['search']}%");
            });
        })->with(['user', 'media'])->latest('id')->paginate(10);

        return view('admin::ads.index.index', [
            'ads' => $ads,
            'filters' => $this->filters
        ]);
    }

    public function show(int $adId)
    {
        $adData = Ad::excludeDraft()->with(['user', 'media'])->findOrFail($adId);

        return view('admin::ads.show.index', [
            'adData' => $adData,
            'pendingUpdate' => $adData->revisions()->where('state', 'submitted')->with('draft.media')->first(),
            'pendingVariants' => config('ads.campaign_advanced') ? $adData->creativeVariants()->where('state', 'pending')->get() : collect(),
        ]);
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

    public function approve(int $adId)
    {
        app(AdRewardService::class)->activate(Ad::excludeDraft()->findOrFail($adId), approve: true);

        return back()->with('flashMessage', (new Flash(content: __('admin/flash.ad.approve_success')))->get());
    }

    public function reject(int $adId, Request $request)
    {
        $request->merge(['reason' => trim((string) $request->input('reason', ''))]);
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        DB::transaction(function () use ($adId, $data) {
            $adData = Ad::excludeDraft()->lockForUpdate()->findOrFail($adId);
            if ($adData->approval->isRejected()) return;
            abort_unless($adData->approval === AdApproval::PENDING, 409);
            $adData->update([
                'approval' => AdApproval::REJECTED,
                'status' => AdStatus::PAUSED,
                'rejection_reason' => trim((string) $data['reason']),
            ]);
            $adData->recordCampaignActivity('rejected', $adData->rejection_reason);
        }, 3);

        return back()->with('flashMessage', (new Flash(content: __('admin/flash.ad.reject_success')))->get());
    }
}
