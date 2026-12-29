<?php
namespace App\Console\Commands;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
class CampaignDeliveryRollout extends Command {
 protected $signature='ads:delivery-rollout {stage : off, diagnostics, shadow, pilot10, pilot25, pilot50} {--reviewed : Operator has reviewed spend, latency and negative feedback}';
 protected $description='Change campaign delivery flags on testing.zulors.com only; never enrol users or change consent.';
 public function handle():int {
  if(!app()->environment('staging') || rtrim(config('app.url'),'/')!=='https://testing.zulors.com'){ $this->error('Testing site only.');return 1; }
  $stage=$this->argument('stage');if(!in_array($stage,['off','diagnostics','shadow','pilot10','pilot25','pilot50'],true) || !Schema::hasTable('ad_delivery_measurements'))return 1;
  $pilot=str_starts_with($stage,'pilot');$path=storage_path('app/private/campaign-shadow-start');
  if($pilot && (!is_file($path) || time()-(int)file_get_contents($path)<86400)){$this->error('At least 24 hours of shadow observation required.');return 1;}
  if(($pilot || $stage==='shadow') && !count(config('ads.campaign_ranking_pilot_users',[]))){$this->error('Explicit viewer allowlist required. Consent must be given by viewers themselves.');return 1;}
  if(in_array($stage,['pilot25','pilot50'],true)) { $analysis=app(\App\Services\Ad\CampaignPilotAnalysis::class)->report(14); $active=\Illuminate\Support\Facades\DB::table('ads')->where('campaign_status','active')->pluck('objective')->unique(); foreach($active as $goal) if(isset($analysis[$goal]) && $analysis[$goal]['status']!=='positive_lift_requires_guardrail_review'){ $this->error('Pilot sample/lift gate not met: '.$goal); return 1; } if(!$this->option('reviewed')){$this->error('Manual spend, latency and hide/report review required; pass --reviewed only after reviewing the report.');return 1;} }
  $flags=['CAMPAIGN_DELIVERY_ENABLED'=>$stage==='off'?'false':'true','ADS_CAMPAIGN_DELIVERY_DIAGNOSTICS'=>$stage==='off'?'false':'true','ADS_CAMPAIGN_RELEVANCE_SIGNALS'=>$stage==='off'?'false':'true','ADS_CAMPAIGN_RELEVANCE_MODE'=>$pilot?'pilot':($stage==='shadow'?'shadow':'off'),'ADS_CAMPAIGN_RANKING_V2'=>'false','CAMPAIGN_DELIVERY_PILOT_PERCENT'=>$pilot?substr($stage,5):'10'];
  $env=realpath(app()->environmentFilePath());if(!$env || !is_writable($env))return 1;$body=file_get_contents($env);
  foreach($flags as $key=>$value){$regex='/^'.preg_quote($key,'/').'=.*$/m';$line=$key.'='.$value;$body=preg_match($regex,$body)?preg_replace($regex,$line,$body):rtrim($body).PHP_EOL.$line.PHP_EOL;}
  $temp=tempnam(dirname($env),'.delivery-');try{chmod($temp,fileperms($env)&0777);if(file_put_contents($temp,$body,LOCK_EX)===false || !rename($temp,$env))throw new \RuntimeException('Cannot persist flags');}finally{if(is_file($temp))unlink($temp);}
  if($stage==='shadow' && !is_file($path))file_put_contents($path,(string)time(),LOCK_EX);
  if(in_array($stage,['off','diagnostics'],true) && is_file($path))unlink($path);
  $this->call('config:cache');$this->call('horizon:terminate');$this->info('Testing stage: '.$stage.'. Review delivery, spend and latency reports before advancing.');return 0;
 }
}
