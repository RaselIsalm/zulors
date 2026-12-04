<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ad_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ad_id')->constrained('ads')->cascadeOnDelete();
            $table->foreignId('draft_ad_id')->nullable()->constrained('ads')->nullOnDelete()->unique();
            $table->string('state', 16);
            $table->string('base_version', 64)->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamps();
            $table->index(['ad_id', 'state']);
        });
        Schema::table('ads', fn (Blueprint $table) => $table->boolean('reviewed_post_snapshot')->default(false));
    }

    public function down(): void
    {
        Schema::table('ads', fn (Blueprint $table) => $table->dropColumn('reviewed_post_snapshot'));
        Schema::dropIfExists('ad_revisions');
    }
};
