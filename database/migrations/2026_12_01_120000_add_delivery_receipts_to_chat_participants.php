<?php

use App\Database\Configs\Table;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if(! Schema::hasColumn(Table::CHAT_PARTICIPANTS, 'last_delivered_message_id')) {
            Schema::table(Table::CHAT_PARTICIPANTS, function (Blueprint $table) {
                $table->unsignedBigInteger('last_delivered_message_id')->default(0)->after('last_read_message_id');
            });
        }
    }

    public function down(): void
    {
        if(Schema::hasColumn(Table::CHAT_PARTICIPANTS, 'last_delivered_message_id')) {
            Schema::table(Table::CHAT_PARTICIPANTS, function (Blueprint $table) {
                $table->dropColumn('last_delivered_message_id');
            });
        }
    }
};
