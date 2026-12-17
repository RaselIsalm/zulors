<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('post_test_reaction_requests', function (Blueprint $table): void {
            $table->foreignId('post_id')->constrained()->cascadeOnDelete();
            $table->primary('post_id');
            $table->unsignedBigInteger('requested_by');
            $table->uuid('attempt');
            $table->unsignedInteger('target');
            $table->string('status', 12);
            $table->unsignedInteger('added')->nullable();
            $table->unsignedInteger('total')->nullable();
            $table->timestamps();
            $table->index(['status', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('post_test_reaction_requests');
    }
};
