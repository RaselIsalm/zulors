<?php

namespace App\Services\Chat;

use App\Enums\User\UserStatus;
use App\Models\Chat;
use App\Models\User;
use App\Services\Media\Publication\PublicationFinalizer;
use Illuminate\Http\Request;

/** The same contact rules apply to HTTP sends, queued media and delayed delivery. */
final class ConversationAccess
{
    public function assertExpectedActor(Request $request): void
    {
        $request->validate(['expected_actor_id' => ['nullable', 'integer', 'min:1']]);
        abort_if($request->filled('expected_actor_id')
            && $request->integer('expected_actor_id') !== (int) $request->user()->id,
            409, 'Your account changed. Reopen the conversation before sending.');
    }

    public function maySend(Chat $chat, User $actor): bool
    {
        if ($actor->status !== UserStatus::ACTIVE || ! $chat->isParticipant($actor->id)) {
            return false;
        }
        if (! $chat->type->isDirect()) {
            return true;
        }
        $others = $chat->participants()->where('user_id', '!=', $actor->id)
            ->with('user.permitSettings')->get();

        return $others->count() === 1 && $others->first()->user
            && PublicationFinalizer::canContact($actor, $others->first()->user, 'direct_messages');
    }

    public function assertMaySend(Chat $chat, User $actor): void
    {
        abort_unless($this->maySend($chat, $actor), 403, 'Messaging is unavailable for this conversation.');
    }
}
