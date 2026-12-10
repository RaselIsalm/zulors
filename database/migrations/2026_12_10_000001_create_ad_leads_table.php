<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ad_leads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ad_id')->constrained('ads')->cascadeOnDelete();
            $table->string('delivery_id', 36)->unique();
            $table->char('viewer_hash', 64);
            $table->string('placement', 24)->default('feed');
            $table->text('name');
            $table->text('email');
            $table->text('phone')->nullable();
            $table->string('consent_version', 16)->default('1');
            $table->timestamp('consented_at');
            $table->timestamps();
            $table->unique(['ad_id', 'viewer_hash']);
            $table->index(['ad_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ad_leads');
    }
};
