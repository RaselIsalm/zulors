<?php

namespace Tests\Feature;

use App\Services\Timeline\FeedSeenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FeedPolicyOperationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_summary_exclusion_does_not_truncate_after_900_posts(): void
    {
        foreach (array_chunk(range(1, 1001), 200) as $ids) {
            DB::table('feed_seen_summaries')->insert(array_map(fn ($id) => [
                'user_id' => 42, 'post_id' => $id, 'last_seen_at' => now()->subHours(23), 'exposures_count' => 1,
            ], $ids));
        }
        $this->assertCount(1001, app(FeedSeenService::class)->recentIds(42));
        $this->travel(2)->hours();
        $this->assertSame([], app(FeedSeenService::class)->recentIds(42));
    }

    public function test_retention_dry_run_and_apply_are_bounded_and_preserve_recent_history(): void
    {
        foreach (range(1, 4) as $id) {
            DB::table('feed_seen_summaries')->insert(['user_id' => 42, 'post_id' => $id,
                'last_seen_at' => $id === 4 ? now() : now()->subDays(31), 'exposures_count' => 1]);
            DB::table('feed_exposures')->insert(['user_id' => 42, 'post_id' => $id,
                'exposure_key' => (string) $id, 'occurred_at' => $id === 4 ? now() : now()->subDays(8)]);
        }
        $this->artisan('feed:prune-seen --limit=2')->assertSuccessful();
        $this->assertDatabaseCount('feed_seen_summaries', 4);
        $this->artisan('feed:prune-seen --apply --limit=2')->assertSuccessful();
        $this->assertDatabaseCount('feed_seen_summaries', 2);
        $this->assertDatabaseCount('feed_exposures', 2);
        $this->assertDatabaseHas('feed_seen_summaries', ['post_id' => 4]);
    }
}
