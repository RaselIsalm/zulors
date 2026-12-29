<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  Schema::table('ad_deliveries',function(Blueprint $t){$t->uuid('selection_request_id')->nullable()->index();$t->string('traffic_class',24)->default('historical_unknown')->index();});
  Schema::table('ad_events',fn(Blueprint $t)=>$t->unsignedBigInteger('entity_id')->nullable());
  Schema::table('post_campaign_outbox',fn(Blueprint $t)=>$t->unsignedBigInteger('entity_id')->nullable());
  Schema::create('ad_selection_receipts',function(Blueprint $t){$t->uuid('id')->primary();$t->string('viewer_key',96);$t->string('traffic_class',24);$t->string('arm',12);$t->json('goals');$t->unsignedInteger('eligible');$t->double('latency_ms')->nullable();$t->string('result',24)->nullable();$t->timestamp('created_at')->index();});
  Schema::create('ad_delivery_measurements',function(Blueprint $t){
   $t->id();$t->string('delivery_id',64);$t->string('stage',32);$t->uuid('event_id')->unique();$t->timestamp('observed_at');$t->string('reason',64)->nullable();
   $t->unique(['delivery_id','stage']);$t->index(['stage','observed_at']);
  });
 }
 public function down(): void {Schema::table('ad_events',fn(Blueprint $t)=>$t->dropColumn('entity_id'));Schema::table('post_campaign_outbox',fn(Blueprint $t)=>$t->dropColumn('entity_id'));Schema::dropIfExists('ad_selection_receipts');Schema::dropIfExists('ad_delivery_measurements');Schema::table('ad_deliveries',fn(Blueprint $t)=>$t->dropColumn(['traffic_class','selection_request_id']));}
};
