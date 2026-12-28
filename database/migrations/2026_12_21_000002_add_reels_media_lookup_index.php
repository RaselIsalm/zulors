<?php

use App\Database\Configs\Table;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table(Table::MEDIA, function (Blueprint $table) {
            $table->index(['mediaable_type', 'mediaable_id', 'type', 'status'], 'media_reels_lookup_index');
        });
    }

    public function down(): void
    {
        Schema::table(Table::MEDIA, function (Blueprint $table) {
            $table->dropIndex('media_reels_lookup_index');
        });
    }
};
