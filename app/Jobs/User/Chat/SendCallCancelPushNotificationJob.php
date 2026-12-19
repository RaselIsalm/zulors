<?php

namespace App\Jobs\User\Chat;

use App\Models\CallSession;
use App\Services\Calls\CallPushNotificationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SendCallCancelPushNotificationJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public function __construct(private string $callUuid) {}

    public function backoff(): array
    {
        return [1, 3];
    }

    public function callUuid(): string
    {
        return $this->callUuid;
    }

    public function handle(CallPushNotificationService $notifications): void
    {
        $callSession = CallSession::query()
            ->where('call_uuid', $this->callUuid)
            ->first();

        if(empty($callSession)) {
            return;
        }

        $notifications->sendCancelIncomingNotification($callSession);
    }
}
