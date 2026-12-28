<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PostEngagementCutover extends Command
{
    protected $signature = 'posts:engagement-cutover';
    protected $description = 'Preserve historical counters before enabling visibility verified post views (idempotent).';

    public function handle(): int
    {
        $count = DB::table('posts')->whereNull('views_verified_since')->update([
            'historical_views' => DB::raw('views_count'), 'views_verified_since' => now(),
        ]);
        $this->info("Initialized {$count} post view baselines.");
        return self::SUCCESS;
    }
}
