<?php

namespace App\Observers;

use App\Models\Reaction;
use App\Services\Reaction\PostReactionMemberships;

class PostReactionMembershipObserver
{
    public function created(Reaction $reaction): void
    {
        app(PostReactionMemberships::class)->changed($reaction, false, true);
    }

    public function updated(Reaction $reaction): void
    {
        app(PostReactionMemberships::class)->changed($reaction);
    }

    public function deleted(Reaction $reaction): void
    {
        app(PostReactionMemberships::class)->changed($reaction, true);
    }
}
