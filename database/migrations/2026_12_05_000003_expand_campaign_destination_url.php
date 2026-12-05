<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ads', fn (Blueprint $table) => $table->string('target_url', 320)->nullable()->change());
    }

    public function down(): void
    {
        Schema::table('ads', fn (Blueprint $table) => $table->string('target_url', 255)->nullable()->change());
    }
};
