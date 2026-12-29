<?php
namespace App\Services\Ad;
use App\Models\AdDelivery;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
final class CampaignDeliveryMeasurement {
 public const EVENTS=['ad_render','ad_first_frame','ad_exposure','ad_playback_error'];
 public function record(array $payload, ?User $actor): void {
  if(!config('campaign_delivery.enabled') || !$actor || ($payload['object_type']??'')!=='ad_delivery')return;
  $delivery=AdDelivery::where('delivery_id',$payload['object_id'])->where('user_id',$actor->id)->first();
  if(!$delivery || !in_array($payload['event_name'],self::EVENTS,true) || $delivery->placement!==$payload['surface'])return;
  $at=Carbon::parse($payload['occurred_at']);$meta=$payload['metadata']??[];
  if($at->lt($delivery->served_at) || $at->gt(now()->addSeconds(5)) || $at->lt(now()->subDays(7)))return;
  if(($meta['creative_version']??null)!==$delivery->approved_creative_version)return;
  $ad=$delivery->ad; if(!$ad || $ad->approvedCreativeVersion() !== $delivery->approved_creative_version)return;
  if($payload['event_name']==='ad_exposure') {
   $ratio=(float)($meta['viewport_ratio']??0);$duration=(int)($meta['visible_ms']??0);
   if($ratio<.5 || $ratio>1 || $duration<(!empty($meta['is_video'])?2000:1000) || $duration>60000)return;
  }
  DB::table('ad_delivery_measurements')->insertOrIgnore(['delivery_id'=>$delivery->delivery_id,'stage'=>$payload['event_name'],'event_id'=>$payload['event_id'],'observed_at'=>$at,'reason'=>in_array($meta['reason']??null,['media_error','waiting'],true)?$meta['reason']:null]);
 }
}
