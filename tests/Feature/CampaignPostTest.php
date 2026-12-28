<?php

namespace Tests\Feature;

use App\Enums\Ad\AdApproval;
use App\Http\Resources\Ad\AdResource;
use App\Models\Ad;
use App\Models\Post;
use App\Services\Ad\CampaignPost;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\Support\AdBuilderFixtures;
use Tests\TestCase;

class CampaignPostTest extends TestCase
{
    use RefreshDatabase;

    public function test_creative_campaigns_use_one_real_post_with_or_without_cta_in_all_placements(): void
    {
        $owner = AdBuilderFixtures::createUser('real-campaign-owner');
        $this->actingAs($owner)->withoutMiddleware();
        foreach (['NO_BUTTON', 'VISIT_WEBSITE'] as $cta) {
            $ad = $owner->advertising()->create([
                'source_type' => 'creative', 'status' => 'published', 'approval' => 'pending',
                'type' => 'video', 'title' => 'Real creative', 'content' => 'Real publication',
                'cta_type' => $cta, 'cta_text' => 'Visit website', 'target_url' => 'https://example.com/',
                'placement_flags' => ['feed', 'reels', 'sidebar'],
            ]);
            $ad->media()->create(['type' => 'video', 'status' => 'processed', 'disk' => 'public',
                'source_path' => 'campaign.mp4', 'mime' => 'video/mp4', 'extension' => 'mp4',
                'metadata' => ['duration_seconds' => 12]]);
            $ad->update(['approval' => AdApproval::APPROVED]);
            $post = $ad->fresh()->engagementPost;
            $this->assertNotNull($post);
            $this->assertSame($owner->id, $post->user_id);
            $this->assertSame('video', $post->type->value);
            $this->assertSame('campaign.mp4', $post->media->first()->source_path);
            $this->assertSame($post->id, app(CampaignPost::class)->ensure($ad)->id);
            $this->postJson('/api/timeline/post/reaction/add', ['post_id' => $post->id, 'unified_id' => '1f44d'])->assertOk();
            $this->assertSame(1, $post->reactions()->count());
            $this->postJson('/api/timeline/post/reaction/add', ['post_id' => $post->id, 'unified_id' => '1f44d'])->assertOk();
            $this->assertEquals(0, $post->reactions()->sum('reactions_count'));
            $this->postJson('/api/timeline/post/share/add', ['id' => $post->id])->assertOk();
            $this->assertSame(1, $post->fresh()->shares_count);
            $this->postJson('/api/timeline/post/comment/create', ['post_id' => $post->id, 'content' => 'Real campaign comment'])->assertOk();
            $this->assertSame(1, $post->comments()->count());
            $this->assertSame(1, $post->fresh()->comments_count);
            Post::whereKey($post->id)->update(['views_count' => 37]);
            foreach (['feed', 'reels', 'sidebar', 'marketplace', 'marketplace_detail', 'jobs'] as $placement) {
                $request = Request::create('/api/ads/ad', 'GET', ['placement' => $placement]);
                $request->setUserResolver(fn () => $owner);
                $data = AdResource::make($ad->fresh())->resolve($request);
                $this->assertSame($post->id, $data['engagement_post']['id']);
                $this->assertSame(1, $data['engagement_post']['comments_count']['raw']);
                $this->assertSame(1, $data['engagement_post']['shares_count']['raw']);
                $this->assertSame('creative', $data['source_type']);
                $this->assertContains($data['engagement_post']['views_count']['raw'], [37, 38]);
            }
            $this->assertSame(0, $ad->engagements()->count());
            $ad->update(['title' => 'Approved updated title', 'approved_at' => now()]);
            $this->assertSame($post->id, $ad->fresh()->engagement_post_id);
            $this->assertSame('Approved updated title', $post->fresh()->title);
            $this->assertSame(1, $post->fresh()->comments_count);
            $this->assertSame(1, $post->fresh()->shares_count);
            $this->assertSame(1, $post->media()->count());
        }
    }

    public function test_boosted_posts_keep_the_original_identity_and_legacy_backfill_is_idempotent(): void
    {
        $owner = AdBuilderFixtures::createUser('original-campaign-owner');
        $post = Post::create(['user_id' => $owner->id, 'type' => 'text', 'status' => 'active', 'content' => 'Original']);
        $ad = $owner->advertising()->create(['source_type' => 'post', 'source_post_id' => $post->id,
            'status' => 'published', 'approval' => 'approved']);
        $this->assertSame($post->id, app(CampaignPost::class)->ensure($ad)->id);
        $this->assertNull($ad->fresh()->engagement_post_id);
        $legacy = Ad::withoutEvents(fn () => $owner->advertising()->create([
            'source_type' => 'creative', 'status' => 'published', 'approval' => 'approved',
        ]));
        $this->artisan('ads:backfill-posts')->assertSuccessful();
        $id = $legacy->fresh()->engagement_post_id;
        $this->assertNotNull($id);
        $this->artisan('ads:backfill-posts')->assertSuccessful();
        $this->assertSame($id, $legacy->fresh()->engagement_post_id);
    }
}
