<?php

use App\Database\Configs\Table;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table(Table::USERS, function (Blueprint $table) {
            $table->unsignedInteger('auto_test_reactions_per_post')->default(0);
        });

        Schema::table(Table::POSTS, function (Blueprint $table) {
            $table->unsignedInteger('auto_test_reactions_target')->nullable();
            $table->string('auto_test_reactions_status', 12)->nullable();
            $table->json('auto_test_reaction_users')->nullable();
            $table->index(['auto_test_reactions_status', 'id'], 'posts_auto_test_reactions_status_idx');
        });
    }

    public function down(): void
    {
        Schema::table(Table::POSTS, function (Blueprint $table) {
            $table->dropIndex('posts_auto_test_reactions_status_idx');
            $table->dropColumn(['auto_test_reactions_target', 'auto_test_reactions_status', 'auto_test_reaction_users']);
        });

        Schema::table(Table::USERS, function (Blueprint $table) {
            $table->dropColumn('auto_test_reactions_per_post');
        });
    }
};
