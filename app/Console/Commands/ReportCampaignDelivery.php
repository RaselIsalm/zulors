<?php
namespace App\Console\Commands;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
class ReportCampaignDelivery extends Command {
 protected $signature='ads:report-delivery {--days=7}';
 protected $description='Read-only campaign funnel, cohort and pilot sample report; no automatic promotion.';
 public function handle():int {
  $days=max(1,min(90,(int)$this->option('days')));$since=now()->subDays($days);
  $rows=DB::table('ad_deliveries as d')->join('ads as a','a.id','=','d.ad_id')->where('d.served_at','>=',$since)
   ->selectRaw('a.objective,d.relevance_arm,d.placement,d.traffic_class,COUNT(*) served,COUNT(d.viewable_at) qualified,COUNT(DISTINCT CASE WHEN d.viewable_at IS NOT NULL THEN d.viewer_key END) viewers')
   ->groupBy('a.objective','d.relevance_arm','d.placement','d.traffic_class')->get();
  $this->table(['Goal','Arm','Placement','Traffic','Served','Qualified','Viewers'],$rows->map(fn($r)=>array_values((array)$r)));
  $funnel=DB::table('ad_delivery_measurements as m')->join('ad_deliveries as d','d.delivery_id','=','m.delivery_id')->where('m.observed_at','>=',$since)->selectRaw('d.placement,d.traffic_class,m.stage,COUNT(*) receipts')->groupBy('d.placement','d.traffic_class','m.stage')->get();
  $this->table(['Placement','Traffic','Stage','Receipts'],$funnel->map(fn($r)=>array_values((array)$r)));
  $real=DB::table('ad_deliveries')->where('traffic_class','real')->where('served_at','>=',$since)->whereNotNull('viewable_at')->whereIn('relevance_arm',['pilot','control']);
  $arms=(clone $real)->selectRaw('relevance_arm,COUNT(*) exposures,COUNT(DISTINCT viewer_key) viewers')->groupBy('relevance_arm')->get();
  $enough=$days>=7 && $arms->count()===2 && $arms->every(fn($r)=>$r->exposures>=1000 && $r->viewers>=100);
  $this->line($enough?'sample_ready_for_objective_analysis: compare viewer-cluster confidence intervals, spend and guardrails; no automatic promotion':'insufficient_data');
  $this->line(json_encode(app(\App\Services\Ad\CampaignPilotAnalysis::class)->report($days)));
  $this->line('Historical/unknown, self and QA traffic are excluded from real performance. Exposure telemetry does not charge funds.');return 0;
 }
}
