<?php

namespace App\Services\Ad;

use App\Actions\Media\DeleteMediaAction;
use App\Enums\Ad\AdApproval;
use App\Enums\Ad\AdStatus;
use App\Models\Ad;
use App\Models\AdRevision;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

class CampaignRevisions
{
    public function start(int $ownerId, int $id): Ad
    {
        return $this->withCopiedFiles(function (array &$files) use ($ownerId, $id) {
            $ad = Ad::campaigns()->where('user_id', $ownerId)->excludeDraft()
                ->where('approval', AdApproval::APPROVED)->lockForUpdate()->findOrFail($id);
            $working = $ad->revisions()->where('state', 'draft')->first();
            if ($working) {
                return $working->draft;
            }

            $source = $ad->revisions()->whereIn('state', ['submitted', 'rejected'])->latest('id')->first()?->draft;
            if (! $source || $ad->revisions()->where('state', 'approved')->where('id', '>', $source->campaignRevision->id)->exists()) {
                $source = $ad;
            }

            $draft = Ad::create($source->only(CampaignDrafts::SETTINGS) + $source->only([
                'start_at', 'end_at', 'campaign_name',
            ]) + [
                'user_id' => $ownerId,
                'status' => AdStatus::DRAFT,
                'last_edited_at' => now(),
            ]);

            foreach ($source->media as $media) {
                if ($source->isPostSourced() && $media->id !== (int) $source->reels_media_id) continue;
                $asset = $media->replicate(['mediaable_id', 'mediaable_type'])->getAttributes();
                $asset['metadata'] = $media->metadata;
                $new = $draft->media()->create(app(CampaignDrafts::class)->copyAsset($asset, $files));
                if ($media->id === (int) $source->reels_media_id) {
                    $draft->update(['reels_media_id' => $new->id]);
                }
            }
            $ad->revisions()->create([
                'draft_ad_id' => $draft->id,
                'state' => 'draft',
                'base_version' => $source->campaignRevision?->state === 'submitted' ? null : $this->version($ad),
            ]);

            return $draft;
        });
    }

    public function submit(AdRevision $revision, int $ownerId, callable $save): bool
    {
        return $this->withCopiedFiles(function (array &$files) use ($revision, $ownerId, $save) {
            $ad = Ad::where('user_id', $ownerId)->lockForUpdate()->findOrFail($revision->ad_id);
            $revision = $ad->revisions()->whereKey($revision->id)->where('state', 'draft')->lockForUpdate()->firstOrFail();
            if ($ad->revisions()->where('state', 'submitted')->exists()) {
                throw ValidationException::withMessages(['save' => __('Wait for the previous update to finish review.')]);
            }

            if ($revision->base_version && ! hash_equals($revision->base_version, $this->version($ad))) {
                throw ValidationException::withMessages(['save' => __('business/ads.builder.conflict')]);
            }

            if (! $save()) {
                return false;
            }

            $draft = $revision->draft;
            if ((float) $draft->total_budget !== (float) $ad->total_budget) {
                throw ValidationException::withMessages(['formData.total_budget' => __('business/ads.form.budget_edit')]);
            }
            if ($draft->isPostSourced()) {
                $post = $draft->sourcePost()->where('user_id', $ownerId)->lockForUpdate()->first();
                if (! $post || ! $draft->isSourceAvailable()) {
                    throw ValidationException::withMessages(['save' => __('The selected post is no longer available.')]);
                }
                $media = $post->media()->orderBy('id')->get();
                $primary = $media->first();
                $snapshot = $primary?->type->isImage() ? AdImageGallery::images($media) : $media->take(1);
                foreach ($snapshot as $asset) {
                    $attributes = $asset->replicate(['mediaable_id', 'mediaable_type'])->getAttributes();
                    $attributes['metadata'] = $asset->metadata;
                    $draft->media()->create(app(CampaignDrafts::class)->copyAsset($attributes, $files));
                }
                $draft->update(['reviewed_post_snapshot' => true]);
            }
            $revision->update(['state' => 'submitted', 'base_version' => $revision->base_version ?? $this->version($ad)]);
            $ad->recordCampaignActivity('update_submitted');

            return true;
        });
    }

    public function decide(int $adId, int $revisionId, ?string $rejection, bool $changesRequested = false): void
    {
        DB::transaction(function () use ($adId, $revisionId, $rejection, $changesRequested) {
            $ad = Ad::campaigns()->excludeDraft()->lockForUpdate()->findOrFail($adId);
            $revision = $ad->revisions()->where('state', 'submitted')->lockForUpdate()->findOrFail($revisionId);
            $draft = Ad::query()->lockForUpdate()->findOrFail($revision->draft_ad_id);
            if ($rejection !== null) {
                $revision->update(['state' => 'rejected', 'rejection_reason' => $rejection]);
                $ad->recordCampaignActivity($changesRequested ? 'changes_requested' : 'update_rejected', $rejection);

                return;
            }
            if ($ad->approval !== AdApproval::APPROVED || ! hash_equals($revision->base_version, $this->version($ad))
                || ! $draft->isSourceAvailable() || $draft->end_at?->isPast()) {
                throw ValidationException::withMessages(['revision' => __('This update is no longer eligible. Reject it so the advertiser can correct and resubmit it.')]);
            }

            $obsolete = $ad->media()->get();
            foreach ($obsolete as $media) {
                $media->deleteQuietly();
                DB::afterCommit(fn () => (new DeleteMediaAction($media))->execute());
            }
            $draft->media()->update(['mediaable_id' => $ad->id]);
            $ad->update($draft->only(array_merge(CampaignDrafts::SETTINGS, [
                'start_at', 'end_at', 'reels_media_id', 'campaign_name', 'reviewed_post_snapshot',
            ])) + ['last_edited_at' => now()]);
            $revision->update(['state' => 'approved']);
            $ad->recordCampaignActivity('update_approved');
        });
    }

    public function deleteWorkingCopy(int $ownerId, Ad $draft): void
    {
        DB::transaction(function () use ($ownerId, $draft) {
            $link = $draft->campaignRevision;
            Ad::where('user_id', $ownerId)->lockForUpdate()->findOrFail($link->ad_id);
            $link = AdRevision::where('state', 'draft')->lockForUpdate()->findOrFail($link->id);
            $link->update(['state' => 'discarded']);
            app(CampaignDrafts::class)->delete($ownerId, $draft->id);
        });
    }

    public function purge(int $adId): void
    {
        $ad = Ad::query()->lockForUpdate()->findOrFail($adId);
        foreach ($ad->revisions()->with('draft')->get() as $revision) {
            if ($revision->draft) app(CampaignDrafts::class)->delete($ad->user_id, $revision->draft->id);
            $revision->delete();
        }
    }

    private function version(Ad $ad): string
    {
        return hash('sha256', json_encode([
            $ad->only(array_merge(CampaignDrafts::SETTINGS, ['start_at', 'end_at', 'campaign_name', 'reels_media_id'])),
            $ad->media()->orderBy('id')->pluck('id')->all(),
        ], JSON_THROW_ON_ERROR));
    }

    private function withCopiedFiles(callable $action): mixed
    {
        $files = [];

        try {
            return DB::transaction(function () use ($action, &$files) {
                return $action($files);
            });
        } catch (Throwable $error) {
            foreach ($files as [$disk, $path]) {
                try {
                    Storage::disk($disk)->delete($path);
                } catch (Throwable $cleanupError) {
                    report($cleanupError);
                }
            }
            throw $error;
        }
    }
}
