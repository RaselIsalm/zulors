<?php

namespace App\Services\Chat;

use App\Http\Resources\User\Chat\MessageResource;
use App\Jobs\User\Chat\DeliverChatChange;
use App\Models\{Chat, ChatChange, HiddenMessage, Message, User};
use App\Services\Media\Publication\PublicationFinalizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ChatChangeJournal
{
    public function capture(object $event): void
    {
        $uuid = substr($event->broadcastOn()[0]->name, strlen('private-App.Models.Chat.'));
        $chat = Chat::where('chat_id', $uuid)->first();
        if (! $chat) return;
        $payload = json_decode(json_encode($event->broadcastWith()['data'], JSON_THROW_ON_ERROR), true);
        $kind = $event->broadcastAs();
        $messageId = $payload['message_id'] ?? $payload['id'] ?? null;
        // Resources are rebuilt for the authenticated viewer on delivery/sync.
        if (in_array($kind, ['chat.message.received', 'chat.media.ready'], true)) $payload = [];
        $this->append($chat, $kind, $payload, $messageId);
    }

    public function append(Chat $chat, string $kind, array $payload = [], ?int $messageId = null, ?int $viewerId = null): ChatChange
    {
        return DB::transaction(function () use ($chat, $kind, $payload, $messageId, $viewerId): ChatChange {
            // Serialize journal revisions per conversation until the outer mutation
            // commits. A cursor must never advance past an earlier uncommitted event.
            Chat::whereKey($chat->id)->lockForUpdate()->firstOrFail();
            $change = ChatChange::create([
                'event_uid' => (string) Str::uuid(), 'chat_id' => $chat->id,
                'kind' => $kind, 'payload' => $payload, 'message_id' => $messageId, 'viewer_id' => $viewerId,
            ]);
            // The DB journal remains recoverable even when the queue transport fails.
            DB::afterCommit(function () use ($change): void {
                try { DeliverChatChange::dispatch($change->id)->onQueue('high'); }
                catch (\Throwable $error) {
                    logger()->warning('Chat change awaiting queue recovery.', ['change_id' => $change->id, 'exception' => $error::class]);
                }
            });
            return $change;
        });
    }

    public function envelope(ChatChange $change, User $viewer): array
    {
        $data = $change->payload;
        if ($change->kind === 'chat.message.reactions.updated') {
            $message = Message::with('reactions')->find($change->message_id);
            $data['reactions'] = $message
                ? PublicationFinalizer::asActor($viewer, fn () => \App\Http\Resources\User\Timeline\ReactionCollection::make($message->reactions)->resolve())
                : [];
        }
        if (in_array($change->kind, ['chat.message.received', 'chat.media.ready'], true)) {
            $message = Message::with(['user', 'chat', 'participant', 'media', 'reactions', 'linkSnapshot', 'parent.user', 'parent.media', 'parent.participant', 'parent.linkSnapshot'])->find($change->message_id);
            $hidden = HiddenMessage::where('user_id', $viewer->id)->where('message_id', $change->message_id)->exists();
            $data = $message && ! $hidden
                ? PublicationFinalizer::asActor($viewer, fn () => json_decode(MessageResource::make($message)->toJson(), true))
                : ['message_id' => $change->message_id, 'is_hidden' => true];
        }
        return [
            'event_id' => $change->event_uid, 'revision' => $change->id,
            'chat_uuid' => $change->chat->chat_id, 'kind' => $change->kind, 'data' => $data,
        ];
    }
}
