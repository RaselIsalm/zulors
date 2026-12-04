<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ads', function (Blueprint $table) {
            $table->string('campaign_name', 120)->nullable();
            $table->json('builder_payload')->nullable();
            $table->unsignedTinyInteger('current_step')->default(1);
            $table->unsignedTinyInteger('completed_step')->default(0);
            $table->timestamp('last_edited_at')->nullable();
            $table->unsignedBigInteger('duplicated_from_id')->nullable();
            $table->uuid('creation_token')->nullable();
            $table->unique(['user_id', 'creation_token']);
            $table->index(['user_id', 'status', 'last_edited_at']);
        });
    }

    public function down(): void
    {
        Schema::table('ads', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'creation_token']);
            $table->dropIndex(['user_id', 'status', 'last_edited_at']);
            $table->dropColumn(['campaign_name', 'builder_payload', 'current_step', 'completed_step',
                'last_edited_at', 'duplicated_from_id', 'creation_token']);
        });
    }
};
