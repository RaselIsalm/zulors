<?php

namespace Tests\Feature;

use App\Actions\Post\DeletePostAction;
use App\Enums\Ad\AdStatus;
use App\Enums\Post\PostStatus;
use App\Http\Controllers\Api\User\Timeline\PostController;
use App\Http\Middleware\PostMutation;
use App\Models\Ad;
use App\Models\AdDelivery;
use App\Models\Post;
use App\Services\Ad\CampaignPost;
use App\Services\Ad\CampaignPostLifecycle;
use App\Services\Ad\PostCampaignAttribution;
use App\Services\Events\EventIngestionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\AdBuilderFixtures;
use Tests\TestCase;

class PostEngagementIntegrityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(array_combine(array_map(fn ($key) => 'post_engagement.'.$key, array_keys(config('post_engagement'))), array_fill(0, count(config('post_engagement')), true)));
        config(['post_engagement.view_shadow' => false]);
        Event::fake([\App\Events\User\Timeline\PostUpdatedEvent::class]);
    }

    private function postFixture(): array
    {
        $owner = AdBuilderFixtures::createUser('integrity-owner');
        $viewer = AdBuilderFixtures::createUser('integrity-viewer');
        $this->actingAs($viewer);
        $post = Post::create(['user_id' => $owner->id, 'type' => 'text', 'status' => 'active', 'content' => 'Actual post', 'views_count' => 17]);
        return [$owner, $viewer, $post];
    }

    public function test_delete_pauses_campaign_preserves_identity_and_restore_never_resumes_delivery(): void
    {
        [$owner, $viewer, $post] = $this->postFixture();
        $ad = Ad::withoutEvents(fn () => Ad::create(['user_id' => $owner->id, 'source_type' => 'creative',
            'engagement_post_id' => $post->id, 'engagement_initialized_at' => now(), 'status' => 'published', 'approval' => 'approved']));
        $post->comments()->create(['user_id' => $viewer->id, 'content' => 'Keep this comment']);
        (new DeletePostAction($post))->execute();
        $this->assertSame(PostStatus::DELETED, $post->fresh()->status);
        $this->assertSame(AdStatus::PAUSED, $ad->fresh()->status);
        $this->assertSame('post_unavailable', $ad->fresh()->pause_reason);
        $this->assertSame($post->id, $ad->fresh()->engagement_post_id);
        $this->assertSame(1, $post->comments()->count());
        app(CampaignPost::class)->ensure($ad->fresh(), sync: true);
        $this->assertSame(PostStatus::DELETED, $post->fresh()->status);
        app(CampaignPostLifecycle::class)->restore($post);
        $this->assertSame(PostStatus::ACTIVE, $post->fresh()->status);
        $this->assertSame(AdStatus::PAUSED, $ad->fresh()->status);
        // A physical purge must not silently produce a replacement publication either.
        DB::table('ads')->where('id', $ad->id)->update(['engagement_post_id' => null]);
        $count = Post::count();
        $this->assertNull(app(CampaignPost::class)->ensure($ad->fresh()));
        $this->assertSame($count, Post::count());
    }

    public function test_retrieval_does_not_count_views_and_qualification_deduplicates_rolling_24_hours(): void
    {
        [$owner, $viewer, $post] = $this->postFixture();
        Post::find($post->id); Post::find($post->id);
        $this->assertSame(17, (int) DB::table('posts')->where('id', $post->id)->value('views_count'));
        $service = app(\App\Services\Timeline\PostEngagementService::class);
        $payload = fn ($time) => [
            'object_type' => 'post', 'object_id' => (string) $post->id, 'event_name' => 'qualified_view',
            'event_id' => (string) Str::uuid(), 'viewer_key' => 'user:'.$viewer->id, 'surface' => 'feed',
            'occurred_at' => $time->toIso8601String(), 'metadata' => ['exposure_id' => (string) Str::uuid(), 'viewport_ratio' => .7, 'visible_ms' => 3200],
        ];
        $first = $payload(now());
        $service->qualify($first, $viewer); $service->qualify($first, $viewer);
        $service->qualify($payload(now()), $viewer);
        $this->assertSame(18, (int) $post->fresh()->views_count);
        $this->assertSame(1, DB::table('post_view_receipts')->where('counted', true)->count());
        $this->travel(24)->hours();
        $this->travel(1)->seconds();
        $service->qualify($payload(now()), $viewer);
        $this->assertSame(19, (int) $post->fresh()->views_count);
        $this->assertSame(17, (int) $post->fresh()->historical_views);
        $bad = $payload(now()); $bad['metadata']['visible_ms'] = 2999;
        $service->qualify($bad, $viewer);
        $this->assertSame(19, (int) $post->fresh()->views_count);
    }

    public function test_qualified_view_ingestion_and_insights_respect_visibility_and_owner_privacy(): void
    {
        [$owner, $viewer, $post] = $this->postFixture();
        $this->withoutMiddleware();
        $event = ['event_id' => (string) Str::uuid(), 'idempotency_key' => (string) Str::uuid(),
            'event_name' => 'qualified_view', 'object_type' => 'post', 'object_id' => (string) $post->id,
            'surface' => 'sidebar', 'occurred_at' => now()->toIso8601String(),
            'metadata' => ['exposure_id' => (string) Str::uuid(), 'visible_ms' => 3500, 'viewport_ratio' => .8]];
        $this->postJson('/api/events', ['events' => [$event]])->assertOk();
        $ingest = \App\Models\EventIngest::where('event_id', $event['event_id'])->firstOrFail();
        app(EventIngestionService::class)->process($ingest);
        $this->assertSame(18, (int) $post->fresh()->views_count);
        $this->getJson('/api/timeline/post/'.$post->hash_id.'/insights')->assertOk()->assertJsonPath('data.can_view_breakdown', false)->assertJsonMissingPath('data.qualified_reach');
        $this->actingAs($owner)->getJson('/api/timeline/post/'.$post->hash_id.'/insights')->assertOk()
            ->assertJsonPath('data.qualified_reach', 1)->assertJsonPath('data.historical_views', 17);
        $this->getJson('/api/timeline/posts/engagements?ids[]='.$post->id)->assertOk()->assertJsonPath('data.0.id', $post->id);
    }

    private function mutate(array $data, string $uuid, string $action = 'sharePost', string $path = 'post/share/add')
    {
        $request = Request::create('/api/timeline/'.$path, 'POST', $data);
        $request->headers->set('X-Post-Mutation-Id', $uuid);
        $request->setUserResolver(fn () => auth()->user());
        app()->instance('request', $request);
        return app(PostMutation::class)->handle($request, fn ($r) => app()->call([app(PostController::class), $action], ['request' => $r]));
    }

    public function test_replayed_post_mutations_and_attribution_are_atomic_and_do_not_double_count(): void
    {
        [$owner, $viewer, $post] = $this->postFixture();
        Queue::fake();
        $ad = Ad::withoutEvents(fn () => Ad::create(['user_id' => $owner->id, 'source_type' => 'post', 'source_post_id' => $post->id,
            'status' => 'published', 'approval' => 'approved']));
        $delivery = AdDelivery::create(['delivery_id' => (string) Str::uuid(), 'ad_id' => $ad->id, 'user_id' => $viewer->id,
            'viewer_key' => 'test-viewer', 'placement' => 'feed', 'served_at' => now()]);
        $uuid = (string) Str::uuid();
        $payload = ['id' => $post->id, 'campaign_id' => $ad->id, 'delivery_id' => $delivery->delivery_id];
        $first = $this->mutate($payload, $uuid);
        $second = $this->mutate($payload, $uuid);
        $this->assertSame($first->getContent(), $second->getContent());
        $this->assertSame(1, (int) $post->fresh()->shares_count);
        $this->assertSame(1, DB::table('post_campaign_outbox')->count());
        $id = DB::table('post_campaign_outbox')->value('id');
        app(PostCampaignAttribution::class)->process($id); app(PostCampaignAttribution::class)->process($id);
        $this->assertSame(1, DB::table('ad_events')->where('event_id', $uuid)->count());
        $this->assertSame(0, (int) $ad->fresh()->spent_budget);
        $reaction = (string) Str::uuid();
        $data = ['post_id' => $post->id, 'unified_id' => '1f44d'];
        $this->mutate($data, $reaction, 'addReaction', 'post/reaction/add');
        $this->mutate($data, $reaction, 'addReaction', 'post/reaction/add');
        $this->assertEquals(1, $post->reactions()->sum('reactions_count'));
    }

    public function test_legacy_ad_only_endpoints_are_retired_without_writing_disconnected_data(): void
    {
        [$owner, $viewer, $post] = $this->postFixture();
        $this->withoutMiddleware();
        $this->postJson('/api/ads/engage/999', ['type' => 'like'])->assertStatus(410)->assertJsonPath('update_required', true);
        $this->getJson('/api/ads/engagements/999')->assertStatus(410);
        $this->assertSame(0, DB::table('ad_engagements')->count());
    }
    public function test_comment_replay_and_mutation_conflicts_preserve_exactly_one_saved_comment(): void
    {
        [$owner, $viewer, $post] = $this->postFixture();
        $key = (string) Str::uuid();
        $data = ['post_id' => $post->id, 'content' => 'One saved comment'];
        $send = function (array $payload) use ($key) {
            $request = Request::create('/api/timeline/post/comment/create', 'POST', $payload);
            $request->headers->set('X-Post-Mutation-Id', $key);
            $request->setUserResolver(fn () => auth()->user());
            app()->instance('request', $request);
            return app(PostMutation::class)->handle($request, fn ($r) => app(\App\Http\Controllers\Api\User\Timeline\CommentController::class)->createComment($r));
        };
        $a = $send($data); $b = $send($data);
        $this->assertSame($a->getContent(), $b->getContent());
        $this->assertSame(1, $post->comments()->count());
        try { $send(['post_id' => $post->id, 'content' => 'Changed request']); $this->fail('Expected conflict'); }
        catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) { $this->assertSame(409, $error->getStatusCode()); }
        $this->assertSame(1, $post->comments()->count());
    }

    public function test_invalid_campaign_context_does_not_block_a_valid_post_share(): void
    {
        [$owner, $viewer, $post] = $this->postFixture();
        $response = $this->mutate(['id' => $post->id, 'campaign_id' => 999999, 'delivery_id' => (string) Str::uuid()], (string) Str::uuid());
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(1, (int) $post->fresh()->shares_count);
        $this->assertSame(0, DB::table('post_campaign_outbox')->count());
    }

    public function test_shadow_mode_and_invalid_video_do_not_change_public_or_financial_counters(): void
    {
        [$owner, $viewer, $post] = $this->postFixture();
        $post->update(['type' => 'video']);
        $payload = ['object_type'=>'post','object_id'=>(string)$post->id,'event_name'=>'qualified_view',
            'event_id'=>(string)Str::uuid(),'viewer_key'=>'user:'.$viewer->id,'surface'=>'reels','occurred_at'=>now()->toIso8601String(),
            'metadata'=>['exposure_id'=>(string)Str::uuid(),'viewport_ratio'=>.8,'visible_ms'=>3500,'watch_time_seconds'=>2,'is_playing'=>true]];
        $service = app(\App\Services\Timeline\PostEngagementService::class);
        $service->qualify($payload,$viewer);
        $this->assertSame(0,DB::table('post_view_receipts')->count());
        $payload['metadata']['watch_time_seconds']=3.5;
        config(['post_engagement.qualified_views'=>false,'post_engagement.view_shadow'=>true]);
        $service->qualify($payload,$viewer);
        $this->assertSame(1,DB::table('post_view_receipts')->count());
        $this->assertSame(0,DB::table('post_view_receipts')->where('counted',true)->count());
        $this->assertSame(17,(int)DB::table('posts')->where('id',$post->id)->value('views_count'));
        $this->assertSame(0,DB::table('ad_events')->count());
    }

    public function test_blocked_viewers_cannot_read_engagement_or_owner_breakdowns_or_restore_posts(): void
    {
        [$owner, $viewer, $post] = $this->postFixture();
        $this->withoutMiddleware();
        \App\Models\Block::create(['blocker_id' => $owner->id, 'blocked_id' => $viewer->id]);
        $this->getJson('/api/timeline/posts/engagements?ids[]='.$post->id)->assertOk()
            ->assertJsonCount(0, 'data')->assertJsonPath('unavailable.0', $post->id);
        $this->getJson('/api/timeline/post/'.$post->hash_id.'/insights')->assertNotFound();
        $this->postJson('/api/timeline/post/'.$post->id.'/restore')->assertForbidden();
        $this->assertSame(17, (int) DB::table('posts')->where('id', $post->id)->value('views_count'));
    }

    public function test_cutover_preserves_historical_counts_and_is_idempotent(): void
    {
        [$owner, $viewer, $post] = $this->postFixture();
        DB::table('posts')->where('id', $post->id)->update(['historical_views' => null, 'views_verified_since' => null]);
        $this->artisan('posts:engagement-cutover')->assertSuccessful();
        $before = $post->fresh();
        DB::table('posts')->where('id', $post->id)->increment('views_count');
        $this->artisan('posts:engagement-cutover')->assertSuccessful();
        $after = $post->fresh();
        $this->assertSame(17, (int) $after->historical_views);
        $this->assertSame(18, (int) $after->views_count);
        $this->assertEquals($before->views_verified_since, $after->views_verified_since);
    }

}
