<?php

namespace App\Http\Controllers\Api\User\Creator;

use App\Events\User\Creator\CreatorDashboardUpdatedEvent;
use App\Enums\Post\PostStatus;
use App\Http\Controllers\Controller;
use App\Models\CreatorMonetizationApplication;
use App\Models\CreatorMonetizationEarning;
use App\Models\CreatorPayoutAccount;
use App\Models\Comment;
use App\Models\Follow;
use App\Models\Post;
use App\Models\StoryFrame;
use App\Models\User;
use App\Services\Creator\CreatorMonetizationService;
use App\Services\Creator\CreatorPostAnalyticsService;
use App\Traits\Http\Api\SupportsApiResponses;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CreatorDashboardController extends Controller
{
    use SupportsApiResponses;

    public function status(Request $request, CreatorMonetizationService $service)
    {
        return $this->responseSuccess(['data' => $service->eligibility($request->user())]);
    }

    public function apply(Request $request, CreatorMonetizationService $service)
    {
        $user = $request->user();
        $eligibility = $service->eligibility($user);
        if (! $eligibility['can_apply']) {
            throw ValidationException::withMessages([
                'monetization' => $eligibility['application']['status'] ?? 'The follower requirement has not been met.',
            ]);
        }

        $application = CreatorMonetizationApplication::query()->updateOrCreate(
            ['user_id' => $user->id],
            [
                'status' => 'pending',
                'followers_at_application' => $user->followers_count,
                'review_reason' => null,
                'applied_at' => now(),
                'approved_at' => null,
            ],
        );
        CreatorDashboardUpdatedEvent::dispatchSafely((int) $user->id);

        return $this->responseSuccess(['data' => ['status' => $application->status]]);
    }

    public function savePayoutAccount(Request $request)
    {
        $user = $request->user();
        $this->ensureApproved($user);
        $methods = array_values(array_filter(array_map('strval', (array) config('wallet.cashout.methods', []))));
        $data = $request->validate([
            'payment_method' => ['required', 'string', Rule::in($methods)],
            'details' => ['required', 'string', 'min:10', 'max:4000'],
        ]);

        $existing = CreatorPayoutAccount::query()->where('creator_id', $user->id)->first();
        if ($existing && $existing->status === 'verified'
            && $existing->payment_method === $data['payment_method'] && hash_equals((string) $existing->details, $data['details'])) {
            return $this->responseSuccess(['data' => ['status' => $existing->status, 'payment_method' => $existing->payment_method]]);
        }

        $account = CreatorPayoutAccount::query()->updateOrCreate(
            ['creator_id' => $user->id],
            [
                'payment_method' => $data['payment_method'],
                'details' => $data['details'],
                'status' => 'pending',
                'review_reason' => null,
                'reviewed_by' => null,
                'submitted_at' => now(),
                'reviewed_at' => null,
                'verified_at' => null,
            ],
        );
        CreatorDashboardUpdatedEvent::dispatchSafely((int) $user->id);

        return $this->responseSuccess(['data' => ['status' => $account->status, 'payment_method' => $account->payment_method]]);
    }

    public function submitAppeal(Request $request)
    {
        $user = $request->user();
        $this->ensureApproved($user);
        $data = $request->validate([
            'period_id' => ['nullable', 'integer'],
            'content_id' => ['nullable', 'integer'],
            'reason' => ['required', 'string', 'min:10', 'max:4000'],
            'evidence' => ['nullable', 'string', 'max:4000'],
        ]);
        $appeal = DB::table('creator_earning_appeals')->insertGetId([
            'creator_id' => $user->id,
            'period_id' => $data['period_id'] ?? null,
            'content_id' => $data['content_id'] ?? null,
            'reason' => $data['reason'],
            'evidence' => $data['evidence'] ?? null,
            'status' => 'pending',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        CreatorDashboardUpdatedEvent::dispatchSafely((int) $user->id);
        return $this->responseSuccess(['data' => ['id' => $appeal, 'status' => 'pending']]);
    }

    public function appeals(Request $request)
    {
        $this->ensureApproved($request->user());
        return $this->responseSuccess(['data' => DB::table('creator_earning_appeals')->where('creator_id', $request->user()->id)
            ->latest()->get()]);
    }

    public function adjustments(Request $request)
    {
        $this->ensureApproved($request->user());
        return $this->responseSuccess(['data' => DB::table('creator_earning_adjustments')->where('creator_id', $request->user()->id)
            ->latest()->limit(50)->get()]);
    }

    public function dashboard(Request $request, CreatorMonetizationService $service, CreatorPostAnalyticsService $analytics)
    {
        $user = $request->user();
        $this->ensureApproved($user);
        $days = min(30, max(7, $request->integer('days', 30)));
        abort_unless(in_array($days, [7, 14, 30], true), 422);
        $start = now()->subDays($days - 1)->startOfDay();

        $viewSummary = $analytics->overallSummary($user->id, $start);
        $postViews = $analytics->byPost($user->id, $start);
        $qualifiedViews = $service->monetizableViewsQuery()->where('creator_id', $user->id)->where('qualified_at', '>=', $start)->count();

        $posts = Post::query()->where('user_id', $user->id)->where('status', PostStatus::ACTIVE)
            ->with(['reactions', 'media'])->latest('created_at')->limit(30)->get();
        $engagement = (int) $posts->sum(fn (Post $post): int => (int) $post->comments_count + (int) $post->shares_count
            + (int) $post->bookmarks_count + (int) $post->reactions->sum('reactions_count'));
        $follows = Follow::query()->where('following_id', $user->id)->where('status', 'following')->where('created_at', '>=', $start)->count();

        $earnings = CreatorMonetizationEarning::query()->where('creator_id', $user->id)->whereHas('period', fn ($query) => $query->where('period_start', '>=', $start->toDateString()))->sum('amount_cents');
        $pendingEarnings = $service->monetizableViewsQuery()->where('creator_id', $user->id)
            ->where('qualified_at', '>=', now()->startOfMonth())->count();
        $estimatedRate = $service->estimatedRateCents($user);

        $content = $posts->map(function (Post $post) use ($postViews, $start, $estimatedRate, $service): array {
            $viewMetrics = $postViews[$post->id] ?? null;
            return [
                'id' => $post->id,
                'content_type' => 'post',
                'hash_id' => $post->hash_id,
                'type' => $post->type->value,
                'caption' => $post->content,
                'published_at' => $post->created_at?->toJSON(),
                'preview_url' => $post->media->first()?->thumbnail_url ?: $post->media->first()?->source_url,
                'views' => (int) ($viewMetrics?->views ?? 0),
                'viewers' => (int) ($viewMetrics?->viewers ?? 0),
                'qualified_views' => $service->monetizableViewsQuery()->where('content_type', 'post')->where('content_id', $post->id)->where('qualified_at', '>=', $start)->count(),
                'estimated_earnings_cents' => (int) round($service->monetizableViewsQuery()->where('content_type', 'post')
                    ->where('content_id', $post->id)->where('qualified_at', '>=', now()->startOfMonth())->count() * $estimatedRate),
                'engagement' => (int) $post->comments_count + (int) $post->shares_count + (int) $post->bookmarks_count + (int) $post->reactions->sum('reactions_count'),
                'comments' => (int) $post->comments_count,
                'shares' => (int) $post->shares_count,
                'reactions' => (int) $post->reactions->sum('reactions_count'),
            ];
        })->values();
        $stories = StoryFrame::query()->whereHas('story', fn ($query) => $query->where('user_id', $user->id))
            ->relevantStories()->with(['media', 'reactions', 'story'])->latest('created_at')->limit(20)->get()->map(fn (StoryFrame $frame): array => [
                'id' => $frame->id,
                'content_type' => 'story',
                'story_uuid' => $frame->story?->story_uuid,
                'type' => $frame->type->value,
                'caption' => $frame->content,
                'published_at' => $frame->created_at?->toJSON(),
                'preview_url' => $frame->media->first()?->thumbnail_url ?: $frame->media->first()?->source_url,
                'views' => (int) $frame->views_count,
                'viewers' => (int) $frame->views_count,
                'qualified_views' => $service->monetizableViewsQuery()->where('content_type', 'story')->where('content_id', $frame->id)->where('qualified_at', '>=', $start)->count(),
                'estimated_earnings_cents' => (int) round($service->monetizableViewsQuery()->where('content_type', 'story')
                    ->where('content_id', $frame->id)->where('qualified_at', '>=', now()->startOfMonth())->count() * $estimatedRate),
                'engagement' => (int) $frame->reactions->sum('reactions_count'),
                'comments' => 0,
                'shares' => 0,
                'reactions' => (int) $frame->reactions->sum('reactions_count'),
            ]);
        $content = $content->concat($stories)->sortByDesc('published_at')->values();
        $chart = $analytics->daily($user->id, $start);
        $recentComments = Comment::query()->whereHas('post', fn ($query) => $query->where('user_id', $user->id))
            ->with(['user:id,username,first_name,last_name,avatar,avatar_disk', 'post:id,content'])
            ->latest()->limit(8)->get()->map(fn (Comment $comment): array => [
                'author' => $comment->user?->name,
                'content' => $comment->content,
                'post' => $comment->post?->content,
                'post_hash_id' => $comment->post?->hash_id,
                'post_url' => $comment->post ? '/publication/'.$comment->post->hash_id : null,
                'created_at' => $comment->created_at?->toJSON(),
            ]);
        $recentFollowers = Follow::query()->where('following_id', $user->id)->where('status', 'following')
            ->with('follower:id,username,first_name,last_name,avatar,avatar_disk')->latest()->limit(8)->get()
            ->map(fn (Follow $follow): array => ['name' => $follow->follower?->name, 'username' => $follow->follower?->username]);

        return $this->responseSuccess(['data' => [
            'days' => $days,
            'summary' => [
                'views' => $viewSummary['views'],
                'viewers' => $viewSummary['viewers'],
                'engagement' => $engagement,
                'followers' => $follows,
                'qualified_views' => $qualifiedViews,
                'estimated_earnings_cents' => (int) round($pendingEarnings * $estimatedRate),
                'wallet_balance' => $user->wallet?->balance?->getAmount() ?? 0,
                'wallet_currency' => $user->wallet?->currency,
                'settled_earnings_cents' => (int) $earnings,
                'rejection_reasons' => $service->rejectionSummary($user, $start),
            ],
            'content' => $content,
            'chart' => $chart,
            'community' => ['comments' => $recentComments, 'followers' => $recentFollowers],
        ]]);
    }

    public function postInsights(Request $request, int $postId, CreatorMonetizationService $service, CreatorPostAnalyticsService $analytics)
    {
        $user = $request->user();
        $this->ensureApproved($user);
        $days = min(30, max(7, $request->integer('days', 30)));
        abort_unless(in_array($days, [7, 14, 30], true), 422);
        $post = Post::query()->where('user_id', $user->id)->where('status', PostStatus::ACTIVE)->with(['reactions', 'media'])->findOrFail($postId);
        $start = now()->subDays($days - 1)->startOfDay();
        $views = $analytics->summary($user->id, $start, $post->id);
        $qualified = $service->monetizableViewsQuery()->where('content_type', 'post')->where('content_id', $post->id);
        $reactions = $post->reactions->map(fn ($reaction): array => [
            'id' => $reaction->unified_id,
            'count' => (int) $reaction->reactions_count,
        ])->values();

        return $this->responseSuccess(['data' => [
            'id' => $post->id,
            'type' => $post->type->value,
            'caption' => $post->content,
            'hash_id' => $post->hash_id,
            'preview_url' => $post->media->first()?->thumbnail_url ?: $post->media->first()?->source_url,
            'published_at' => $post->created_at?->toJSON(),
            'reach' => $analytics->reach($post->id, $start),
            'views' => $views['views'],
            'viewers' => $views['viewers'],
            'qualified_views' => (clone $qualified)->where('qualified_at', '>=', $start)->count(),
            'traffic' => $analytics->traffic($user->id, $start, $post->id),
            'audience' => $analytics->audienceSplit($user->id, $start, $post->id),
            'video_metrics' => $post->type->value === 'video' ? $analytics->videoMetrics($post->id, $start) : null,
            'demographics' => $analytics->demographics($user->id, $start, $post->id),
            'share_sources' => $analytics->shareSources($user->id, $start, $post->id),
            'earnings_cents' => (int) round((clone $qualified)->where('qualified_at', '>=', max($start, now()->startOfMonth()))
                ->count() * $service->estimatedRateCents($user)),
            'engagement' => (int) $post->comments_count + (int) $post->shares_count + (int) $post->bookmarks_count + (int) $post->reactions->sum('reactions_count'),
            'comments' => (int) $post->comments_count,
            'shares' => (int) $post->shares_count,
            'saves' => (int) $post->bookmarks_count,
            'reactions' => $reactions,
        ]]);
    }

    public function contentLibrary(Request $request, CreatorPostAnalyticsService $analytics, CreatorMonetizationService $service)
    {
        $user = $request->user();
        $this->ensureApproved($user);
        $data = $request->validate([
            'days' => ['nullable', 'integer', 'in:7,14,30'],
            'type' => ['nullable', 'in:all,image,video,text,story'],
            'sort' => ['nullable', 'in:recent,views,engagement'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $start = now()->subDays(((int) ($data['days'] ?? 30)) - 1)->startOfDay();
        $type = $data['type'] ?? 'all';
        $sort = $data['sort'] ?? 'recent';
        $page = (int) ($data['page'] ?? 1);
        $estimatedRate = $service->estimatedRateCents($user);

        if ($type === 'story') {
            $frames = StoryFrame::query()->whereHas('story', fn ($query) => $query->where('user_id', $user->id))
                ->relevantStories()->where('created_at', '>=', $start)->with(['media', 'reactions', 'story'])
                ->orderByDesc('created_at')->paginate(24, ['*'], 'page', $page);
            $archived = DB::table('creator_story_contents')->where('creator_id', $user->id)
                ->where('published_at', '>=', $start)->where('expires_at', '<', now())
                ->orderByDesc('published_at')->limit(24)->get();

            return $this->responseSuccess(['data' => [
                'items' => $frames->getCollection()->map(fn (StoryFrame $frame) => $this->storyItem($frame, $start, $estimatedRate, $service))
                    ->concat($archived->map(fn ($story) => $this->archivedStoryItem($story, $start, $estimatedRate, $service)))
                    ->sortByDesc('published_at')->values()->all(),
                'page' => $page,
                'has_more' => $frames->hasMorePages(),
            ]]);
        }

        $viewCounts = $analytics->viewsQuery($user->id, $start)
            ->selectRaw('post_id, COUNT(*) as views, COUNT(DISTINCT user_id) as viewers')->groupBy('post_id');
        $reactionCounts = DB::table('reactions')->where('reactable_type', (new Post())->getMorphClass())
            ->selectRaw('reactable_id, SUM(reactions_count) as total')->groupBy('reactable_id');
        $posts = Post::query()->where('posts.user_id', $user->id)->where('posts.status', PostStatus::ACTIVE)
            ->where('posts.created_at', '>=', $start)
            ->when($type !== 'all', fn ($query) => $query->where('posts.type', $type))
            ->leftJoinSub($viewCounts, 'creator_content_views', 'creator_content_views.post_id', '=', 'posts.id')
            ->leftJoinSub($reactionCounts, 'creator_content_reactions', 'creator_content_reactions.reactable_id', '=', 'posts.id')
            ->select('posts.*')->addSelect(DB::raw('COALESCE(creator_content_views.views, 0) as creator_views'))
            ->addSelect(DB::raw('COALESCE(creator_content_views.viewers, 0) as creator_viewers'))
            ->with(['media', 'reactions']);

        if ($sort === 'views') {
            $posts->orderByDesc('creator_views');
        } elseif ($sort === 'engagement') {
            $posts->orderByRaw('(posts.comments_count + posts.shares_count + posts.bookmarks_count + COALESCE(creator_content_reactions.total, 0)) DESC');
        }
        $posts->orderByDesc('posts.created_at')->orderByDesc('posts.id');
        $posts = $posts->paginate(24, ['*'], 'page', $page);
        $items = $posts->getCollection()->map(fn (Post $post) => $this->postItem($post, $start, $estimatedRate, $service))->values();

        if ($type === 'all' && $page === 1) {
            $stories = StoryFrame::query()->whereHas('story', fn ($query) => $query->where('user_id', $user->id))
                ->relevantStories()->where('created_at', '>=', $start)->with(['media', 'reactions', 'story'])
                ->latest('created_at')->limit(24)->get()->map(fn (StoryFrame $frame) => $this->storyItem($frame, $start, $estimatedRate, $service));
            $items = $items->concat($stories)->sortByDesc('published_at')->values();
            $archived = DB::table('creator_story_contents')->where('creator_id', $user->id)
                ->where('published_at', '>=', $start)->where('expires_at', '<', now())
                ->latest('published_at')->limit(24)->get()
                ->map(fn ($story) => $this->archivedStoryItem($story, $start, $estimatedRate, $service));
            $items = $items->concat($archived)->sortByDesc('published_at')->values();
        }

        return $this->responseSuccess(['data' => [
            'items' => $items->all(),
            'page' => $page,
            'has_more' => $posts->hasMorePages(),
        ]]);
    }

    public function storyInsights(Request $request, int $frameId, CreatorMonetizationService $service)
    {
        $user = $request->user();
        $this->ensureApproved($user);
        $frame = StoryFrame::query()->whereKey($frameId)->whereHas('story', fn ($query) => $query->where('user_id', $user->id))
            ->with('reactions')->first();
        if (! $frame) {
            $archived = DB::table('creator_story_contents')->where('creator_id', $user->id)->where('frame_id', $frameId)->firstOrFail();
            $qualified = $service->monetizableViewsQuery()->where('content_type', 'story')->where('content_id', $frameId);
            return $this->responseSuccess(['data' => [
                'id' => (int) $archived->frame_id,
                'type' => 'story',
                'caption' => $archived->caption,
                'views' => (int) DB::table('creator_story_views')->where('frame_id', $frameId)->count(),
                'viewers' => (int) DB::table('creator_story_views')->where('frame_id', $frameId)->distinct('viewer_id')->count('viewer_id'),
                'qualified_views' => (clone $qualified)->count(),
                'earnings_cents' => (int) round((clone $qualified)->where('qualified_at', '>=', now()->startOfMonth())->count() * $service->estimatedRateCents($user)),
                'engagement' => 0, 'comments' => 0, 'shares' => 0, 'reactions' => [],
            ]]);
        }
        $qualified = $service->monetizableViewsQuery()->where('content_type', 'story')->where('content_id', $frame->id);

        return $this->responseSuccess(['data' => [
            'id' => $frame->id,
            'type' => 'story',
            'caption' => $frame->content,
            'views' => (int) $frame->views_count,
            'viewers' => (int) $frame->views_count,
            'qualified_views' => (clone $qualified)->count(),
            'earnings_cents' => (int) round((clone $qualified)->where('qualified_at', '>=', now()->startOfMonth())
                ->count() * $service->estimatedRateCents($user)),
            'engagement' => (int) $frame->reactions->sum('reactions_count'),
            'comments' => 0,
            'shares' => 0,
            'reactions' => $frame->reactions->map(fn ($reaction): array => ['id' => $reaction->unified_id, 'count' => (int) $reaction->reactions_count])->values(),
        ]]);
    }

    private function ensureApproved(User $user): void
    {
        abort_unless(CreatorMonetizationApplication::query()->where('user_id', $user->id)->where('status', 'approved')->exists(), 403);
    }

    private function postItem(Post $post, $start, float $estimatedRate, CreatorMonetizationService $service): array
    {
        return [
            'id' => $post->id,
            'content_type' => 'post',
            'hash_id' => $post->hash_id,
            'type' => $post->type->value,
            'caption' => $post->content,
            'published_at' => $post->created_at?->toJSON(),
            'preview_url' => $post->media->first()?->thumbnail_url ?: $post->media->first()?->source_url,
            'views' => (int) $post->creator_views,
            'viewers' => (int) $post->creator_viewers,
            'qualified_views' => $service->monetizableViewsQuery()->where('content_type', 'post')
                ->where('content_id', $post->id)->where('qualified_at', '>=', $start)->count(),
            'estimated_earnings_cents' => (int) round($service->monetizableViewsQuery()->where('content_type', 'post')
                ->where('content_id', $post->id)->where('qualified_at', '>=', now()->startOfMonth())->count() * $estimatedRate),
            'engagement' => (int) $post->comments_count + (int) $post->shares_count + (int) $post->bookmarks_count
                + (int) $post->reactions->sum('reactions_count'),
        ];
    }

    private function storyItem(StoryFrame $frame, $start, float $estimatedRate, CreatorMonetizationService $service): array
    {
        return [
            'id' => $frame->id,
            'content_type' => 'story',
            'story_uuid' => $frame->story?->story_uuid,
            'type' => $frame->type->value,
            'caption' => $frame->content,
            'published_at' => $frame->created_at?->toJSON(),
            'preview_url' => $frame->media->first()?->thumbnail_url ?: $frame->media->first()?->source_url,
            'views' => (int) $frame->views_count,
            'viewers' => (int) $frame->views_count,
            'qualified_views' => $service->monetizableViewsQuery()->where('content_type', 'story')
                ->where('content_id', $frame->id)->where('qualified_at', '>=', $start)->count(),
            'estimated_earnings_cents' => (int) round($service->monetizableViewsQuery()->where('content_type', 'story')
                ->where('content_id', $frame->id)->where('qualified_at', '>=', now()->startOfMonth())->count() * $estimatedRate),
            'engagement' => (int) $frame->reactions->sum('reactions_count'),
        ];
    }

    private function archivedStoryItem(object $story, $start, float $estimatedRate, CreatorMonetizationService $service): array
    {
        $qualified = $service->monetizableViewsQuery()->where('content_type', 'story')
            ->where('content_id', $story->frame_id)->where('qualified_at', '>=', $start);
        $views = DB::table('creator_story_views')->where('frame_id', $story->frame_id)->count();

        return [
            'id' => (int) $story->frame_id,
            'content_type' => 'story',
            'type' => $story->type,
            'caption' => $story->caption,
            'published_at' => $story->published_at,
            'preview_url' => null,
            'views' => $views,
            'viewers' => $views,
            'qualified_views' => (clone $qualified)->count(),
            'estimated_earnings_cents' => (int) round((clone $qualified)->where('qualified_at', '>=', now()->startOfMonth())->count() * $estimatedRate),
            'engagement' => 0,
        ];
    }

}
