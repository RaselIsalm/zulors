<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cashouts', function (Blueprint $table): void {
            $table->string('payment_reference', 160)->nullable()->after('reviewer_notes');
            $table->uuid('request_key')->nullable()->unique()->after('request_code');
        });
    }

    public function down(): void
    {
        Schema::table('cashouts', function (Blueprint $table): void {
            $table->dropColumn('payment_reference');
            $table->dropUnique(['request_key']);
            $table->dropColumn('request_key');
        });
    }
};
