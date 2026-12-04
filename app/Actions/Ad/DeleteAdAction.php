<?php

namespace App\Actions\Ad;

use App\Actions\Media\DeleteMediaAction;
use App\Models\Ad;
use App\Services\Ad\CampaignRevisions;
use Illuminate\Support\Facades\DB;

class DeleteAdAction
{
    public function __construct(private Ad $adData) {}

    public function execute(): void
    {
        DB::transaction(function () {
            $ad = Ad::query()->lockForUpdate()->findOrFail($this->adData->id);
            (new RefundUnusedAdBudgetAction($ad))->execute();
            app(CampaignRevisions::class)->purge($ad->id);

            foreach ($ad->media as $media) {
                $media->deleteQuietly();
                DB::afterCommit(fn () => (new DeleteMediaAction($media))->execute());
            }
            $ad->delete();
        });
    }
}
