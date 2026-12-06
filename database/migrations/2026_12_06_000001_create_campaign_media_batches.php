<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('campaign_media_batches', function (Blueprint $table) {
            $table->id();
            $table->uuid('token')->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('state', 16)->default('open');
            $table->timestamps();
            $table->index(['user_id', 'id']);
        });

        Schema::table('media_publications', function (Blueprint $table) {
            $table->foreignId('campaign_media_batch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('campaign_library_media_id')->nullable()->constrained('media')->nullOnDelete();
            $table->index(['campaign_media_batch_id', 'id'], 'campaign_library_batch_items');
            $table->index(['user_id', 'campaign_library_media_id'], 'campaign_library_owner_media');
        });
    }

    public function down(): void
    {
        Schema::table('media_publications', function (Blueprint $table) {
            $table->dropIndex('campaign_library_batch_items');
            $table->dropIndex('campaign_library_owner_media');
            $table->dropConstrainedForeignId('campaign_library_media_id');
            $table->dropConstrainedForeignId('campaign_media_batch_id');
        });
        Schema::dropIfExists('campaign_media_batches');
    }
};
