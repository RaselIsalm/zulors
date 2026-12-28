<?php

namespace App\Console\Commands;

use App\Models\Post;
use App\Services\Reaction\PostReactionMemberships;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class BackfillPostReactionMemberships extends Command
{
    protected $signature = 'reactions:backfill-people {--force : Reconcile already indexed posts too}';
    protected $description = 'Rebuild searchable Post reaction memberships without changing reactions';

    public function handle(PostReactionMemberships $index): int
    {
        $count = 0;
        Post::query()->when(! $this->option('force'), fn ($q) => $q->whereNull('reaction_memberships_ready_at'))
            ->select('id')->chunkById(100, function ($posts) use ($index, &$count) {
                foreach ($posts as $item) {
                    DB::transaction(function () use ($item, $index) {
                        $post = Post::whereKey($item->id)->lockForUpdate()->first();
                        if ($post) $index->rebuild($post);
                    }, 3);
                    $count++;
                }
            });
        $this->info("Indexed {$count} posts.");
        return self::SUCCESS;
    }
}
