<?php

namespace App\Console\Commands\Chat;

use App\Models\{ChatChange, Media, Message};
use Illuminate\Console\Command;

final class MessengerHealth extends Command
{
    protected $signature = 'messenger:health {--json}';
    protected $description = 'Read-only Messenger journal and playback health; does not mutate or retry jobs.';
    public function handle(): int
    {
        $pending = ChatChange::whereNull('dispatched_at');
        $oldest = (clone $pending)->min('created_at');
        $playback = Media::where('mediaable_type', Message::class);
        $data = [
            'pending_events' => (clone $pending)->count(),
            'oldest_event_age_seconds' => $oldest ? (int) \Carbon\Carbon::parse($oldest)->diffInSeconds(now()) : 0,
            'playback_waiting' => (clone $playback)->whereIn('metadata->chat_compatibility->state', ['queued', 'retry'])->count(),
            'playback_processing' => (clone $playback)->where('metadata->chat_compatibility->state', 'processing')->count(),
            'playback_failed' => (clone $playback)->where('metadata->chat_compatibility->state', 'failed')->count(),
        ];
        $this->line(json_encode($data, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        return $data['oldest_event_age_seconds'] > 120 ? self::FAILURE : self::SUCCESS;
    }
}
