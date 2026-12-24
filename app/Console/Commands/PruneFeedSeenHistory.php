<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PruneFeedSeenHistory extends Command
{
    protected $signature = 'feed:prune-seen {--apply} {--limit=10000}';
    protected $description = 'Bounded retention for exposure receipts; per-user seen summaries are permanent.';

    public function handle(): int
    {
        $limit = max(1, min(10000, (int) $this->option('limit')));
        $counts = [];
        foreach (['feed_exposures' => ['occurred_at', 7]] as $table => [$column, $days]) {
            $query = DB::table($table)->where($column, '<', now()->subDays($days));
            $counts[$table] = $this->option('apply') ? $query->limit($limit)->delete() : $query->count();
        }
        $this->line(json_encode(['apply' => (bool) $this->option('apply'), 'rows' => $counts]));
        return self::SUCCESS;
    }
}
