<?php

use App\Database\Configs\Table;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table(Table::CHATS, function (Blueprint $table) {
            $table->index(['last_activity', 'id'], 'chats_last_activity_id_index');
        });

        Schema::table(Table::CHAT_INVITES, function (Blueprint $table) {
            $table->index(['receiver_id', 'id'], 'chat_invites_receiver_id_id_index');
        });
    }

    public function down(): void
    {
        Schema::table(Table::CHAT_INVITES, function (Blueprint $table) {
            $table->dropIndex('chat_invites_receiver_id_id_index');
        });

        Schema::table(Table::CHATS, function (Blueprint $table) {
            $table->dropIndex('chats_last_activity_id_index');
        });
    }
};
