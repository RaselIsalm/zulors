<?php

namespace App\Services\Timeline;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

final class FeedPolicy
{
    public function enabled(?User $viewer = null): bool
    {
        return (bool) config('feed.enabled') || ($viewer && in_array((string) $viewer->id,
            array_map('strval', config('feed.pilot_user_ids', [])), true));
    }

    public function includesSynthetic(?User $viewer): bool
    {
        return $viewer && in_array((string) $viewer->id,
            array_map('strval', config('feed.synthetic_viewer_ids', [])), true);
    }

    public function apply(Builder $query, ?User $viewer): Builder
    {
        // Feed provenance describes how content was created, not whether an
        // otherwise public, active post is eligible to appear in a timeline.
        // Real and confirmed QA posts share the same visibility/moderation rules.
        return $query;
    }

    public function cacheVersion(?User $viewer): string
    {
        return config('feed.policy_version').($this->includesSynthetic($viewer) ? ':qa' : ':general');
    }
}
