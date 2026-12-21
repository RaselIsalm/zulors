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
        if (!$this->enabled($viewer) || $this->includesSynthetic($viewer)) return $query;

        return $query->where('feed_origin', '!=', 'synthetic')
            ->whereHas('user', fn (Builder $authors) => $authors->where('is_feed_test_account', false));
    }

    public function cacheVersion(?User $viewer): string
    {
        return $this->enabled($viewer)
            ? config('feed.policy_version').($this->includesSynthetic($viewer) ? ':qa' : ':general')
            : 'legacy';
    }
}
