<?php

namespace Tests\Feature;

use App\Enums\Post\{PostStatus, PostType};
use App\Enums\Story\{StoryPrivacy, StoryStatus, StoryType};
use App\Enums\User\{PrivacyPermit, UserStatus};
use App\Models\{Block, Follow, Post, Story, User};
use App\Services\Reaction\{PostReactionMemberships, ReactionService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Notification, Queue};
use Illuminate\Support\Str;
use Tests\TestCase;

class PostReactionPeopleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake(); Notification::fake();
        config(['filesystems.disks.reactionavatars' => ['driver' => 'local', 'root' => storage_path('framework/testing/avatars'), 'url' => 'https://avatars.example.test']]);
    }

    public function test_identity_search_filters_and_cursor_cover_the_whole_list_without_duplicates(): void
    {
        $viewer = $this->user('viewer'); $one = $this->user('one'); $two = $this->user('two'); $three = $this->user('three');
        $two->update(['first_name' => 'Nadia', 'last_name' => 'Rahman', 'avatar' => 'avatars/nadia.jpg', 'avatar_disk' => 'reactionavatars']);
        $post = $this->createPost($viewer);
        $this->reactors($post, '1f44d', [$one->id, $two->id, $three->id]);
        $this->reactors($post, '1f525', [$one->id]);
        $this->actingAs($viewer);
        $first = $this->getJson($this->url($post).'?limit=1')->assertOk()->assertJsonPath('meta.people_count', 3);
        $this->assertSame([$one->id], array_column($first->json('data'), 'id'));
        $cursor = $first->json('meta.next_cursor');
        $this->getJson($this->url($post).'?limit=1&cursor='.urlencode($cursor))->assertOk()->assertJsonPath('data.0.id', $two->id);
        $this->getJson($this->url($post).'?q=Nadia%20Rahman')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.avatar_url', $two->avatar_url);
        $this->getJson($this->url($post).'?q=@three')->assertOk()->assertJsonPath('data.0.id', $three->id);
        $this->getJson($this->url($post).'?reaction=1f525')->assertOk()->assertJsonCount(1, 'data')->assertJsonCount(2, 'data.0.reactions');
        $this->getJson($this->url($post).'?q=%25')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($this->url($post).'?q=other&cursor='.urlencode($cursor))->assertStatus(422);
        $this->getJson($this->url($post).'?limit=51')->assertStatus(422);
    }

    public function test_access_permissions_story_audience_and_test_totals_are_separate(): void
    {
        $viewer = $this->user('viewer'); $author = $this->user('author'); $allowed = $this->user('allowed');
        $denied = $this->user('denied'); $requested = $this->user('requested'); $blocked = $this->user('blocked'); $inactive = $this->user('inactive');
        $post = $this->createPost($author);
        $this->reactors($post, '1f44d', [$viewer->id, $allowed->id, $denied->id, $requested->id, $blocked->id, $inactive->id]);
        foreach ([$allowed, $denied] as $user) Follow::create(['follower_id' => $viewer->id, 'following_id' => $user->id, 'status' => 'following']);
        Follow::create(['follower_id' => $viewer->id, 'following_id' => $requested->id, 'status' => 'requested']);
        $denied->permitSettings()->update(['direct_messages' => PrivacyPermit::NOBODY]);
        Block::create(['blocker_id' => $blocked->id, 'blocked_id' => $viewer->id]);
        $inactive->update(['status' => UserStatus::BLOCKED]);
        $post->forceFill(['auto_test_reaction_users' => ['1f525' => [$this->user('test-only')->id]]])->saveQuietly();
        $this->story($allowed, StoryPrivacy::FOLLOWERS);
        $this->story($requested, StoryPrivacy::FOLLOWERS);
        $this->story($denied, StoryPrivacy::SELECTED_USERS);
        $rows = $this->actingAs($viewer)->getJson($this->url($post))->assertOk()->assertJsonPath('meta.people_count', 4)
            ->assertJsonPath('meta.test_count', 1)->json('data');
        $rows = collect($rows)->keyBy('id');
        $this->assertGreaterThan(0, $rows[$allowed->id]['relationship']['observed_at']);
        $this->assertTrue($rows[$allowed->id]['permissions']['can_message']);
        $this->assertNotNull($rows[$allowed->id]['story']);
        foreach ([$viewer, $denied, $requested] as $user) $this->assertFalse($rows[$user->id]['permissions']['can_message']);
        $this->assertNull($rows[$requested->id]['story']); $this->assertNull($rows[$denied->id]['story']);
        Block::create(['blocker_id' => $viewer->id, 'blocked_id' => $author->id]);
        $this->getJson($this->url($post))->assertNotFound();
    }

    public function test_reaction_writes_keep_memberships_consistent_and_backfill_is_repeatable(): void
    {
        $viewer = $this->user('viewer'); $other = $this->user('other'); $post = $this->createPost($viewer);
        $reaction = $this->reactors($post, '1f44d', [$other->id]);
        DB::table('post_reaction_memberships')->delete();
        $post->forceFill(['reaction_memberships_ready_at' => null])->saveQuietly();
        $this->artisan('reactions:backfill-people')->assertSuccessful();
        $this->artisan('reactions:backfill-people', ['--force' => true])->assertSuccessful();
        $this->assertDatabaseCount('post_reaction_memberships', 1);
        $this->actingAs($viewer);
        foreach (['1f525', '1f44d', '1f44d'] as $emoji) {
            app(ReactionService::class)->setUserId($viewer->id)->setReactable($post)->setUnifiable($emoji)->handleReaction();
        }
        $this->assertDatabaseCount('post_reaction_memberships', 1);
        $reaction->refresh()->update(['users' => [$other->id, $viewer->id], 'reactions_count' => 2]);
        $this->assertDatabaseCount('post_reaction_memberships', 2);
        $reaction->refresh()->update(['users' => [$other->id], 'reactions_count' => 1]);
        $this->assertDatabaseCount('post_reaction_memberships', 1);
        $reaction->delete();
        $this->assertDatabaseCount('post_reaction_memberships', 0);
    }

    public function test_auth_readiness_feature_switch_and_unavailable_posts(): void
    {
        $viewer = $this->user('viewer'); $post = $this->createPost($viewer);
        $post->forceFill(['reaction_memberships_ready_at' => null])->saveQuietly();
        $this->getJson($this->url($post))->assertUnauthorized();
        $this->actingAs($viewer)->getJson($this->url($post))->assertStatus(503);
        app(PostReactionMemberships::class)->rebuild($post);
        $this->getJson($this->url($post))->assertOk()->assertJsonCount(0, 'data');
        config(['post.reactions.people_list_enabled' => false]);
        $this->getJson($this->url($post))->assertNotFound();
        config(['post.reactions.people_list_enabled' => true]);
        $post->update(['status' => PostStatus::DRAFT]);
        $this->getJson($this->url($post))->assertNotFound();
    }

    public function test_real_follow_endpoint_refreshes_message_permission_and_respects_pending_approval(): void
    {
        $viewer = $this->user('viewer'); $target = $this->user('target'); $post = $this->createPost($viewer);
        $this->reactors($post, '1f44d', [$target->id]);
        $this->actingAs($viewer)->getJson($this->url($post))->assertOk()->assertJsonPath('data.0.permissions.can_message', false);
        $this->postJson('/api/relations/follow/user', ['id' => $target->id])->assertOk()->assertJsonPath('data.relationship.follow.following', true);
        $this->getJson($this->url($post).'?user_id='.$target->id)->assertOk()->assertJsonPath('data.0.permissions.can_message', true);
        $this->postJson('/api/relations/follow/user', ['id' => $target->id])->assertOk()->assertJsonPath('data.relationship.follow.following', false);
        $target->permitSettings()->update(['followers' => PrivacyPermit::APPROVED]);
        $this->postJson('/api/relations/follow/user', ['id' => $target->id])->assertOk()->assertJsonPath('data.relationship.follow.requested', true);
        $this->getJson($this->url($post))->assertOk()->assertJsonPath('data.0.relationship.requested', true)->assertJsonPath('data.0.permissions.can_message', false);
    }

    public function test_historical_duplicate_emoji_rows_do_not_lose_members_when_one_is_removed(): void
    {
        $user = $this->user('viewer'); $post = $this->createPost($user);
        $first = $this->reactors($post, '1f44d', [$user->id]);
        $second = $this->reactors($post, '1f44d', [$user->id]);
        $first->delete();
        $this->assertDatabaseCount('post_reaction_memberships', 1);
        $second->delete();
        $this->assertDatabaseCount('post_reaction_memberships', 0);
    }

    public function test_large_membership_index_search_uses_bounded_queries_and_pages(): void
    {
        $viewer = $this->user('viewer'); $post = $this->createPost($viewer);
        $template = $this->user('template')->getAttributes(); unset($template['id']);
        // Real SQL search over 100,000 users, rather than searching a loaded page.
        for ($start = 0; $start < 100000; $start += 250) {
            DB::table('users')->insert(array_map(fn ($i) => array_replace($template, ['username' => "reactor_{$i}", 'email' => "r{$i}@example.test"]), range($start, $start + 249)));
        }
        $ids = User::where('username', 'like', 'reactor_%')->pluck('id')->all();
        $this->reactors($post, '1f44d', $ids);
        $this->actingAs($viewer);
        DB::enableQueryLog(); DB::flushQueryLog();
        $this->getJson($this->url($post).'?q=reactor_99999')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.people_count', 100000);
        $this->assertLessThan(25, count(DB::getQueryLog())); DB::disableQueryLog();
        $plan = DB::select("EXPLAIN QUERY PLAN SELECT user_id FROM post_reaction_memberships WHERE post_id = ? AND unified_id = ? AND user_id > ? ORDER BY user_id LIMIT 31", [$post->id, '1f44d', 0]);
        $this->assertStringContainsString('post_reactor_emoji', json_encode($plan));
    }

    private function url(Post $post): string { return '/api/timeline/post/'.$post->hash_id.'/reactions'; }
    private function createPost(User $author): Post { return $author->posts()->create(['content' => 'Reaction people fixture', 'type' => PostType::TEXT, 'status' => PostStatus::ACTIVE]); }
    private function reactors(Post $post, string $emoji, array $ids)
    {
        $reaction = $post->reactions()->create(['unified_id' => $emoji, 'users' => $ids, 'reactions_count' => count($ids)]);
        app(PostReactionMemberships::class)->rebuild($post);
        return $reaction;
    }
    private function user(string $name): User
    {
        $user = User::create(['first_name' => 'Reaction', 'last_name' => 'Tester', 'username' => $name, 'caption' => '@'.$name,
            'email' => $name.'@example.test', 'phone' => '', 'website' => '', 'password' => 'password', 'last_active' => now()->timestamp,
            'language' => 'en', 'gender' => 'male', 'tips' => [], 'role' => 'user', 'status' => UserStatus::ACTIVE, 'type' => 'author']);
        $user->permitSettings()->create();
        return $user;
    }
    private function story(User $user, StoryPrivacy $privacy): void
    {
        $story = Story::create(['user_id' => $user->id, 'story_uuid' => Str::uuid(), 'updated_at' => now()]);
        $story->frames()->create(['status' => StoryStatus::ACTIVE, 'type' => StoryType::IMAGE, 'privacy' => $privacy,
            'views_count' => 0, 'is_highlight' => false, 'duration_seconds' => 10, 'meta' => [], 'created_at' => now(), 'expires_at' => now()->addHours(24)]);
    }
}
