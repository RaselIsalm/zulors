<?php

namespace App\Jobs\Ad;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;

class ProcessPostCampaignAttribution implements ShouldQueue
{
    use Dispatchable, Queueable;
    public int $tries = 8;
    public int $timeout = 30;
    public function __construct(public readonly int $id) { $this->onQueue('default'); }
    public function backoff(): array { return [5, 30, 120, 300, 900, 1800, 3600]; }
    public function handle(\App\Services\Ad\PostCampaignAttribution $service): void
    {
        DB::table('post_campaign_outbox')->where('id', $this->id)->whereNull('processed_at')
            ->increment('attempts', 1, ['next_attempt_at' => now()->addMinutes(10), 'updated_at' => now()]);
        try { $service->process($this->id); }
        catch (\Throwable $error) {
            DB::table('post_campaign_outbox')->where('id', $this->id)->update(['last_error' => mb_substr($error->getMessage(), 0, 1000)]);
            throw $error;
        }
    }
}
