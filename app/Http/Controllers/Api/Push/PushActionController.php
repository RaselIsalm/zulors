<?php

namespace App\Http\Controllers\Api\Push;

use App\Enums\Call\CallStatus;
use App\Enums\Chat\MessageType;
use App\Events\User\Chat\CallSessionEvent;
use App\Events\User\Chat\MessageReadEvent;
use App\Events\User\Chat\MessageReceivedEvent;
use App\Jobs\User\Chat\SendChatPushNotificationJob;
use App\Http\Controllers\Controller;
use App\Http\Resources\User\Chat\CallSessionResource;
use App\Http\Resources\User\Chat\MessageResource;
use App\Models\CallSession;
use App\Models\Chat;
use App\Models\HiddenChat;
use App\Models\User;
use App\Notifications\User\Chat\MessageReceivedNotification;
use App\Rules\X\XRule;
use App\Services\Calls\CallLifecycleService;
use App\Services\Calls\CallPushNotificationService;
use App\Services\Notifications\NotificationActionTokenService;
use App\Services\Notifications\UnreadBadgeCountService;
use App\Traits\Http\Api\SupportsApiResponses;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Throwable;

class PushActionController extends Controller
{
    use SupportsApiResponses;

    public function reply(Request $request, NotificationActionTokenService $tokens, UnreadBadgeCountService $badges)
    {
        $validator = Validator::make($request->all(), [
            'token' => ['required', 'string'],
            'content' => ['required', 'string', 'min:1', XRule::join('max', config('chat.message.validation.content.max'))],
        ]);

        if($validator->fails()) {
            return $this->throwValidationError($validator);
        }

        $payload = $tokens->verify((string) $request->input('token'), 'reply');
        [$user, $chat] = $this->resolveActionContext($payload);
        return \Illuminate\Support\Facades\DB::transaction(function () use ($request, $payload, $user, $chat, $badges) {
            return \App\Services\Media\Publication\PublicationFinalizer::asActor($user, function () use ($request, $payload, $user, $chat, $badges) {
                Chat::whereKey($chat->id)->lockForUpdate()->firstOrFail();
                app(\App\Services\Chat\ConversationAccess::class)->assertMaySend($chat, $user);
                $uid = 'push:'.$payload['nonce'];
                $hash = hash('sha256', $request->string('content')->toString());
                $message = $chat->messages()->where('user_id', $user->id)->where('client_uid', $uid)->first();
                if ($message) abort_unless(hash_equals((string) $message->client_payload_hash, $hash), 409, 'This notification reply was already used for different content.');
                else {
                    $message = $chat->messages()->create([
                        'content' => e($request->string('content')->toString()), 'user_id' => $user->id, 'chat_uuid' => $chat->chat_id,
                        'participant_id' => $chat->participants()->where('user_id', $user->id)->value('id'), 'type' => MessageType::TEXT,
                        'text_language' => detect_text_language($request->string('content')->toString()), 'client_uid' => $uid, 'client_payload_hash' => $hash,
                    ]);
                    $chat->update(['last_activity' => now()]);
                    if ($chat->type->isDirect()) HiddenChat::where('chat_id', $chat->id)->delete();
                    app(\App\Services\Chat\ChatChangeJournal::class)->append($chat, 'chat.message.received', [], $message->id);
                }
                return $this->responseSuccess(['data' => [
                    'message' => MessageResource::make($this->loadMessageRealtimeRelations($message))->resolve(),
                    'badge_count' => $badges->forUser($user),
                ]]);
            });
        }, 3);
    }

    public function read(Request $request, NotificationActionTokenService $tokens, UnreadBadgeCountService $badges)
    {
        $validator = Validator::make($request->all(), [
            'token' => ['required', 'string'],
        ]);

        if($validator->fails()) {
            return $this->throwValidationError($validator);
        }

        $payload = $tokens->verify((string) $request->input('token'), 'read');
        [$user, $chat] = $this->resolveActionContext($payload);
        $participant = $chat->participants()->where('user_id', $user->id)->firstOrFail();
        $lastMessage = ! empty($payload['message_id']) ? $chat->messages()->whereKey($payload['message_id'])->first() : null;
        $statusUpdated = false;

        if($lastMessage && $participant->last_read_message_id < $lastMessage->id) {
            $statusUpdated = true;

            $participant->update([
                'last_read_message_id' => $lastMessage->id,
                'last_read_at' => now(),
            ]);

            try {
                event(new MessageReadEvent([
                    'chat_uuid' => $chat->chat_id,
                    'user_id' => $user->id,
                    'last_read_message_id' => $lastMessage->id,
                ]));
            }
            catch(Throwable $exception) {
                // Pass.
            }
        }

        return $this->responseSuccess([
            'data' => [
                'status_updated' => $statusUpdated,
                'badge_count' => $badges->forUser($user),
            ],
        ]);
    }

    public function muteChat(Request $request, NotificationActionTokenService $tokens)
    {
        $validator = Validator::make($request->all(), [
            'token' => ['required', 'string'],
            'duration_minutes' => ['nullable', 'integer', 'min:15', 'max:43200'],
        ]);

        if($validator->fails()) {
            return $this->throwValidationError($validator);
        }

        $payload = $tokens->verify((string) $request->input('token'), 'mute');
        [$user, $chat] = $this->resolveActionContext($payload);
        $mutedUntil = now()->addMinutes($request->integer('duration_minutes', 480));

        $chat->participants()
            ->where('user_id', $user->id)
            ->update([
                'notifications_muted_until' => $mutedUntil,
            ]);

        return $this->responseSuccess([
            'data' => [
                'chat_id' => $chat->chat_id,
                'muted_until' => $mutedUntil->toIso8601String(),
            ],
        ]);
    }

    public function answerCall(Request $request, NotificationActionTokenService $tokens, CallLifecycleService $calls, CallPushNotificationService $callPushNotifications)
    {
        $validator = Validator::make($request->all(), [
            'token' => ['required', 'string'],
        ]);

        if($validator->fails()) {
            return $this->throwValidationError($validator);
        }

        $payload = $tokens->verify((string) $request->input('token'), 'answer');
        [$user, $chat, $callSession] = $this->resolveCallActionContext($payload);

        if($callSession->receiver_id !== $user->id) {
            return $this->responseError([
                'message' => 'Only the receiver can answer this call.',
            ], Response::HTTP_FORBIDDEN);
        }

        $result = $calls->answerIncoming($callSession, (int) $user->id);
        $callSession = $result['call'];

        if($result['changed']) {
            try {
                $callPushNotifications->cancelIncomingNotification($callSession);
                event(new CallSessionEvent($result['expired'] ? 'call.ended' : 'call.answered', $callSession, $result['expired'] ? [
                    'reason' => 'no_answer',
                ] : []));
            }
            catch(Throwable $exception) {
                // Notification actions should not fail because realtime delivery is temporarily unavailable.
            }
        }

        return $this->responseSuccess([
            'data' => [
                'call' => CallSessionResource::make($callSession->fresh(['chat', 'initiator', 'receiver'])),
            ],
        ]);
    }

    public function declineCall(Request $request, NotificationActionTokenService $tokens, CallLifecycleService $calls, CallPushNotificationService $callPushNotifications)
    {
        $validator = Validator::make($request->all(), [
            'token' => ['required', 'string'],
        ]);

        if($validator->fails()) {
            return $this->throwValidationError($validator);
        }

        $payload = $tokens->verify((string) $request->input('token'), 'decline');
        [$user, $chat, $callSession] = $this->resolveCallActionContext($payload);

        if($callSession->receiver_id !== $user->id) {
            return $this->responseError([
                'message' => 'Only the receiver can decline this call.',
            ], Response::HTTP_FORBIDDEN);
        }

        $result = $calls->declineIncoming($callSession, (int) $user->id);
        $callSession = $result['call'];

        if($result['changed']) {
            try {
                $callPushNotifications->cancelIncomingNotification($callSession);
                event(new CallSessionEvent($result['expired'] ? 'call.ended' : 'call.declined', $callSession, [
                    'reason' => $result['expired'] ? 'no_answer' : 'declined',
                ]));
            }
            catch(Throwable $exception) {
                // Notification actions should not fail because realtime delivery is temporarily unavailable.
            }
        }

        return $this->responseSuccess([
            'data' => [
                'call' => CallSessionResource::make($callSession->fresh(['chat', 'initiator', 'receiver'])),
            ],
        ]);
    }

    private function resolveActionContext(array $payload): array
    {
        $user = User::active()->findOrFail((int) $payload['user_id']);
        $chat = Chat::query()
            ->where('chat_id', $payload['chat_uuid'])
            ->whereHas('participants', fn ($query) => $query->where('user_id', $user->id))
            ->firstOrFail();

        return [$user, $chat];
    }

    private function resolveCallActionContext(array $payload): array
    {
        [$user, $chat] = $this->resolveActionContext($payload);

        $callSession = CallSession::query()
            ->where('call_uuid', $payload['call_uuid'] ?? null)
            ->where('chat_id', $chat->id)
            ->whereHas('participants', fn ($query) => $query->where('user_id', $user->id))
            ->with(['chat', 'initiator', 'receiver'])
            ->firstOrFail();

        return [$user, $chat, $callSession];
    }

    private function loadMessageRealtimeRelations($message)
    {
        return $message->load([
            'reactions',
            'media',
            'participant',
            'user:id,first_name,last_name,username,avatar,verified',
            'parent.user:id,first_name,last_name,username,avatar,verified',
            'parent.participant',
            'parent.media',
            'parent.linkSnapshot',
            'linkSnapshot',
        ]);
    }
}
