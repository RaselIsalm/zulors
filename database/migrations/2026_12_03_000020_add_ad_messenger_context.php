<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('ads', function (Blueprint $table) {
            $table->string('message_greeting', 250)->nullable();
        });
        Schema::table('messages', function (Blueprint $table) {
            $table->json('ad_context')->nullable();
        });
        Schema::create('ad_messenger_attributions', function (Blueprint $table) {
            $table->unsignedBigInteger('ad_id');
            $table->unsignedBigInteger('viewer_id');
            $table->timestamp('opened_at');
            $table->unsignedBigInteger('first_message_id')->nullable();
            $table->primary(['ad_id', 'viewer_id']);
        });
        Schema::create('ad_messenger_send_retries', function (Blueprint $table) {
            $table->unsignedBigInteger('chat_id');
            $table->unsignedBigInteger('viewer_id');
            $table->uuid('client_uid');
            $table->char('payload_hash', 64);
            $table->unsignedBigInteger('message_id');
            $table->primary(['chat_id', 'viewer_id', 'client_uid'], 'ad_messenger_send_retry_key');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ad_messenger_send_retries');
        Schema::dropIfExists('ad_messenger_attributions');
        Schema::table('messages', fn (Blueprint $table) => $table->dropColumn('ad_context'));
        Schema::table('ads', fn (Blueprint $table) => $table->dropColumn('message_greeting'));
    }
};
