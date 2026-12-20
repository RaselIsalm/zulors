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

class SendChatPushNotificationJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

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

        if(! $message || ! $recipient) {
            Log::warning('Chat push skipped: recipient or message missing.', [
                'message_id' => $this->messageId,
                'recipient_id' => $this->recipientId,
                'reason' => 'resource_missing',
            ]);

            return;
        }

        $notification = new MessageReceivedNotification($message);
        $skipReason = $notification->pushSkipReason($recipient);

        if($skipReason) {
            Log::info('Chat push skipped.', [
                'message_id' => $message->id,
                'recipient_id' => $recipient->id,
                'reason' => $skipReason,
            ]);

            return;
        }

        $firebase->sendToUserOrFail(
            $recipient,
            $payloads->make($recipient, $notification),
        );

        Log::info('Chat push job completed.', [
            'message_id' => $message->id,
            'recipient_id' => $recipient->id,
        ]);
    }
}
