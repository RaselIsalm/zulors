<?php

namespace App\Http\Middleware;

use App\Models\Comment;
use App\Models\Post;
use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PostMutation
{
    public function handle(Request $request, Closure $next)
    {
        if (! config('post_engagement.mutations') || ! $request->user()) return $next($request);
        $data = $request->validate(['mutation_id' => ['sometimes', 'uuid']]);
        $key = $data['mutation_id'] ?? $request->header('X-Post-Mutation-Id') ?? (string) Str::uuid();
        abort_unless(Str::isUuid($key), 422, 'Invalid mutation ID.');
        $path = $request->path();
        $commentMutation = str_contains($path, 'comment/update') || str_contains($path, 'comment/delete');
        $postId = $commentMutation ? Comment::whereKey($request->integer('id'))->value('post_id')
            : $request->integer('post_id', $request->integer('id'));
        $payload = $request->except(['_token', 'mutation_id']);
        ksort($payload);
        $hash = hash('sha256', $request->method().'|'.$path.'|'.json_encode($payload));
        return DB::transaction(function () use ($request, $next, $key, $hash, $postId, $path) {
            // One actor lock protects replay receipts even when a key is reused for a different post.
            DB::table('users')->where('id', $request->user()->id)->lockForUpdate()->first();
            $old = DB::table('post_mutation_receipts')->where('actor_id', $request->user()->id)->where('mutation_id', $key)->first();
            if ($old) {
                abort_unless(hash_equals($old->request_hash, $hash), 409, 'Mutation ID was already used for a different request.');
                return response($old->response_body, $old->response_status)->header('Content-Type', 'application/json')->header('X-Post-Mutation-Id', $key);
            }
            if ($postId) abort_unless(app(\App\Services\Timeline\PostEngagementService::class)->visible($request->user())->whereKey($postId)->lockForUpdate()->first(), 404);
            $response = $next($request);
            if ($response->getStatusCode() >= 400) throw new HttpResponseException($response);
            $post = Post::whereKey($postId)->lockForUpdate()->first();
            if (! $post) return $response;
            DB::table('posts')->where('id', $postId)->increment('engagement_version');
            $body = json_decode($response->getContent(), true) ?? [];
            $event = match (true) {
                str_ends_with($path, 'reaction/add') && collect($body['data'] ?? [])->contains(fn ($row) => ! empty($row['has_reacted'])) => 'like',
                str_ends_with($path, 'share/add') => 'share',
                str_ends_with($path, 'bookmarks/add') && ! empty($body['data']['bookmarked']) => 'save',
                str_ends_with($path, 'comment/create') => 'comment',
                default => null,
            };
            if ($event === 'comment' && config('campaign_delivery.enabled')) $request->attributes->set('campaign_entity_id', $body['data']['comment']['id'] ?? null);
            if ($event) app(\App\Services\Ad\PostCampaignAttribution::class)->enqueue($request, (int) $postId, $event, $key);
            $body['meta']['engagement_version'] = (int) $post->engagement_version + 1;
            $body['meta']['mutation_id'] = $key;
            $response->setContent(json_encode($body));
            $response->headers->set('X-Post-Mutation-Id', $key);
            DB::table('post_mutation_receipts')->insert([
                'actor_id' => $request->user()->id, 'mutation_id' => $key, 'post_id' => $postId,
                'request_hash' => $hash, 'response_status' => $response->getStatusCode(),
                'response_body' => $response->getContent(), 'created_at' => now(),
            ]);
            DB::afterCommit(fn () => \App\Events\User\Timeline\PostUpdatedEvent::dispatchSafely($post));
            return $response;
        }, 3);
    }
}
