<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('chat_changes', function (Blueprint $table) {
            $table->id();
            $table->uuid('event_uid')->unique();
            $table->foreignId('chat_id')->constrained('chats')->cascadeOnDelete();
            $table->unsignedBigInteger('viewer_id')->nullable()->index();
            $table->unsignedBigInteger('message_id')->nullable();
            $table->string('kind', 64);
            $table->json('payload');
            $table->timestamp('dispatched_at')->nullable()->index();
            $table->timestamps();
            $table->index(['chat_id', 'id']);
        });
        Schema::create('chat_change_deliveries', function (Blueprint $table) {
            $table->foreignId('change_id')->constrained('chat_changes')->cascadeOnDelete();
            $table->unsignedBigInteger('user_id');
            $table->timestamp('delivered_at');
            $table->primary(['change_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_change_deliveries');
        Schema::dropIfExists('chat_changes');
    }
};
