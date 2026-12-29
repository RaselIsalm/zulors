<?php
namespace Tests\Feature;
use App\Models\Ad;
use App\Models\AdDelivery;
use App\Models\Post;
use App\Services\Ad\CampaignDeliveryMeasurement;
use App\Services\Ad\CampaignGoalMetrics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AdBuilderFixtures;
use Tests\TestCase;
class CampaignDeliveryMeasurementTest extends TestCase {
 use RefreshDatabase;
 private function fixture():array {
  config(['campaign_delivery.enabled'=>true]);$owner=AdBuilderFixtures::createUser('measurement-owner');$viewer=AdBuilderFixtures::createUser('measurement-viewer');
  $post=Post::withoutEvents(fn()=>Post::create(['user_id'=>$owner->id,'type'=>'text','status'=>'active','content'=>'Fixture']));
  $ad=Ad::withoutEvents(fn()=>Ad::create(['user_id'=>$owner->id,'source_type'=>'post','source_post_id'=>$post->id,'status'=>'published','approval'=>'approved','objective'=>'engagement']));
  $d=AdDelivery::create(['delivery_id'=>(string)Str::uuid(),'ad_id'=>$ad->id,'user_id'=>$viewer->id,'viewer_key'=>'user:'.$viewer->id,'placement'=>'feed','traffic_class'=>'real','served_at'=>now()->subSeconds(4),'approved_creative_version'=>$ad->approvedCreativeVersion()]);return [$owner,$viewer,$ad,$d,$post];
 }
 public function test_exposure_is_bound_to_actor_and_creative_deduplicated_and_never_charges():void {
  [$owner,$viewer,$ad,$d]=$this->fixture();$p=['object_type'=>'ad_delivery','object_id'=>$d->delivery_id,'event_name'=>'ad_exposure','event_id'=>(string)Str::uuid(),'surface'=>'feed','occurred_at'=>now()->toIso8601String(),'metadata'=>['creative_version'=>$d->approved_creative_version,'viewport_ratio'=>.8,'visible_ms'=>2100,'is_video'=>true]];
  $s=app(CampaignDeliveryMeasurement::class);$s->record($p,$owner);$this->assertDatabaseCount('ad_delivery_measurements',0);
  $s->record($p,$viewer);$p['event_id']=(string)Str::uuid();$s->record($p,$viewer);$this->assertDatabaseCount('ad_delivery_measurements',1);$this->assertNull($d->fresh()->viewable_at);$this->assertEquals(0,$ad->fresh()->spent_budget);
 }
 public function test_goal_counts_unique_real_engaged_viewers_and_ignores_likes_deleted_comments_and_unsaves():void {
  [$owner,$viewer,$ad,$d,$post]=$this->fixture();$d->update(['viewable_at'=>now()]);
  foreach(['share','like','save','comment'] as $type)DB::table('ad_events')->insert(['ad_id'=>$ad->id,'delivery_id'=>$d->delivery_id,'user_id'=>$viewer->id,'event_type'=>$type,'created_at'=>now(),'updated_at'=>now()]);
  $s=app(CampaignGoalMetrics::class);$this->assertEquals(1,$s->engaged([$ad->id],now()->subDay())[$ad->id]);
  DB::table('ad_events')->where('event_type','share')->delete();$this->assertSame([], $s->engaged([$ad->id],now()->subDay()));
  $d->update(['traffic_class'=>'qa']);$this->assertEquals(0,$s->summary($ad)['reach']);
 }
 public function test_small_pilot_is_reported_as_insufficient_and_production_rollout_is_refused():void {
  $this->fixture();$this->artisan('ads:report-delivery')->expectsOutput('insufficient_data')->assertSuccessful();
  $this->artisan('ads:delivery-rollout',['stage'=>'pilot10'])->assertFailed();
 }
 public function test_awareness_prioritises_unseen_viewer_and_engagement_goal_is_primary():void {
  [$owner,$viewer,$seen,$delivery]=$this->fixture();$seen->objective='awareness';$delivery->update(['viewable_at'=>now()]);
  $fresh=$seen->replicate();$fresh->title='Unseen';$fresh->saveQuietly();
  $winner=app(\App\Services\Ad\CampaignRelevanceRanker::class)->rank(collect([$seen,$fresh]),['search'=>[],'interest'=>[]],[],[],[], 'user:'.$viewer->id,'feed',true);
  $this->assertSame($fresh->id,$winner->id);
  $this->assertSame('engaged_viewers',\App\Services\Ad\CampaignOutcome::metric(tap($fresh,fn($a)=>$a->objective='engagement')));
 }
 public function test_owned_delivery_is_measurement_only_and_cannot_charge():void {
  [$owner,$viewer,$ad,$d]=$this->fixture();$d->update(['traffic_class'=>'qa']);
  $request=\Illuminate\Http\Request::create('/','POST',['visible_ratio'=>1,'visible_seconds'=>3]);$request->setUserResolver(fn()=>$viewer);
  app()->instance('request',$request);$this->actingAs($viewer);
  $service=app(\App\Services\Ad\AdDeliveryService::class);
  $this->assertNull($service->markViewable($d,$request)->viewable_at);
  $this->assertSame(0,$service->chargeCta($ad,$d,$request));
  $this->assertEquals(0,$ad->fresh()->spent_budget);
 }

 public function test_diagnostics_does_not_enable_organic_feed_deadline():void {
  [$owner,$viewer,$ad]=$this->fixture();
  \App\Models\AdDelivery::query()->delete();
  config(['feed.ad_selection_budget_ms'=>0,'feed.enabled'=>false,'ads.campaign_relevance_mode'=>'off']);
  $request=\Illuminate\Http\Request::create('/api/ads/ad?placement=feed');$request->setUserResolver(fn()=>$viewer);$this->actingAs($viewer);
  $ad->updateQuietly(['campaign_status'=>'active','total_budget'=>10,'placement_flags'=>['feed'],'type'=>'text']);
  $winner=app(\App\Services\Ad\TargetedAdService::class)->selectForRequest($request);
  $this->assertSame($ad->id,$winner?->id);
 }

}
