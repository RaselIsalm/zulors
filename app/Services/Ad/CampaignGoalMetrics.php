<?php
namespace App\Services\Ad;
use App\Models\Ad;
use Illuminate\Support\Facades\DB;
final class CampaignGoalMetrics {
 public function engaged(array $ids, $since, $until=null): array {
  return DB::table('ad_events as e')->join('ad_deliveries as d','d.delivery_id','=','e.delivery_id')
   ->join('ads as a','a.id','=','d.ad_id')->whereIn('d.ad_id',$ids)->where('d.traffic_class','real')->whereNotNull('d.viewable_at')
   ->where('e.created_at','>=',$since)->when($until,fn($q)=>$q->where('e.created_at','<',$until))->whereNotNull('e.user_id')
   ->where(function($q){
    $q->where('e.event_type','share')->orWhere(fn($q)=>$q->where('e.event_type','comment')->whereExists(fn($c)=>$c->selectRaw('1')->from('comments')->whereColumn('comments.id','e.entity_id')->whereColumn('comments.user_id','e.user_id')))
     ->orWhere(fn($q)=>$q->where('e.event_type','save')->whereExists(fn($b)=>$b->selectRaw('1')->from('bookmarks')->whereColumn('bookmarks.user_id','e.user_id')->where('bookmarks.bookmarkable_type',(new \App\Models\Post)->getMorphClass())->whereRaw('bookmarks.bookmarkable_id = COALESCE(a.source_post_id,a.engagement_post_id)')));
   })->groupBy('d.ad_id')->selectRaw('d.ad_id, COUNT(DISTINCT e.user_id) total')->pluck('total','ad_id')->all();
 }
 public function summary(Ad $ad, ?array $window=null): array {
  $since=$window[0]??now()->subDays(14);$until=$window[1]??now();
  $base=DB::table('ad_deliveries')->where('ad_id',$ad->id)->where('served_at','>=',$since)->where('served_at','<',$until);
  $real=(clone $base)->where('traffic_class','real');
  $qualified=(clone $real)->whereNotNull('viewable_at');
  $views=(clone $qualified)->count();$reach=(clone $qualified)->distinct()->count('viewer_key');
  $exposures=DB::table('ad_delivery_measurements')->where('stage','ad_exposure')->whereIn('delivery_id',(clone $real)->select('delivery_id'))->count();
  return ['served'=>(clone $real)->count(),'qualified'=>$views,'observed_exposures'=>$exposures,'reach'=>$reach,'frequency'=>$reach?round($views/$reach,2):0,'engaged_viewers'=>$this->engaged([$ad->id],$since,$until)[$ad->id]??0,'traffic_classes'=>(clone $base)->selectRaw('traffic_class, COUNT(*) total')->groupBy('traffic_class')->get(), 'measurement_since'=>DB::table('ad_deliveries')->where('ad_id',$ad->id)->where('traffic_class','!=','historical_unknown')->min('served_at')];
 }
}
