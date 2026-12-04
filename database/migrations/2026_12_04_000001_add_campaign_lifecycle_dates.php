<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ads', function (Blueprint $table) {
            $table->timestamp('draft_deleted_at')->nullable()->index();
            $table->timestamp('archived_at')->nullable();
            $table->unsignedBigInteger('promoted_product_id')->nullable()->index();
            $table->unsignedBigInteger('promoted_media_id')->nullable();
        });
        Schema::create('ad_campaign_activity', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ad_id')->constrained('ads')->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 40);
            $table->string('reason', 1000)->nullable();
            $table->timestamp('created_at');
            $table->index(['ad_id', 'created_at']);
        });
        Schema::table('ad_deliveries', fn (Blueprint $table) => $table->unsignedInteger('charged_cents')->nullable());
    }

    public function down(): void
    {
        Schema::dropIfExists('ad_campaign_activity');
        Schema::table('ad_deliveries', fn (Blueprint $table) => $table->dropColumn('charged_cents'));
        Schema::table('ads', function (Blueprint $table) {
            $table->dropIndex(['draft_deleted_at']);
            $table->dropIndex(['promoted_product_id']);
            $table->dropColumn(['draft_deleted_at', 'archived_at', 'promoted_product_id', 'promoted_media_id']);
        });
    }
};
