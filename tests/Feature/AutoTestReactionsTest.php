<?php

namespace Tests\Feature;

use App\Enums\Post\AutoTestReactionStatus;
use App\Enums\Post\PostStatus;
use App\Enums\Post\PostType;
use App\Enums\User\UserRole;
use App\Enums\User\UserStatus;
use App\Events\User\Timeline\PostUpdatedEvent;
use App\Http\Resources\User\Timeline\ReactionCollection;
use App\Jobs\User\Timeline\ApplyStagingPostTestReactions;
use App\Jobs\User\Timeline\PublishAutoTestReactions;
use App\Models\Post;
use App\Models\PostTestReactionRequest;
use App\Models\User;
use App\Services\TestContent\BulkTestAccountEngagementPublisher;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AutoTestReactionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_post_gets_4000_unique_test_reactions_once_and_keeps_manual_reactions(): void
    {
        Queue::fake();
        Event::fake([PostUpdatedEvent::class]);
        Notification::fake();
        $author = $this->createUser('founder', 'founder@example.com', UserRole::ROOT, 4000);
        $viewer = $this->createUser('viewer', 'viewer@example.com');
        $template = $this->createUser('seed', 'seed@mail.test')->getAttributes();
        unset($template['id']);

        foreach (array_chunk(range(1, 4444), 25) as $chunk) {
            User::query()->insert(array_map(fn (int $number) => array_replace($template, [
                'username' => "seed-$number",
                'email' => "seed-$number@mail.test",
            ]), $chunk));
        }

        $post = $this->createPost($author);
        $this->assertSame(AutoTestReactionStatus::PENDING, $post->auto_test_reactions_status);
        Queue::assertPushed(PublishAutoTestReactions::class, fn ($job) => $job->postId === $post->id && $job->queue === 'default');

        $this->runJob($post);
        $groups = $post->refresh()->auto_test_reaction_users;
        $actors = array_merge(...array_values($groups));
        $this->assertCount(4000, array_unique($actors));
        $this->assertCount(4000, $actors);
        $this->assertEmpty(array_diff($actors, User::activeTestAccounts()->pluck('id')->all()));
        $this->assertGreaterThan(1, count($groups));

        $this->runJob($post);
        $post->forceFill(['auto_test_reactions_status' => AutoTestReactionStatus::PENDING])->saveQuietly();
        $this->runJob($post);
        Event::assertDispatchedTimes(PostUpdatedEvent::class, 1);
        $this->assertSame($groups, $post->refresh()->auto_test_reaction_users);
        $this->assertSame(AutoTestReactionStatus::COMPLETED, $post->auto_test_reactions_status);
        $this->assertArrayNotHasKey('auto_test_reaction_users', $post->toArray());
        $this->assertDatabaseCount('reactions', 0);
        $this->assertDatabaseCount('comments', 0);
        $this->assertDatabaseCount('follows', 0);
        $this->assertSame(4000, array_sum(array_column($this->reactionsFor($post), 'test_total')));

        $this->actingAs($viewer)->withoutMiddleware();
        foreach ([['1f44d', 1], ['1f525', 1], ['1f525', 0]] as [$emoji, $count]) {
            $payload = $this->postJson('/api/timeline/post/reaction/add', [
                'unified_id' => $emoji,
                'post_id' => $post->id,
            ])->assertOk()->json('data');

            $this->assertSame(4000, array_sum(array_column($payload, 'test_total')));
            $this->assertSame($count, array_sum(array_column($payload, 'total')));
            $this->assertSame($count, count(array_filter(array_column($payload, 'has_reacted'))));
        }

        $nextPost = $this->createPost($author);
        $this->runJob($nextPost);
        $this->assertNotSame($groups, $nextPost->refresh()->auto_test_reaction_users);
    }

    public function test_jobs_are_dispatched_after_commit_on_first_publication_for_each_post_type(): void
    {
        Queue::fake();
        $author = $this->createUser('admin', 'admin@example.com', UserRole::ADMIN, 1);
        $disabledAuthor = $this->createUser('disabled', 'disabled@example.com', UserRole::ROOT);
        $regularUser = $this->createUser('regular', 'regular@example.com', UserRole::USER, 1);
        $this->createPost($disabledAuthor);
        $this->createPost($regularUser);
        $video = $this->createPost($author, PostType::VIDEO, PostStatus::PROCESSING_VIDEO);
        Queue::assertNothingPushed();

        DB::transaction(function () use ($video): void {
            $video->update(['status' => PostStatus::ACTIVE]);
            Queue::assertNothingPushed();
        });

        Queue::assertPushed(PublishAutoTestReactions::class, fn ($job) => $job->postId === $video->id);
        $video->update(['content' => 'Edited video']);
        foreach (PostType::cases() as $type) {
            if ($type !== PostType::VIDEO) {
                $this->createPost($author, $type);
            }
        }
        Queue::assertPushedTimes(PublishAutoTestReactions::class, count(PostType::cases()));
    }

    public function test_shortage_excludes_ineligible_accounts_and_manually_reacting_test_accounts(): void
    {
        Queue::fake();
        Log::spy();
        $author = $this->createUser('test-admin', 'admin@mail.test', UserRole::ADMIN, 10);
        $manual = $this->createUser('manual', 'manual@mail.test');
        $eligible = $this->createUser('eligible', 'eligible@mail.test');
        $this->createUser('blocked', 'blocked@mail.test')->update(['status' => UserStatus::BLOCKED]);
        $this->createUser('non-test', 'real@example.com');
        $post = $this->createPost($author);
        $post->reactions()->create(['unified_id' => '1f525', 'users' => [$manual->id], 'reactions_count' => 1]);

        $this->runJob($post);
        $this->assertSame([$eligible->id], array_merge(...array_values($post->refresh()->auto_test_reaction_users)));
        Log::shouldHaveReceived('notice')->with('Auto test reaction target could not be filled', [
            'post_id' => $post->id, 'target' => 10, 'assigned' => 1,
        ])->once();

        // If an assigned account reacts manually later, the manual reaction takes precedence.
        $post->reactions()->create(['unified_id' => '1f44d', 'users' => [$eligible->id], 'reactions_count' => 1]);
        $reactions = $this->reactionsFor($post->refresh());
        $this->assertSame(0, array_sum(array_column($reactions, 'test_total')));
        $this->assertSame(2, array_sum(array_column($reactions, 'total')));
    }

    public function test_admin_can_save_within_the_pool_and_disabling_cancels_pending_work(): void
    {
        Queue::fake();
        $admin = $this->createUser('admin', 'admin@example.com', UserRole::ADMIN);
        $founder = $this->createUser('founder', 'founder@example.com', UserRole::ROOT);
        $seed = $this->createUser('test', 'test@mail.test');
        $url = route('admin.users.auto-test-reactions.update', $founder->id);

        $this->actingAs($seed)->post($url, ['auto_test_reactions_per_post' => 1])->assertRedirect(route('admin.auth.login'));
        $this->actingAs($admin);
        $this->post($url, ['auto_test_reactions_per_post' => 2])->assertSessionHasErrors('auto_test_reactions_per_post');
        $this->post(route('admin.users.auto-test-reactions.update', $seed->id), ['auto_test_reactions_per_post' => 1])->assertForbidden();
        $this->post($url, ['auto_test_reactions_per_post' => 1])->assertRedirect(route('admin.users.show', $founder->id));
        $this->assertSame(1, $founder->refresh()->auto_test_reactions_per_post);

        $pendingPost = $this->createPost($founder);
        $this->post($url, ['auto_test_reactions_per_post' => 0])->assertRedirect(route('admin.users.show', $founder->id));
        $this->assertNull($this->createPost($founder)->auto_test_reactions_target);
        $this->assertSame(AutoTestReactionStatus::CANCELLED, $pendingPost->refresh()->auto_test_reactions_status);

        $this->post($url, ['auto_test_reactions_per_post' => 1])->assertRedirect(route('admin.users.show', $founder->id));
        $this->runJob($pendingPost);
        $this->assertNull($pendingPost->refresh()->auto_test_reaction_users);
        Queue::assertPushedTimes(PublishAutoTestReactions::class, 1);
    }

    public function test_scheduler_recovers_a_pending_post_when_the_initial_job_was_not_queued(): void
    {
        Queue::fake();
        $author = $this->createUser('admin', 'admin@example.com', UserRole::ADMIN, 1);
        $this->createUser('eligible', 'eligible@mail.test');
        $post = Post::withoutEvents(fn () => $this->createPost($author));
        $post->forceFill([
            'auto_test_reactions_target' => 1,
            'auto_test_reactions_status' => AutoTestReactionStatus::PENDING,
            'updated_at' => now()->subMinutes(6),
        ])->saveQuietly();

        Queue::assertNothingPushed();
        $recovery = collect(app(Schedule::class)->events())->first(
            fn ($event) => $event->getSummaryForDisplay() === 'auto-test-reaction-recovery'
        );
        $this->assertNotNull($recovery);
        $recovery->run(app());
        Queue::assertPushed(PublishAutoTestReactions::class, fn ($job) => $job->postId === $post->id);

        $this->runJob($post);
        $this->assertSame(AutoTestReactionStatus::COMPLETED, $post->refresh()->auto_test_reactions_status);
    }

    public function test_staging_owner_can_top_up_an_existing_post_without_duplicating_test_or_manual_reactions(): void
    {
        Queue::fake();
        Event::fake([PostUpdatedEvent::class]);
        $owner = $this->createUser('owner', 'owner@example.com', UserRole::ROOT, 4000);
        $author = $this->createUser('author', 'author@mail.test');
        $assigned = $this->createUser('assigned', 'assigned@mail.test');
        $manual = $this->createUser('manual', 'manual@mail.test');
        $eligible = $this->createUser('eligible', 'eligible@mail.test');
        $this->createUser('blocked', 'blocked@mail.test')->update(['status' => UserStatus::BLOCKED]);
        $post = $this->createPost($author);
        $post->update(['auto_test_reaction_users' => ['1f389' => [$assigned->id, $manual->id]]]);
        $post->reactions()->create(['unified_id' => '1f525', 'users' => [$manual->id], 'reactions_count' => 1]);

        $this->app['env'] = 'staging';
        config(['post.reactions.staging_test_reactions_enabled' => true]);
        $this->withStagingCsrfToken();
        $url = route('admin.posts.test-reactions.store', $post->id);
        $this->actingAs($owner)->getJson($url)->assertOk()->assertJsonPath('current_total', 1);
        $this->withoutVite()->get(route('admin.posts.show', $post->id))->assertOk()->assertSee('Add test reactions');
        $this->postJson($url, ['target' => 0])->assertUnprocessable();
        $this->postJson($url, ['target' => 1])->assertAccepted()->assertJsonPath('run.status', 'pending');
        $this->postJson($url, ['target' => 1])->assertAccepted();
        $this->postJson($url, ['target' => 4000])->assertConflict();
        Queue::assertPushedTimes(ApplyStagingPostTestReactions::class, 1);

        $attempt = PostTestReactionRequest::findOrFail($post->id)->attempt;
        $firstJob = new ApplyStagingPostTestReactions($post->id, $attempt);
        $publisher = app(BulkTestAccountEngagementPublisher::class);
        $firstJob->handle($publisher);
        $this->getJson($url)->assertOk()->assertJsonPath('run.added', 0)->assertJsonPath('run.total', 1);

        $this->postJson($url, ['target' => 4000])->assertAccepted();
        $attempt = PostTestReactionRequest::findOrFail($post->id)->attempt;
        $job = new ApplyStagingPostTestReactions($post->id, $attempt);
        $firstJob->handle($publisher);
        $firstJob->failed();
        $this->getJson($url)->assertOk()->assertJsonPath('run.status', 'pending');
        $job->handle($publisher);
        $job->handle($publisher);
        $this->getJson($url)->assertOk()->assertJsonPath('run.status', 'completed')
            ->assertJsonPath('run.added', 1)->assertJsonPath('run.total', 2)->assertJsonPath('current_total', 2);
        $this->assertEqualsCanonicalizing([$assigned->id, $manual->id, $eligible->id], array_merge(...array_values($post->refresh()->auto_test_reaction_users)));
        $this->assertSame([$manual->id], $post->reactions()->firstOrFail()->users);
        Event::assertDispatchedTimes(PostUpdatedEvent::class, 1);

        $this->postJson($url, ['target' => 1])->assertAccepted();
        $attempt = PostTestReactionRequest::findOrFail($post->id)->attempt;
        (new ApplyStagingPostTestReactions($post->id, $attempt))->handle($publisher);
        $this->getJson($url)->assertOk()->assertJsonPath('run.added', 0)->assertJsonPath('run.total', 2);
    }

    public function test_staging_routes_and_worker_require_an_active_root_and_do_not_run_in_production(): void
    {
        Queue::fake();
        $owner = $this->createUser('owner', 'owner@example.com', UserRole::ROOT, 3);
        $admin = $this->createUser('admin', 'admin@example.com', UserRole::ADMIN);
        $this->createUser('pool', 'pool@mail.test');
        config(['post.reactions.staging_test_reactions_enabled' => true]);
        $this->app['env'] = 'staging';
        $this->withStagingCsrfToken();
        $post = $this->createPost($owner);
        $draft = $this->createPost($owner, status: PostStatus::DRAFT);
        Queue::assertNothingPushed();
        $this->assertNull($post->auto_test_reactions_status);
        $url = route('admin.posts.test-reactions.store', $post->id);

        $this->actingAs($admin)->getJson($url)->assertForbidden();
        $this->postJson($url, ['target' => 1])->assertForbidden();
        $this->withoutVite()->get(route('admin.posts.show', $post->id))->assertOk()->assertDontSee('Add test reactions');
        $owner->update(['status' => UserStatus::BLOCKED]);
        $this->actingAs($owner)->postJson($url, ['target' => 1])->assertForbidden();
        $owner->update(['status' => UserStatus::ACTIVE]);
        $this->actingAs($owner)->postJson(route('admin.posts.test-reactions.store', $draft->id), ['target' => 1])->assertNotFound();

        config(['post.reactions.staging_test_reactions_enabled' => false]);
        $this->postJson($url, ['target' => 1])->assertNotFound();
        config(['post.reactions.staging_test_reactions_enabled' => true]);
        $this->postJson($url, ['target' => 1])->assertAccepted();
        $attempt = PostTestReactionRequest::findOrFail($post->id)->attempt;
        $job = new ApplyStagingPostTestReactions($post->id, $attempt);
        $publisher = app(BulkTestAccountEngagementPublisher::class);

        $this->app['env'] = 'production';
        $this->getJson($url)->assertNotFound();
        $this->postJson($url, ['target' => 1])->assertNotFound();
        $job->handle($publisher);
        $this->assertNull($post->refresh()->auto_test_reaction_users);

        $this->app['env'] = 'staging';
        $owner->update(['role' => UserRole::ADMIN]);
        $job->handle($publisher);
        $this->assertSame(AutoTestReactionStatus::CANCELLED, PostTestReactionRequest::findOrFail($post->id)->status);
        $this->assertNull($post->refresh()->auto_test_reaction_users);
    }

    public function test_test_reaction_label_is_hidden_in_all_environments_and_recovers_pending_requests(): void
    {
        Queue::fake();
        $owner = $this->createUser('owner', 'owner@example.com', UserRole::ROOT);
        $account = $this->createUser('pool', 'pool@mail.test');
        $post = $this->createPost($owner);
        $post->update(['auto_test_reaction_users' => ['1f389' => [$account->id]]]);

        config(['post.reactions.staging_test_reactions_enabled' => true]);
        $this->app['env'] = 'production';
        $this->assertFalse($this->reactionsFor($post)[0]['show_test_reaction_label']);
        $this->app['env'] = 'staging';
        $this->withStagingCsrfToken();
        $reaction = $this->reactionsFor($post)[0];
        $this->assertFalse($reaction['show_test_reaction_label']);
        $this->assertSame(1, $reaction['test_total']);

        $this->actingAs($owner)->postJson(route('admin.posts.test-reactions.store', $post->id), ['target' => 2])->assertAccepted();
        $request = PostTestReactionRequest::findOrFail($post->id);
        $request->update(['updated_at' => now()->subMinutes(6)]);
        Queue::fake();
        $recovery = collect(app(Schedule::class)->events())->first(
            fn ($event) => $event->getSummaryForDisplay() === 'staging-post-test-reaction-recovery'
        );
        $this->assertNotNull($recovery);
        $this->assertTrue($recovery->filtersPass(app()));
        $recovery->run(app());
        Queue::assertPushed(ApplyStagingPostTestReactions::class, fn ($job) => $job->attempt === $request->attempt);
    }

    private function runJob(Post $post): void
    {
        (new PublishAutoTestReactions($post->id))->handle(app(BulkTestAccountEngagementPublisher::class));
    }

    private function withStagingCsrfToken(): void
    {
        $token = 'test-reactions-csrf-token';
        $this->withSession(['_token' => $token])->withHeader('X-CSRF-TOKEN', $token);
    }

    private function reactionsFor(Post $post): array
    {
        return ReactionCollection::forPost($post)->toArray(request());
    }

    private function createPost(User $author, PostType $type = PostType::TEXT, PostStatus $status = PostStatus::ACTIVE): Post
    {
        return $author->posts()->create([
            'content' => 'Auto test reaction fixture',
            'type' => $type,
            'status' => $status,
        ]);
    }

    private function createUser(string $username, string $email, UserRole $role = UserRole::USER, int $target = 0): User
    {
        return User::query()->create([
            'first_name' => 'Reaction',
            'last_name' => 'Fixture',
            'username' => $username,
            'caption' => '@'.$username,
            'email' => $email,
            'phone' => '',
            'website' => '',
            'password' => 'password',
            'last_active' => now()->timestamp,
            'language' => 'en',
            'gender' => 'male',
            'tips' => [],
            'role' => $role,
            'status' => UserStatus::ACTIVE,
            'type' => 'author',
            'auto_test_reactions_per_post' => $target,
        ]);
    }
}
