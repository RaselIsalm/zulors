<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ads', function (Blueprint $table) {
            $table->uuid('creative_upload_id')->nullable();
            $table->timestamp('creative_submitted_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ads', fn (Blueprint $table) => $table->dropColumn(['creative_upload_id', 'creative_submitted_at']));
    }
};
