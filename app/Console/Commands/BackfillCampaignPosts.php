<?php

namespace App\Console\Commands;

use App\Enums\Ad\AdApproval;
use App\Enums\Ad\AdStatus;
use App\Models\Ad;
use App\Services\Ad\CampaignPost;
use Illuminate\Console\Command;

class BackfillCampaignPosts extends Command
{
    protected $signature = 'ads:backfill-posts';
    protected $description = 'Attach real publications to approved creative campaigns that have no post.';

    public function handle(CampaignPost $posts): int
    {
        $count = 0;
        Ad::query()->campaigns()->where('source_type', '!=', 'post')->whereNull('source_post_id')->whereNull('engagement_post_id')
            ->where('approval', AdApproval::APPROVED)->where('status', '!=', AdStatus::DRAFT)
            ->eachById(function (Ad $ad) use ($posts, &$count) {
                if ($posts->ensure($ad)) $count++;
            });
        $this->info("Attached real posts to {$count} campaigns.");
        return self::SUCCESS;
    }
}
