<?php

namespace App\Jobs\User\Timeline;

use App\Enums\Post\AutoTestReactionStatus;
use App\Enums\Post\PostStatus;
use App\Events\User\Timeline\PostUpdatedEvent;
use App\Models\Post;
use App\Models\PostTestReactionRequest;
use App\Models\User;
use App\Services\TestContent\BulkTestAccountEngagementPublisher;
use App\Services\TestContent\StagingPostTestReactions;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

class ApplyStagingPostTestReactions implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public int $tries = 3;
    public int $timeout = 30;
    public int $uniqueFor = 300;
    public array $backoff = [10, 30];

    public function __construct(public readonly int $postId, public readonly string $attempt)
    {
        $this->onQueue('default');
    }

    public function uniqueId(): string
    {
        return $this->attempt;
    }

    public static function dispatchRequest(int $postId, string $attempt): void
    {
        try {
            self::dispatch($postId, $attempt);
        } catch (Throwable $exception) {
            // The scheduler will retry dispatch if the queue is unavailable.
            report($exception);
        }
    }

    public function handle(BulkTestAccountEngagementPublisher $publisher): void
    {
        if (! StagingPostTestReactions::enabled()) {
            return;
        }

        $post = DB::transaction(function () use ($publisher): ?Post {
            $post = Post::query()->lockForUpdate()->find($this->postId);
            $request = $this->pendingRequest()->lockForUpdate()->first();
            if ($post === null || $request === null) {
                return null;
            }

            if ($post->status !== PostStatus::ACTIVE || ! StagingPostTestReactions::canManage(User::find($request->requested_by))) {
                $request->update(['status' => AutoTestReactionStatus::CANCELLED]);

                return null;
            }

            $groups = $post->auto_test_reaction_users ?? [];
            $current = StagingPostTestReactions::currentTotal($post);
            $additions = $publisher->assignPostReactions(
                $post,
                $request->target - $current,
                array_merge(...array_values($groups)),
            );
            $added = 0;
            foreach ($additions as $emoji => $accounts) {
                $groups[$emoji] = array_merge($groups[$emoji] ?? [], $accounts);
                $added += count($accounts);
            }

            if ($added > 0) {
                $post->update(['auto_test_reaction_users' => $groups]);
            }

            $request->update([
                'status' => AutoTestReactionStatus::COMPLETED,
                'added' => $added,
                'total' => $current + $added,
            ]);

            return $added > 0 ? $post : null;
        }, 3);

        if ($post !== null) {
            try {
                event(new PostUpdatedEvent($post));
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }

    public function failed(): void
    {
        if (StagingPostTestReactions::enabled()) {
            $this->pendingRequest()->update(['status' => AutoTestReactionStatus::FAILED]);
        }
    }

    private function pendingRequest(): Builder
    {
        return PostTestReactionRequest::query()->whereKey($this->postId)
            ->where('attempt', $this->attempt)
            ->where('status', AutoTestReactionStatus::PENDING);
    }
}
