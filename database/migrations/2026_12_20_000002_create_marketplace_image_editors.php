<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('marketplace_image_editors', function (Blueprint $table) {
            $table->id();
            $table->uuid('token')->unique();
            $table->unsignedBigInteger('product_id')->index();
            $table->unsignedBigInteger('user_id');
            $table->json('baseline');
            $table->string('state', 16)->default('open');
            $table->timestamps();
            $table->index(['product_id', 'state']);
        });
        Schema::create('marketplace_image_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('editor_id')->constrained('marketplace_image_editors')->cascadeOnDelete();
            $table->string('key', 48);
            $table->unsignedBigInteger('media_id')->nullable();
            $table->string('state', 16);
            $table->unsignedInteger('position')->default(0);
            $table->uuid('attempt')->nullable();
            $table->string('disk')->nullable();
            $table->string('prefix')->nullable();
            $table->json('asset')->nullable();
            $table->timestamps();
            $table->unique(['editor_id', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('marketplace_image_items');
        Schema::dropIfExists('marketplace_image_editors');
    }
};
