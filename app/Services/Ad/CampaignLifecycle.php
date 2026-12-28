<?php

namespace App\Services\Ad;

use App\Enums\Ad\AdApproval;
use App\Enums\Ad\AdStatus;
use App\Enums\Ad\CampaignStatus;
use App\Models\Ad;
use App\Notifications\Business\CampaignReviewDecision;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class CampaignLifecycle
{
    public function __construct(private AdRewardService $funds) {}

    public function pendingCount(): int
    {
        return $this->pendingItems(Ad::query()->campaigns()->whereNull('draft_deleted_at'))->count();
    }

    public function pendingItems(Builder $campaigns): \Illuminate\Database\Query\Builder
    {
        $campaigns = (clone $campaigns)->whereNull('archived_at')->select('id');
        $submissions = DB::table('ads')->whereIn('id', $campaigns)->where('campaign_status', CampaignStatus::IN_REVIEW)
            ->selectRaw("id as ad_id, id as review_id, 'campaign' as kind, updated_at as submitted_at");
        $updates = DB::table('ad_revisions')->whereIn('ad_id', $campaigns)->where('state', 'submitted')
            ->selectRaw("ad_id, id as review_id, 'update' as kind, updated_at as submitted_at");
        $items = $submissions->unionAll($updates);
        if (config('ads.campaign_advanced')) {
            $items->unionAll(DB::table('campaign_creative_variants as variants')
                ->join('campaign_ad_sets as sets', 'sets.id', '=', 'variants.campaign_ad_set_id')
                ->whereIn('sets.ad_id', $campaigns)->where('variants.state', 'pending')
                ->selectRaw("sets.ad_id, variants.id as review_id, 'variant' as kind, variants.updated_at as submitted_at"));
        }

        return DB::query()->fromSub($items, 'pending');
    }

    public function moderate(int $id, string $decision, ?string $reason = null, ?string $version = null): string
    {
        return $this->decide($id, $decision, $reason, $version)['decision'];
    }

    public function approveFromQueue(int $id, string $version): ?CampaignStatus
    {
        $result = $this->decide($id, 'approved', null, $version, leaveUnavailableInReview: true);

        return $result['decision'] === 'approved' ? $result['status'] : null;
    }

    /** @return array{decision: string, status: CampaignStatus} */
    private function decide(int $id, string $decision, ?string $reason, ?string $version, bool $leaveUnavailableInReview = false): array
    {
        return DB::transaction(function () use ($id, $decision, $reason, $version, $leaveUnavailableInReview) {
            $ad = Ad::query()->campaigns()->whereNull('draft_deleted_at')->lockForUpdate()->findOrFail($id);
            abort_unless($ad->campaign_status === CampaignStatus::IN_REVIEW, 409);
            abort_if($version && ! hash_equals($ad->reviewSubmissionVersion(), $version), 409,
                __('Reopen the campaign to review the latest submission.'));

            if ($decision === 'approved') {
                if (! $this->hasEligibleCreative($ad)) {
                    if ($leaveUnavailableInReview) {
                        return ['decision' => 'creative_unavailable', 'status' => $ad->campaign_status];
                    }

                    $ad->update(['status' => AdStatus::PAUSED, 'approval' => AdApproval::REJECTED,
                        'pause_reason' => 'creative_unavailable', 'rejection_reason' => __('Replace the unavailable campaign creative and submit again.')]);
                    $ad->recordCampaignActivity('changes_requested', $ad->rejection_reason);
                    $ad->user->notify(new CampaignReviewDecision($ad, 'changes_requested', $ad->rejection_reason));
                    return ['decision' => 'creative_unavailable', 'status' => $ad->campaign_status];
                }
                $this->funds->activate($ad, approve: true);
                $ad->refresh()->update(['approved_by' => auth()->id(), 'approved_at' => now()]);
            } else {
                $ad->update([
                    'approval' => AdApproval::REJECTED,
                    'status' => AdStatus::PAUSED,
                    'rejection_reason' => $reason,
                ]);
                $ad->recordCampaignActivity($decision, $reason);
            }

            $notification = $decision === 'approved' && FixedViewCampaignBudget::applies($ad)
                && $ad->pause_reason === 'insufficient_funds' ? 'approved_funding_required' : $decision;
            $ad->user->notify(new CampaignReviewDecision($ad, $notification, $reason));

            return ['decision' => $decision, 'status' => $ad->campaign_status];
        }, 3);
    }

    public function control(int $id, string $action, ?int $ownerId = null): CampaignStatus
    {
        return DB::transaction(function () use ($id, $action, $ownerId) {
            $ad = Ad::query()->campaigns()->excludeDraft()
                ->when($ownerId !== null, fn ($query) => $query->where('user_id', $ownerId))
                ->lockForUpdate()->findOrFail($id);
            $state = $ad->campaign_status;

            if ($action === 'pause' && (in_array($state, [CampaignStatus::ACTIVE, CampaignStatus::SCHEDULED], true)
                || ($ownerId === null && $state === CampaignStatus::PAUSED && $ad->pause_reason !== 'admin_pause'))) {
                $ad->update(['status' => AdStatus::PAUSED, 'pause_reason' => $ownerId === null ? 'admin_pause' : null]);
                $ad->recordCampaignActivity('paused', $ad->pause_reason);
            }

            if ($action === 'resume' && in_array($state, [CampaignStatus::PAUSED, CampaignStatus::NEEDS_ATTENTION], true)
                && $ad->approval === AdApproval::APPROVED) {
                abort_if($ownerId !== null && $ad->pause_reason === 'admin_pause', 403);
                $wallet = \App\Models\Wallet::query()->where('user_id', $ad->user_id)->first();
                if ($wallet && ($wallet->payment_review_required || (int) $wallet->payment_hold_cents > 0)) {
                    $ad->update(['status' => AdStatus::PAUSED, 'pause_reason' => 'payment_review']);
                    return $ad->refresh()->campaign_status;
                }
                if ($this->hasEligibleCreative($ad)) {
                    $this->funds->activate($ad);
                } else {
                    $ad->update(['pause_reason' => 'creative_unavailable']);
                }
            }

            if ($action === 'archive' && $state !== CampaignStatus::ARCHIVED) {
                if ($ad->approval === AdApproval::APPROVED) $this->funds->refundUnusedAdBudget($ad);
                $ad->update([
                    'archived_at' => now(),
                    'status' => $state === CampaignStatus::COMPLETED ? AdStatus::COMPLETED : AdStatus::PAUSED,
                    'renew_once' => false,
                ]);
                $ad->recordCampaignActivity('archived');
            }

            if ($action === 'restore' && $state === CampaignStatus::ARCHIVED) {
                $ad->update(['archived_at' => null]);
                $ad->recordCampaignActivity('restored');
            }

            return $ad->refresh()->campaign_status;
        }, 3);
    }

    public function hasEligibleCreative(Ad $ad): bool
    {
        if (config('post_engagement.lifecycle') && ($ad->pause_reason === 'post_unavailable'
            || ($ad->engagement_initialized_at && ! $ad->engagement_post_id))) return false;

        if ($ad->source_type === 'creative' && ! $ad->promoted_product_id
            && ! $ad->displayMedia()?->status->isProcessed()) return false;

        if (filled($ad->cta_type) && $ad->cta_type !== 'NO_BUTTON'
            && $ad->destination_type !== AdMessenger::DESTINATION
            && blank(app(AdDestinationResolver::class)->resolve($ad))) return false;

        return collect($ad->placement_flags ?: ['sidebar'])
            ->every(fn (string $placement) => $ad->isSourceAvailableForPlacement($placement));
    }

    public function reconcile(): void
    {
        Ad::query()->campaigns()->approved()->whereNull('archived_at')
            ->where(function (Builder $query) {
                $query->whereIn('campaign_status', [CampaignStatus::ACTIVE, CampaignStatus::SCHEDULED])
                    ->orWhere(function (Builder $expired) {
                        $expired->whereNotIn('campaign_status', [CampaignStatus::DRAFT, CampaignStatus::IN_REVIEW])
                            ->where('end_at', '<=', now())->whereNull('funding_metadata->settled_at');
                    })->orWhere(function (Builder $completed) {
                        $completed->where('campaign_status', CampaignStatus::COMPLETED)
                            ->whereNotNull('funding_metadata')->whereNull('funding_metadata->settled_at');
                    });
            })->select('id')->eachById(function (Ad $candidate) {
                DB::transaction(function () use ($candidate) {
                    $ad = Ad::query()->whereNull('archived_at')->approved()->lockForUpdate()->find($candidate->id);
                    if (! $ad) return;

                    $next = CampaignStatus::fromCampaign($ad);
                    if ($next === CampaignStatus::COMPLETED || (FixedViewCampaignBudget::usesPartialFunding($ad)
                        && FixedViewCampaignBudget::remaining($ad) < FixedViewCampaignBudget::rateCents($ad))) {
                        $this->funds->refundUnusedAdBudget($ad);
                        if ($ad->status !== AdStatus::COMPLETED) {
                            $ad->update(['status' => AdStatus::COMPLETED, 'pause_reason' => null]);
                            $ad->recordCampaignActivity('completed');
                        }
                    } elseif (in_array($next, [CampaignStatus::ACTIVE, CampaignStatus::SCHEDULED], true)
                        && ! $this->hasEligibleCreative($ad)) {
                        $ad->update(['status' => AdStatus::PAUSED, 'pause_reason' => 'creative_unavailable']);
                        $ad->recordCampaignActivity('delivery_blocked', $ad->pause_reason);
                    } elseif ($next === CampaignStatus::ACTIVE && FixedViewCampaignBudget::applies($ad)
                        && app(FixedViewCampaignBudget::class)->blockReason($ad, 0, now()) === 'payment_review') {
                        $ad->update(['status' => AdStatus::PAUSED, 'pause_reason' => 'payment_review']);
                        $ad->recordCampaignActivity('delivery_blocked', 'payment_review');
                    } elseif ($next === CampaignStatus::ACTIVE && FixedViewCampaignBudget::applies($ad)
                        && app(FixedViewCampaignBudget::class)->blockReason($ad, 0, now()) === 'insufficient_funds') {
                        if (FixedViewCampaignBudget::usesPartialFunding($ad)) {
                            $this->funds->refundUnusedAdBudget($ad);
                        }
                        $ad->update(['status' => AdStatus::PAUSED, 'pause_reason' => 'insufficient_funds']);
                        $ad->recordCampaignActivity('delivery_blocked', 'insufficient_funds');
                    } elseif ($ad->campaign_status !== $next) {
                        $ad->save();
                        $ad->recordCampaignActivity($next->value);
                    }
                }, 3);
            });
    }
}
