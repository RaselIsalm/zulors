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
            ->withCount(['revisions as pending_updates_count' => fn ($q) => $q->where('state', 'submitted')])
            ->when(($this->filters['approval'] != 'all'), function($query) {
            $approval = AdApproval::tryFrom($this->filters['approval']);
            $query->where(fn ($ads) => $ads->where('approval', $approval)
                ->when($approval === AdApproval::PENDING, fn ($pending) => $pending
                    ->orWhereHas('revisions', fn ($revisions) => $revisions->where('state', 'submitted'))));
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
        ]);
    }

    public function decideRevision(int $adId, int $revisionId, Request $request)
    {
        abort_unless(config('ads.campaign_revisions_enabled'), 404);
        $data = $request->validate([
            'decision' => ['required', 'in:approve,reject'],
            'reason' => ['required_if:decision,reject', 'nullable', 'string', 'max:1000'],
        ]);
        app(\App\Services\Ad\CampaignRevisions::class)->decide(
            $adId, $revisionId, $data['decision'] === 'reject' ? $data['reason'] : null,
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
        DB::transaction(function () use ($adId, $request) {
            $adData = Ad::excludeDraft()->lockForUpdate()->findOrFail($adId);
            if ($adData->approval->isRejected()) return;
            abort_unless($adData->approval === AdApproval::PENDING, 409);
            $adData->update([
                'approval' => AdApproval::REJECTED,
                'status' => AdStatus::PAUSED,
                'rejection_reason' => $request->string('reason')->trim()->limit(1000)->value() ?: null,
            ]);
        }, 3);

        return back()->with('flashMessage', (new Flash(content: __('admin/flash.ad.reject_success')))->get());
    }
}
