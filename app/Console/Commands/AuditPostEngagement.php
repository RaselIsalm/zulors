<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class AuditPostEngagement extends Command
{
    protected $signature = 'posts:engagement-audit';
    protected $description = 'Report missing campaign posts and stalled attribution without altering data.';
    public function handle(): int
    {
        $missing = DB::table('ads')->whereNotNull('engagement_initialized_at')->whereNull('engagement_post_id')->count();
        $stalled = DB::table('post_campaign_outbox')->whereNull('processed_at')->where('attempts', '>=', 8)->count();
        $pending = DB::table('post_campaign_outbox')->whereNull('processed_at')->count();
        $this->line(json_encode(['missing_initialized_posts' => $missing, 'pending_attributions' => $pending, 'exhausted_attributions' => $stalled]));
        return $missing || $stalled ? self::FAILURE : self::SUCCESS;
    }
}
