<?php

namespace App\Jobs\User\Chat;

use App\Events\User\Chat\ChatChangedEvent;
use App\Models\ChatChange;
use App\Services\Chat\ChatChangeJournal;
use App\Services\Chat\ConversationAccess;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

final class DeliverChatChange implements ShouldQueue
{
    use Queueable;
    public int $tries = 8;
    public int $timeout = 30;
    public function __construct(public int $changeId) {}
    public function backoff(): array { return [2, 5, 15, 30, 60, 120, 300]; }
    public function middleware(): array
    {
        return [(new \Illuminate\Queue\Middleware\WithoutOverlapping('chat-change-'.$this->changeId))->releaseAfter(5)->expireAfter(60)];
    }

    public function handle(ChatChangeJournal $journal): void
    {
        $change = ChatChange::with('chat.participants.user')->find($this->changeId);
        if (! $change || $change->dispatched_at || ! $change->chat) return;
        foreach ($change->chat->participants as $participant) {
            $viewer = $participant->user;
            if (! $viewer || ($change->viewer_id && (int) $change->viewer_id !== (int) $viewer->id)) continue;
            if (! $change->chat->participants()->where('user_id', $viewer->id)->exists()) continue;
            if (DB::table('chat_change_deliveries')->where('change_id', $change->id)->where('user_id', $viewer->id)->exists()) continue;
            if ($change->kind === 'chat.message.received' && $change->message_id) {
                $message = \App\Models\Message::with('user', 'chat', 'media')->find($change->message_id);
                $hidden = \App\Models\HiddenMessage::where('message_id', $change->message_id)->where('user_id', $viewer->id)->exists();
                if ($message && ! $message->is_deleted && ! $hidden && (int) $message->user_id !== (int) $viewer->id
                    && ! data_get($message->media?->metadata, 'publication_id')) {
                    if (! $message->user || ! app(ConversationAccess::class)->maySend($message->chat, $message->user)) continue;
                    SendChatPushNotificationJob::dispatch($change->message_id, (int) $viewer->id)->onQueue('high');
                    \App\Services\Media\Publication\PublicationFinalizer::asActor($viewer, function () use ($viewer, $message): void {
                        $viewer->notify(new \App\Notifications\User\Chat\MessageReceivedNotification($message, false));
                    });
                }
                // Media publication events already own notification/push delivery.
                // Text push has its own claim and rechecks block/membership policy.
            }
            event(new ChatChangedEvent((int) $viewer->id, $journal->envelope($change, $viewer)));
            DB::table('chat_change_deliveries')->insertOrIgnore([
                'change_id' => $change->id, 'user_id' => $viewer->id, 'delivered_at' => now(),
            ]);
        }
        $change->update(['dispatched_at' => now()]);
    }
}
