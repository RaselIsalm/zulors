<?php

namespace App\Observers;

use App\Enums\Post\AutoTestReactionStatus;
use App\Enums\Post\PostStatus;
use App\Jobs\User\Timeline\PublishAutoTestReactions;
use App\Models\Post;
use Throwable;

class PostAutoTestReactionObserver
{
    public function saving(Post $post): void
    {
        if (app()->environment('staging') || $post->status !== PostStatus::ACTIVE || $post->auto_test_reactions_status !== null) {
            return;
        }

        if ($post->exists && (! $post->isDirty('status') || ! in_array($post->getOriginal('status'), [
            PostStatus::DRAFT, PostStatus::PROCESSING_VIDEO, PostStatus::PUBLISHED,
        ], true))) {
            return;
        }

        $author = $post->user()->first(['id', 'role', 'status', 'auto_test_reactions_per_post']);
        if ($author?->canUseAutoTestReactions() && $author->auto_test_reactions_per_post > 0) {
            $post->auto_test_reactions_target = $author->auto_test_reactions_per_post;
            $post->auto_test_reactions_status = AutoTestReactionStatus::PENDING;
        }
    }

    public function created(Post $post): void
    {
        $post->forceFill(['reaction_memberships_ready_at' => now()])->saveQuietly();
        $this->dispatchWhenPending($post);
    }

    public function updated(Post $post): void
    {
        if ($post->wasChanged('auto_test_reactions_status')) {
            $this->dispatchWhenPending($post);
        }
    }

    private function dispatchWhenPending(Post $post): void
    {
        if (! app()->environment('staging') && $post->auto_test_reactions_status === AutoTestReactionStatus::PENDING) {
            $postId = $post->id;
            $post->getConnection()->afterCommit(static function () use ($postId): void {
                try {
                    PublishAutoTestReactions::dispatch($postId);
                } catch (Throwable $exception) {
                    // The scheduler will redispatch the pending post when the queue is available.
                    report($exception);
                }
            });
        }
    }
}
