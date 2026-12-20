<?php

namespace Tests\Feature;

use Closure;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\AdBuilderFixtures;
use Tests\TestCase;

class CreatorReviewMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_partial_migration_resumes_without_losing_rejection_records(): void
    {
        $creator = AdBuilderFixtures::createUser('migration-retry-creator');
        $id = DB::table('creator_view_rejections')->insertGetId([
            'creator_id' => $creator->id, 'content_type' => 'post', 'content_id' => 1,
            'reason_code' => 'below_image_threshold', 'occurred_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        Schema::table('creator_view_rejections', function (Blueprint $table): void {
            $table->dropIndex('creator_rejection_content_time_idx');
        });
        foreach (['creator_earning_adjustments', 'creator_earning_appeals', 'creator_traffic_flags', 'creator_post_interactions'] as $table) {
            Schema::drop($table);
        }

        $migration = require database_path('migrations/2026_12_21_000001_create_creator_review_and_attribution_tables.php');
        $migration->up();
        $indexes = Schema::getIndexes('creator_view_rejections');
        $migration->up();

        $this->assertDatabaseHas('creator_view_rejections', ['id' => $id, 'creator_id' => $creator->id]);
        $this->assertTrue(Schema::hasIndex('creator_view_rejections', ['content_type', 'content_id', 'occurred_at']));
        $this->assertSame($indexes, Schema::getIndexes('creator_view_rejections'));
        foreach (['creator_earning_adjustments', 'creator_earning_appeals', 'creator_traffic_flags', 'creator_post_interactions'] as $table) {
            $this->assertTrue(Schema::hasTable($table));
        }
    }

    public function test_mysql_ddl_uses_identifiers_within_the_server_limit(): void
    {
        $connection = new class(null) extends MySqlConnection {
            public function getServerVersion(): string
            {
                return '8.4.0';
            }
        };
        $connection->useDefaultSchemaGrammar();
        $original = Schema::getFacadeRoot();
        $statements = [];
        Schema::shouldReceive('hasTable')->times(5)->andReturnFalse();
        Schema::shouldReceive('hasIndex')->times(4)->andReturnTrue();
        Schema::shouldReceive('create')->times(5)->andReturnUsing(function (string $table, Closure $definition) use ($connection, &$statements): void {
            $blueprint = new Blueprint($connection, $table);
            $blueprint->create();
            $definition($blueprint);
            array_push($statements, ...$blueprint->toSql());
        });
        try {
            (require database_path('migrations/2026_12_21_000001_create_creator_review_and_attribution_tables.php'))->up();
        } finally {
            Schema::swap($original);
        }

        $this->assertNotEmpty($statements);
        $identifiers = [];
        foreach ($statements as $statement) {
            preg_match_all('/`([^`]+)`/', $statement, $matches);
            array_push($identifiers, ...$matches[1]);
        }
        $this->assertContains('creator_rejection_content_time_idx', $identifiers);
        foreach ($identifiers as $identifier) {
            $this->assertLessThanOrEqual(64, strlen($identifier), $identifier);
        }
    }
}
