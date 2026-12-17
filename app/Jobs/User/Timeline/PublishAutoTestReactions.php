<?php

namespace App\Jobs\User\Timeline;

use App\Enums\Post\AutoTestReactionStatus;
use App\Enums\Post\PostStatus;
use App\Events\User\Timeline\PostUpdatedEvent;
use App\Models\Post;
use App\Models\User;
use App\Services\TestContent\BulkTestAccountEngagementPublisher;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class PublishAutoTestReactions implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public int $tries = 3;
    public int $timeout = 30;
    public int $uniqueFor = 300;
    public array $backoff = [10, 30];

    public function __construct(public readonly int $postId)
    {
        $this->onQueue('default');
    }

    public function uniqueId(): string
    {
        return (string) $this->postId;
    }

    public function handle(BulkTestAccountEngagementPublisher $publisher): void
    {
        if (app()->environment('staging')) {
            return;
        }

        $post = DB::transaction(function () use ($publisher): ?Post {
            $authorId = Post::query()->whereKey($this->postId)->value('user_id');
            if ($authorId === null) {
                return null;
            }

            $author = User::query()->lockForUpdate()->find($authorId);
            $post = Post::query()->lockForUpdate()->find($this->postId);
            if ($post === null || ! in_array($post->auto_test_reactions_status, [
                AutoTestReactionStatus::PENDING, AutoTestReactionStatus::FAILED,
            ], true)) {
                return null;
            }

            if ($post->auto_test_reaction_users !== null) {
                $post->update(['auto_test_reactions_status' => AutoTestReactionStatus::COMPLETED]);

                return null;
            }

            if ($post->status !== PostStatus::ACTIVE || ! $author?->canUseAutoTestReactions() || $author->auto_test_reactions_per_post < 1) {
                $post->update(['auto_test_reactions_status' => AutoTestReactionStatus::CANCELLED]);

                return null;
            }

            $post->update([
                'auto_test_reaction_users' => $publisher->assignPostReactions($post, $post->auto_test_reactions_target),
                'auto_test_reactions_status' => AutoTestReactionStatus::COMPLETED,
            ]);

            return $post;
        }, 3);

        if ($post === null) {
            return;
        }

        $assigned = array_sum(array_map('count', $post->auto_test_reaction_users));
        if ($assigned < $post->auto_test_reactions_target) {
            Log::notice('Auto test reaction target could not be filled', [
                'post_id' => $post->id,
                'target' => $post->auto_test_reactions_target,
                'assigned' => $assigned,
            ]);
        }

        if ($assigned > 0) {
            try {
                event(new PostUpdatedEvent($post));
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }

    public function failed(): void
    {
        if (app()->environment('staging')) {
            return;
        }

        Post::query()->pendingAutoTestReactions()->whereKey($this->postId)
            ->update(['auto_test_reactions_status' => AutoTestReactionStatus::FAILED]);
    }
}
