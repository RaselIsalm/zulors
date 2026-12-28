<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ClassifyFeedTestContent extends Command
{
    protected $signature = 'feed:classify-test-content {--apply : Apply the user-approved .test account classification}';
    protected $description = 'Inventory or classify confirmed test accounts and their posts without deleting content.';

    public function handle(): int
    {
        $users = DB::table('users')->whereRaw('LOWER(email) LIKE ?', ['%.test']);
        $ids = (clone $users)->pluck('id');
        $posts = DB::table('posts')->whereIn('user_id', $ids);
        $this->line(json_encode(['accounts' => $ids->count(), 'posts' => (clone $posts)->count(),
            'apply' => (bool) $this->option('apply')]));
        if (!$this->option('apply')) return self::SUCCESS;
        // Idempotent batches keep live transactions bounded. No public counts are reset.
        foreach ($ids->chunk(200) as $batch) {
            DB::transaction(function () use ($batch) {
                DB::table('users')->whereIn('id', $batch)->update(['is_feed_test_account' => true]);
                DB::table('posts')->whereIn('user_id', $batch)->update(['feed_origin' => 'synthetic']);
            });
        }
        return self::SUCCESS;
    }
}
