<?php

namespace App\Jobs\User\Chat;

use App\Enums\Call\CallStatus;
use App\Events\User\Chat\CallSessionEvent;
use App\Models\CallSession;
use App\Notifications\User\Call\MissedCallNotification;
use App\Services\Calls\CallLifecycleService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class ExpireRingingCallJob implements ShouldQueue
{
    use Queueable;

    public function __construct(private string $callUuid) {}

    public function handle(CallLifecycleService $calls): void
    {
        $callSession = CallSession::query()
            ->where('call_uuid', $this->callUuid)
            ->first();

        if(empty($callSession)) {
            return;
        }

        $callSession = $calls->finalizeWhen($callSession, function (CallSession $locked) {
            if($locked->status !== CallStatus::RINGING
                || ! $locked->expires_at
                || now()->lt($locked->expires_at)) {
                return null;
            }

            return [
                'status' => CallStatus::MISSED,
                'reason' => 'no_answer',
                'actor_user_id' => $locked->initiator_id,
            ];
        });

        if(empty($callSession)) {
            return;
        }

        try {
            event(new CallSessionEvent('call.ended', $callSession, [
                'reason' => 'no_answer',
            ]));
        }
        catch(Throwable $exception) {
            // A realtime outage must not prevent the missed-call push.
        }

        try {
            $callSession->receiver?->notify(new MissedCallNotification($callSession));
        }
        catch(Throwable $exception) {
            // Timeout cleanup should not fail because push is temporarily unavailable.
        }
    }
}
