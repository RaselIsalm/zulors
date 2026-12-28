<?php

namespace App\Jobs\User\Chat;

use App\Models\Message;
use App\Models\User;
use App\Notifications\User\Chat\MessageReceivedNotification;
use App\Services\Notifications\FirebaseCloudMessagingService;
use App\Services\Notifications\PushNotificationPayloadFactory;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

class SendChatPushNotificationJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;
    public int $timeout = 55;

    public function __construct(
        private int $messageId,
        private int $recipientId,
    ) {
        $this->onQueue('high');
    }

    public function backoff(): array
    {
        return [5, 30];
    }

    public function handle(
        FirebaseCloudMessagingService $firebase,
        PushNotificationPayloadFactory $payloads,
    ): void {
        $message = Message::query()
            ->with(['chat.participants', 'user'])
            ->find($this->messageId);
        $recipient = User::query()->find($this->recipientId);

        if(! $message || $message->is_deleted || ! $recipient
            || (int) $message->user_id === (int) $recipient->id
            || ! $message->chat?->participants()->where('user_id', $recipient->id)->exists()) {
            Log::channel('push')->warning('Chat push skipped: recipient or message missing.', [
                'message_id' => $this->messageId,
                'recipient_id' => $this->recipientId,
                'reason' => 'resource_missing',
            ]);

            return;
        }

        $notification = new MessageReceivedNotification($message);
        if (! $message->user || ! app(\App\Services\Chat\ConversationAccess::class)->maySend($message->chat, $message->user)) {
            return;
        }
        $skipReason = $notification->pushSkipReason($recipient);

        if($skipReason) {
            Log::channel('push')->info('Chat push skipped.', [
                'message_id' => $message->id,
                'recipient_id' => $recipient->id,
                'reason' => $skipReason,
            ]);

            return;
        }

        $tokens = $recipient->pushTokens()->active()->where('provider', 'fcm')->get();
        if($tokens->isEmpty()) {
            Log::channel('push')->info('Chat push skipped.', [
                'message_id' => $message->id, 'recipient_id' => $recipient->id,
                'reason' => 'no_active_token',
            ]);
            return;
        }
        $payload = $payloads->make($recipient, $notification);
        $failure = null;
        foreach($tokens as $token) {
            $key = "chat-push:{$message->id}:{$recipient->id}:{$token->id}";
            $lock = Cache::lock($key.':lock', 60);
            if(! $lock->get()) {
                $failure = new RuntimeException('Chat push delivery is already in progress.');
                continue;
            }
            try {
                if(Cache::has($key)) continue;
                // Re-check ownership after obtaining the lock: a token may have moved
                // to another account while this job was waiting in the queue.
                $token->refresh();
                if($token->revoked_at || (int) $token->user_id !== (int) $recipient->id) continue;
                if($firebase->sendToToken($token, $payload, true)) {
                    Cache::put($key, true, now()->addDays(7));
                }
            } catch(Throwable $exception) {
                $failure = $exception;
            } finally {
                $lock->release();
            }
        }
        if($failure) {
            Log::channel('push')->warning('Chat push retry scheduled.', [
                'message_id' => $message->id, 'recipient_id' => $recipient->id,
                'reason' => 'transient_failure',
            ]);
            throw $failure;
        }

        Log::channel('push')->info('Chat push job completed.', [
            'message_id' => $message->id,
            'recipient_id' => $recipient->id,
        ]);
    }
}
