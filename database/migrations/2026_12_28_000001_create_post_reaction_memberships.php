<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('post_reaction_memberships', function (Blueprint $table) {
            $table->foreignId('post_id')->constrained('posts')->cascadeOnDelete();
            $table->unsignedBigInteger('user_id');
            $table->string('unified_id', 32);
            $table->unique(['post_id', 'user_id', 'unified_id'], 'post_reactor_unique');
            $table->index(['post_id', 'unified_id', 'user_id'], 'post_reactor_emoji');
        });
        Schema::table('posts', fn (Blueprint $table) => $table->timestamp('reaction_memberships_ready_at')->nullable());
    }

    public function down(): void
    {
        Schema::dropIfExists('post_reaction_memberships');
        Schema::table('posts', fn (Blueprint $table) => $table->dropColumn('reaction_memberships_ready_at'));
    }
};
