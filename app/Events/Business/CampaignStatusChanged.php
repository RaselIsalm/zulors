<?php

namespace App\Events\Business;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Support\Facades\DB;

class CampaignStatusChanged implements ShouldBroadcastNow
{
    public function __construct(private int $owner, private bool $moderationChanged) {}

    public static function afterCommit(int $owner, bool $moderationChanged): void
    {
        if (!config('realtime.reverb.enabled')) return;

        DB::afterCommit(static function () use ($owner, $moderationChanged) {
            try {
                event(new self($owner, $moderationChanged));
            } catch (\Throwable $error) {
                report($error);
            }
        });
    }

    public function broadcastOn(): array
    {
        return [new PrivateChannel('App.Models.User.'.$this->owner),
            ...($this->moderationChanged ? [new PrivateChannel('admin.campaigns')] : [])];
    }

    public function broadcastAs(): string
    {
        return 'campaign.status.changed';
    }

    public function broadcastWith(): array
    {
        return [];
    }
}
