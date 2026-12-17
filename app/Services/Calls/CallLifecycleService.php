<?php

namespace App\Services\Calls;

use App\Enums\Call\CallStatus;
use App\Enums\Chat\MessageType;
use App\Events\User\Chat\MessageReceivedEvent;
use App\Models\CallSession;
use App\Models\Message;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Closure;
use Throwable;

class CallLifecycleService
{
    /**
     * Serialize call admission on the participant rows. Every call start and
     * answer path uses this lock before checking/claiming an active session.
     */
    public function lockUsersForCall(array $userIds): void
    {
        User::query()
            ->whereIn('id', array_values(array_unique(array_map('intval', $userIds))))
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id']);
    }

    /** @return array{call: CallSession, changed: bool, expired: bool} */
    public function answerIncoming(CallSession $callSession, int $userId): array
    {
        return DB::transaction(function () use ($callSession, $userId) {
            $this->lockUsersForCall([$userId]);
            $locked = CallSession::query()->whereKey($callSession->id)->lockForUpdate()->firstOrFail();

            if($locked->receiver_id !== $userId) {
                abort(403, 'Only the receiver can answer this call.');
            }

            if($locked->status !== CallStatus::RINGING) {
                return ['call' => $locked->fresh(['chat', 'initiator', 'receiver']), 'changed' => false, 'expired' => false];
            }

            if($this->incomingCallExpired($locked)) {
                $this->finalizeLocked($locked, CallStatus::MISSED, 'no_answer', $locked->initiator_id);

                return ['call' => $locked->fresh(['chat', 'initiator', 'receiver']), 'changed' => true, 'expired' => true];
            }

            $locked->forceFill([
                'status' => CallStatus::ACCEPTED,
                'answered_at' => now(),
            ])->save();

            $locked->participants()->where('user_id', $userId)->update([
                'status' => CallStatus::ACCEPTED,
                'joined_at' => now(),
            ]);

            return ['call' => $locked->fresh(['chat', 'initiator', 'receiver']), 'changed' => true, 'expired' => false];
        });
    }

    /** @return array{call: CallSession, changed: bool, expired: bool} */
    public function declineIncoming(CallSession $callSession, int $userId): array
    {
        return DB::transaction(function () use ($callSession, $userId) {
            $this->lockUsersForCall([$userId]);
            $locked = CallSession::query()->whereKey($callSession->id)->lockForUpdate()->firstOrFail();

            if($locked->receiver_id !== $userId) {
                abort(403, 'Only the receiver can decline this call.');
            }

            if($locked->status !== CallStatus::RINGING) {
                return ['call' => $locked->fresh(['chat', 'initiator', 'receiver']), 'changed' => false, 'expired' => false];
            }

            $expired = $this->incomingCallExpired($locked);
            $this->finalizeLocked(
                $locked,
                $expired ? CallStatus::MISSED : CallStatus::DECLINED,
                $expired ? 'no_answer' : 'declined',
                $expired ? $locked->initiator_id : $userId
            );

            return ['call' => $locked->fresh(['chat', 'initiator', 'receiver']), 'changed' => true, 'expired' => (bool) $expired];
        });
    }

    /** Re-evaluate the transition against the row while holding its lock. */
    public function finalizeWhen(CallSession $callSession, Closure $resolve): ?CallSession
    {
        return DB::transaction(function () use ($callSession, $resolve) {
            $locked = CallSession::query()->whereKey($callSession->id)->lockForUpdate()->first();

            if(empty($locked) || $locked->status->isFinal()) {
                return null;
            }

            $resolution = $resolve($locked);

            if(empty($resolution)) {
                return null;
            }

            $this->finalizeLocked(
                $locked,
                $resolution['status'],
                $resolution['reason'] ?? null,
                $resolution['actor_user_id'] ?? null
            );

            return $locked->fresh(['chat', 'initiator', 'receiver']);
        });
    }

    public function finalize(CallSession $callSession, CallStatus $status, ?string $reason = null, ?int $actorUserId = null): ?Message
    {
        return DB::transaction(function () use ($callSession, $status, $reason, $actorUserId) {
            $lockedCallSession = CallSession::query()
                ->whereKey($callSession->id)
                ->lockForUpdate()
                ->first();

            if(empty($lockedCallSession) || $lockedCallSession->status->isFinal()) {
                return null;
            }

            return $this->finalizeLocked($lockedCallSession, $status, $reason, $actorUserId);
        });
    }

    private function finalizeLocked(CallSession $callSession, CallStatus $status, ?string $reason, ?int $actorUserId): ?Message
    {
        $endedAt = now();

        $callSession->forceFill([
            'status' => $status,
            'end_reason' => $reason,
            'ended_at' => $endedAt,
        ])->save();

        $callSession->participants()->update([
            'status' => $status,
            'left_at' => $endedAt,
        ]);

        return $this->createCallMessage($callSession->fresh(['chat.participants', 'initiator', 'receiver']), $actorUserId);
    }

    private function incomingCallExpired(CallSession $callSession): bool
    {
        if($callSession->expires_at) {
            return $callSession->expires_at->lte(now());
        }

        return empty($callSession->started_at)
            || $callSession->started_at->lte(now()->subSeconds(StaleCallCleanupService::RING_TIMEOUT_SECONDS));
    }

    public function createCallMessage(CallSession $callSession, ?int $actorUserId = null): ?Message
    {
        $metadata = $callSession->metadata ?: [];

        if(! empty($metadata['message_id'])) {
            return null;
        }

        $chatData = $callSession->chat;
        $messageUserId = $actorUserId ?: $callSession->initiator_id;
        $participantId = $chatData->participants()->where('user_id', $messageUserId)->value('id')
            ?: $chatData->participants()->where('user_id', $callSession->initiator_id)->value('id');

        if(empty($participantId)) {
            return null;
        }

        $message = $chatData->messages()->create([
            'chat_uuid' => $chatData->chat_id,
            'user_id' => $messageUserId,
            'participant_id' => $participantId,
            'content' => $this->messageText($callSession),
            'type' => MessageType::CALL,
            'text_language' => 'en',
        ]);

        $metadata['message_id'] = $message->id;
        $callSession->forceFill([
            'metadata' => $metadata,
        ])->save();

        $chatData->update([
            'last_activity' => now(),
        ]);

        $message = $this->loadRealtimeRelations($message);

        try {
            DB::afterCommit(function () use ($message) {
                event(new MessageReceivedEvent($message));
            });
        }
        catch(Throwable $exception) {
            // Call history should be saved even if realtime delivery is unavailable.
        }

        return $message;
    }

    private function messageText(CallSession $callSession): string
    {
        if($callSession->status === CallStatus::MISSED) {
            return 'Missed voice call';
        }

        if($callSession->status === CallStatus::DECLINED) {
            return 'Voice call declined';
        }

        if($callSession->status === CallStatus::FAILED) {
            return 'Voice call failed';
        }

        if($callSession->status === CallStatus::BUSY) {
            return 'Voice call busy';
        }

        $duration = $this->durationText($callSession);

        return $duration ? "Voice call ended · {$duration}" : 'Voice call ended';
    }

    private function durationText(CallSession $callSession): ?string
    {
        if(empty($callSession->connected_at) || empty($callSession->ended_at)) {
            return null;
        }

        $seconds = max(0, $callSession->connected_at->diffInSeconds($callSession->ended_at));
        $minutes = floor($seconds / 60);
        $remainingSeconds = $seconds % 60;

        return sprintf('%02d:%02d', $minutes, $remainingSeconds);
    }

    private function loadRealtimeRelations(Message $messageData): Message
    {
        return $messageData->load([
            'reactions',
            'media',
            'participant',
            'user:id,first_name,last_name,username,avatar,verified',
            'parent.user:id,first_name,last_name,username,avatar,verified',
            'parent.participant',
            'parent.media',
            'parent.linkSnapshot',
            'linkSnapshot'
        ]);
    }
}
