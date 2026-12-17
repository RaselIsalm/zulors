<?php

namespace App\Services\TestContent;

use App\Enums\User\UserStatus;
use App\Models\Post;
use App\Models\User;

class StagingPostTestReactions
{
    public static function enabled(): bool
    {
        return app()->environment('staging') && config('post.reactions.staging_test_reactions_enabled');
    }

    public static function canManage(?User $user): bool
    {
        return self::enabled() && $user?->isRoot() && $user->status === UserStatus::ACTIVE;
    }

    public static function currentTotal(Post $post): int
    {
        $groups = $post->auto_test_reaction_users ?? [];
        if ($groups === []) {
            return 0;
        }

        $excluded = $post->reactions->pluck('users')->collapse()->push($post->user_id)->all();

        return count(array_diff(array_unique(array_merge(...array_values($groups))), $excluded));
    }
}
