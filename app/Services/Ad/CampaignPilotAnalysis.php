<?php
namespace App\Services\Ad;
use Illuminate\Support\Facades\DB;
final class CampaignPilotAnalysis {
 public function report(int $days):array {
  $since=now()->subDays($days);$report=[];
  foreach(['awareness','engagement','message','traffic'] as $goal){
   $arms=[];
   foreach(['control','pilot'] as $arm){
    $slots=DB::table('ad_selection_receipts')->where('traffic_class','real')->where('arm',$arm)->where('eligible','>',0)->where('created_at','>=',$since)->whereJsonContains('goals',$goal)->selectRaw('viewer_key, COUNT(*) slots')->groupBy('viewer_key')->get()->keyBy('viewer_key');
    $d=DB::table('ad_deliveries as d')->join('ads as a','a.id','=','d.ad_id')->where('d.traffic_class','real')->where('d.relevance_arm',$arm)->where('a.objective',$goal)->where('d.served_at','>=',$since)->whereNotNull('d.viewable_at');
    $first=(clone $d)->min('d.served_at');$observedDays=$first ? now()->diffInSeconds(\Illuminate\Support\Carbon::parse($first),true)/86400 : 0;
    $exposures=(clone $d)->count();$viewers=(clone $d)->distinct()->count('d.viewer_key');
    $outcomes=(clone $d)->select('d.viewer_key','d.ad_id')->distinct();
    if($goal==='engagement'||$goal==='traffic'){
     $outcomes->join('ad_events as e','e.delivery_id','=','d.delivery_id')->where('e.created_at','>=',$since);
     if($goal==='traffic')$outcomes->where(fn($q)=>$q->where(fn($q)=>$q->whereNull('a.promoted_product_id')->where('e.event_type','cta_click')->where('e.verified_cta',true))->orWhere(fn($q)=>$q->whereNotNull('a.promoted_product_id')->where('e.event_type','landing_visit')));
     else $outcomes->where(fn($q)=>$q->where('e.event_type','share')->orWhere(fn($q)=>$q->where('e.event_type','comment')->whereExists(fn($c)=>$c->selectRaw('1')->from('comments')->whereColumn('comments.id','e.entity_id')))->orWhere(fn($q)=>$q->where('e.event_type','save')->whereExists(fn($b)=>$b->selectRaw('1')->from('bookmarks')->whereColumn('bookmarks.user_id','e.user_id')->where('bookmarkable_type',(new \App\Models\Post)->getMorphClass())->whereRaw('bookmarkable_id=COALESCE(a.source_post_id,a.engagement_post_id)'))));
    }
    if($goal==='message')$outcomes->join('ad_messenger_attributions as m','m.delivery_id','=','d.delivery_id')->join('messages','messages.id','=','m.first_message_id')->where('messages.created_at','>=',$since);
    $byViewer=$outcomes->get()->groupBy('viewer_key')->map->count();$samples=[];
    foreach($slots as $key=>$s)$samples[]=['slots'=>(int)$s->slots,'results'=>(int)($byViewer[$key]??0)];
    $arms[$arm]=['observed_days'=>$observedDays,'exposures'=>$exposures,'viewers'=>$viewers,'slots'=>$slots->sum('slots'),'results'=>array_sum(array_column($samples,'results')),'samples'=>$samples];
   }
   $enough=$days>=7;foreach($arms as $a)$enough=$enough && $a['observed_days']>=7 && $a['exposures']>=1000 && $a['viewers']>=100 && $a['slots']>0 && count($a['samples'])>=100;
   $ci=null;if($enough){$random=new \Random\Randomizer(new \Random\Engine\Mt19937(1729));$lifts=[];
    for($i=0;$i<2000;$i++){$rates=[];foreach($arms as $arm=>$a){$n=count($a['samples']);$slots=$results=0;for($j=0;$j<$n;$j++){$v=$a['samples'][$random->getInt(0,$n-1)];$slots+=$v['slots'];$results+=$v['results'];}$rates[$arm]=1000*$results/max(1,$slots);}$lifts[]=$rates['pilot']-$rates['control'];}sort($lifts);$ci=[$lifts[49],$lifts[1949]];
   }
   foreach($arms as &$a)unset($a['samples']);unset($a);
   $report[$goal]=['status'=>!$enough?'insufficient_data':($ci[0]>0?'positive_lift_requires_guardrail_review':'no_confirmed_lift'),'arms'=>$arms,'lift_per_1000_slots_ci95'=>$ci];
  }return $report;
 }
}
