<?php

use App\Enums\Ad\CampaignStatus;
use App\Models\Ad;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ads', function (Blueprint $table) {
            $table->string('campaign_status', 24)->default('draft');
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->unsignedInteger('delivery_generation')->default(0);
            $table->json('campaign_audience')->nullable();
            $table->index(['campaign_status', 'id']);
            $table->index(['user_id', 'campaign_status']);
            $table->index(['campaign_status', 'last_show_at'], 'ads_campaign_delivery_index');
        });

        DB::table('ads')->select(['id', 'status', 'approval', 'archived_at', 'start_at', 'end_at',
            'spent_budget', 'total_budget', 'pause_reason', 'renew_once', 'renewal_outcome'])->eachById(function (object $row) {
            $state = CampaignStatus::fromCampaign(new Ad((array) $row));
            if ($state !== CampaignStatus::DRAFT) {
                DB::table('ads')->where('id', $row->id)->update(['campaign_status' => $state->value]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('ads', function (Blueprint $table) {
            $table->dropIndex(['campaign_status', 'id']);
            $table->dropIndex(['user_id', 'campaign_status']);
            $table->dropIndex('ads_campaign_delivery_index');
            $table->dropConstrainedForeignId('approved_by');
            $table->dropColumn(['campaign_status', 'approved_at', 'delivery_generation', 'campaign_audience']);
        });
    }
};
