<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasIndex('users', ['username'])) {
            Schema::table('users', function (Blueprint $table): void {
                $table->index('username', 'users_username_lookup_idx');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('users', 'users_username_lookup_idx')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->dropIndex('users_username_lookup_idx');
            });
        }
    }
};
