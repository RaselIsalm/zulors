<?php

namespace App\Http\Controllers\Admin\Post;

use App\Enums\Post\AutoTestReactionStatus;
use App\Enums\Post\PostStatus;
use App\Http\Controllers\Controller;
use App\Jobs\User\Timeline\ApplyStagingPostTestReactions;
use App\Models\Post;
use App\Models\PostTestReactionRequest;
use App\Services\TestContent\StagingPostTestReactions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PostTestReactionController extends Controller
{
    public function show(Request $request, int $postId): JsonResponse
    {
        $this->authorizeAccess($request);

        $run = PostTestReactionRequest::find($postId);
        $post = Post::findOrFail($postId);
        abort_unless($post->status === PostStatus::ACTIVE || $run !== null, 404);

        return response()->json([
            'run' => $run,
            'current_total' => StagingPostTestReactions::currentTotal($post),
        ])->header('Cache-Control', 'no-store');
    }

    public function store(Request $request, int $postId): JsonResponse
    {
        $this->authorizeAccess($request);

        $target = (int) $request->validate(['target' => ['required', 'integer', 'min:1', 'max:2147483647']])['target'];
        $ownerId = $request->user()->id;
        $run = DB::transaction(function () use ($postId, $ownerId, $target): PostTestReactionRequest {
            Post::activeById($postId)->lockForUpdate()->firstOrFail();
            $run = PostTestReactionRequest::query()->lockForUpdate()->find($postId);
            if ($run?->status === AutoTestReactionStatus::PENDING) {
                abort_if($run->target !== $target, 409, __('admin/posts.test_reactions.already_pending'));

                return $run;
            }

            $run ??= new PostTestReactionRequest(['post_id' => $postId]);
            $run->fill([
                'requested_by' => $ownerId,
                'attempt' => (string) Str::uuid(),
                'target' => $target,
                'status' => AutoTestReactionStatus::PENDING,
                'added' => null,
                'total' => null,
            ])->save();

            $attempt = $run->attempt;
            DB::afterCommit(fn () => ApplyStagingPostTestReactions::dispatchRequest($postId, $attempt));

            return $run;
        }, 3);

        return response()->json(['run' => $run], 202)->header('Cache-Control', 'no-store');
    }

    private function authorizeAccess(Request $request): void
    {
        abort_unless(StagingPostTestReactions::enabled(), 404);
        abort_unless(StagingPostTestReactions::canManage($request->user()), 403);
    }
}
