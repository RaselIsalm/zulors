<?php

use App\Database\Configs\Table;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('creator_payout_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('creator_id')->unique()->constrained(Table::USERS)->cascadeOnDelete();
            $table->string('payment_method', 80);
            $table->longText('details');
            $table->string('status', 24)->default('pending');
            $table->text('review_reason')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained(Table::USERS)->nullOnDelete();
            $table->timestamp('submitted_at');
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'submitted_at']);
        });

        Schema::table('creator_qualified_views', function (Blueprint $table): void {
            $table->boolean('earning_eligible')->default(false)->after('source');
            $table->index(['earning_eligible', 'currency', 'qualified_at'], 'creator_earning_eligible_period_idx');
        });
    }

    public function down(): void
    {
        Schema::table('creator_qualified_views', function (Blueprint $table): void {
            $table->dropIndex('creator_earning_eligible_period_idx');
            $table->dropColumn('earning_eligible');
        });

        Schema::dropIfExists('creator_payout_accounts');
    }
};
