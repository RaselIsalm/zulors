<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropForeign(['parent_id']);
            $table->dropForeign(['participant_id']);
        });
        Schema::table('messages', function (Blueprint $table) {
            $table->unsignedBigInteger('participant_id')->nullable()->change();
        });
        Schema::table('messages', function (Blueprint $table) {
            $table->foreign('parent_id')->references('id')->on('messages')->nullOnDelete();
            $table->foreign('participant_id')->references('id')->on('chat_participants')->nullOnDelete();
        });
    }

    public function down(): void
    {
        // Null participants represent retained history. Reinstating CASCADE or
        // NOT NULL would destroy it; this safety migration is forward-only.
    }
};
