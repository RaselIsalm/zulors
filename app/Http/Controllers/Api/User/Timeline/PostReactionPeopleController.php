<?php

namespace App\Http\Controllers\Api\User\Timeline;

use App\Enums\Post\PostStatus;
use App\Enums\User\{FollowStatus, PrivacyPermit, UserStatus};
use App\Http\Controllers\Controller;
use App\Models\{Block, Follow, Post, StoryFrame, StoryView, User};
use App\Services\Media\Publication\PublicationFinalizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PostReactionPeopleController extends Controller
{
    public function __invoke(Request $request, string $hashId)
    {
        abort_unless(config('post.reactions.people_list_enabled'), 404);
        $data = $request->validate([
            'user_id' => ['nullable', 'integer', 'min:1'],
            'q' => ['nullable', 'string', 'max:100'],
            'reaction' => ['nullable', 'string', 'regex:/^[a-fA-F0-9-]{4,32}$/'],
            'cursor' => ['nullable', 'string', 'max:256'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);
        $viewer = $request->user();
        abort_unless($viewer->status === UserStatus::ACTIVE, 403);
        $blocked = Block::query()->where('blocker_id', $viewer->id)->pluck('blocked_id')
            ->merge(Block::query()->where('blocked_id', $viewer->id)->pluck('blocker_id'))->unique()->all();
        $post = Post::whereHashId($hashId)->where('status', PostStatus::ACTIVE)
            ->whereNotIn('user_id', $blocked)->whereHas('user', fn ($q) => $q->where('status', UserStatus::ACTIVE))->firstOrFail();
        abort_unless($post->reaction_memberships_ready_at, 503, 'Reaction list is being prepared. Please try again.');

        $search = ltrim(trim($data['q'] ?? ''), '@');
        $emoji = strtolower($data['reaction'] ?? '');
        $scope = hash('sha256', $hashId.'|'.$search.'|'.$emoji);
        $after = 0;
        if (! empty($data['cursor'])) {
            $cursor = json_decode(base64_decode($data['cursor'], true) ?: '', true);
            abort_unless(is_array($cursor) && ($cursor['scope'] ?? '') === $scope
                && is_int($cursor['after'] ?? null) && $cursor['after'] > 0, 422, 'Invalid reaction cursor.');
            $after = $cursor['after'];
        }
        $limit = (int) ($data['limit'] ?? 30);
        $visible = DB::table('post_reaction_memberships as memberships')->join('users', 'users.id', '=', 'memberships.user_id')
            ->where('memberships.post_id', $post->id)->where('users.status', UserStatus::ACTIVE->value)->whereNotIn('users.id', $blocked);
        $counts = (clone $visible)->select('memberships.unified_id')->selectRaw('COUNT(DISTINCT memberships.user_id) as total')
            ->groupBy('memberships.unified_id')->get()->map(fn ($item) => [
                'unified_id' => $item->unified_id, 'total' => (int) $item->total, 'image_url' => reaction_image_url($item->unified_id),
            ]);
        $peopleCount = (clone $visible)->distinct()->count('memberships.user_id');
        $filtered = (clone $visible)->when(! empty($data['user_id']), fn ($q) => $q->where('users.id', $data['user_id']))->when($emoji !== '', fn ($q) => $q->where('memberships.unified_id', $emoji));
        if ($search !== '') {
            $term = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';
            $fullName = DB::getDriverName() === 'sqlite' ? "users.first_name || ' ' || users.last_name" : "CONCAT(users.first_name, ' ', users.last_name)";
            $filtered->where(fn ($q) => $q->whereRaw("LOWER(users.username) LIKE LOWER(?) ESCAPE '!'", [$term])
                ->orWhereRaw("LOWER(users.first_name) LIKE LOWER(?) ESCAPE '!'", [$term])
                ->orWhereRaw("LOWER(users.last_name) LIKE LOWER(?) ESCAPE '!'", [$term])
                ->orWhereRaw("LOWER({$fullName}) LIKE LOWER(?) ESCAPE '!'", [$term]));
        }
        $matchingCount = (clone $filtered)->distinct()->count('memberships.user_id');
        $ids = (clone $filtered)->where('users.id', '>', $after)->distinct()->orderBy('users.id')->limit($limit + 1)->pluck('users.id');
        $hasMore = $ids->count() > $limit;
        $ids = $ids->take($limit);
        $users = User::whereIn('id', $ids)->with('permitSettings')->orderBy('id')->get();
        $follows = Follow::where('follower_id', $viewer->id)->whereIn('following_id', $ids)->get()->keyBy('following_id');
        $userReactions = DB::table('post_reaction_memberships')->where('post_id', $post->id)->whereIn('user_id', $ids)->get()->groupBy('user_id');
        $frames = StoryFrame::query()->relevantStories()->visibleTo($viewer)->whereHas('story', fn ($q) => $q->whereIn('user_id', $ids))
            ->with('story:id,user_id,story_uuid')->get(['id', 'story_id', 'expires_at'])->groupBy('story.user_id');
        $seen = StoryView::where('user_id', $viewer->id)->whereIn('story_frame_id', $frames->flatten(1)->pluck('id'))->pluck('story_frame_id')->flip();
        $observedAt = (int) floor(microtime(true) * 1000);
        $rows = $users->map(function (User $user) use ($viewer, $follows, $userReactions, $frames, $seen, $observedAt) {
            $follow = $follows->get($user->id);
            $following = $follow?->status === FollowStatus::FOLLOWING->value;
            $self = $user->id === $viewer->id;
            $canContact = PublicationFinalizer::canContactUsingRelationship($viewer, $user, 'direct_messages', false, $following);
            $storyFrames = $frames->get($user->id, collect());
            $story = $storyFrames->first()?->story;
            return [
                'id' => $user->id, 'name' => $user->name, 'username' => $user->username,
                'avatar_url' => $user->avatar_url, 'profile_url' => $user->profile_url, 'verified' => (bool) $user->verified,
                'reactions' => $userReactions->get($user->id, collect())->pluck('unified_id')->sort()->values(),
                'relationship' => ['following' => $following, 'requested' => $follow?->status === FollowStatus::REQUESTED->value,
                    'observed_at' => $observedAt,
                    'can_follow' => ! $self, 'requires_approval' => $user->permitSettings?->followers === PrivacyPermit::APPROVED],
                'permissions' => ['can_follow' => ! $self, 'can_message' => ! $self && $following && $canContact],
                'story' => $story ? ['uuid' => $story->story_uuid, 'is_seen' => $storyFrames->every(fn ($f) => $seen->has($f->id)),
                    'expires_at' => $storyFrames->max(fn ($f) => $f->expires_at->getTimestamp())] : null,
            ];
        });
        // Normal posts never need to deserialize the legacy reactor arrays to search.
        $testTotals = empty($post->auto_test_reaction_users) ? []
            : \App\Http\Resources\User\Timeline\ReactionCollection::forPost($post->load('reactions'))->resolve($request);
        return response()->json(['data' => $rows, 'meta' => [
            'people_count' => $peopleCount, 'matching_count' => $matchingCount, 'reactions' => $counts,
            'test_count' => array_sum(array_column($testTotals, 'test_total')),
            'next_cursor' => $hasMore ? base64_encode(json_encode(['scope' => $scope, 'after' => (int) $ids->last()])) : null,
        ]]);
    }
}
