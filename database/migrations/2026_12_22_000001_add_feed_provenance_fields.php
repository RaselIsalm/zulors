<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_feed_test_account')->default(false)->index();
        });
        Schema::table('posts', function (Blueprint $table) {
            $table->string('feed_origin', 16)->default('organic')->index();
        });
    }

    public function down(): void
    {
        Schema::table('posts', fn (Blueprint $table) => $table->dropColumn('feed_origin'));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('is_feed_test_account'));
    }
};
