<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('binance_sender_bindings', function (Blueprint $table) {
            $table->foreignId('deposit_id')->primary()->constrained('binance_deposits')->cascadeOnDelete();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('reviewer_id');
            $table->string('sender', 42);
            $table->text('evidence');
            $table->timestamp('created_at');
            $table->timestamp('checked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('binance_sender_bindings');
    }
};
