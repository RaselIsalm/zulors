<?php

namespace App\Http\Controllers\Api\User\Creator;

use App\Events\User\Creator\CreatorDashboardUpdatedEvent;
use App\Enums\Post\PostStatus;
use App\Enums\Story\StoryStatus;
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
            ->latest()->limit(50)->get()]);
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

        $earnings = CreatorMonetizationEarning::query()->where('creator_id', $user->id)
            ->whereNotNull('credited_at')->where('credited_at', '>=', $start)->sum('amount_cents');
        $budgetPeriod = $service->budgetPeriod();
        $pendingEarnings = $service->monetizableViewsQuery()->where('creator_id', $user->id)
            ->where('currency', $budgetPeriod['currency'])->where('qualified_at', '>=', now()->startOfMonth())
            ->where('qualified_at', '<', now())->count();
        $estimatedRate = $service->estimatedRateCents($user);
        $postQualifiedStats = $this->qualifiedStats('post', $posts->pluck('id')->all(), $start);

        $content = $posts->map(function (Post $post) use ($postViews, $postQualifiedStats, $estimatedRate): array {
            $viewMetrics = $postViews[$post->id] ?? null;
            $qualified = $postQualifiedStats[$post->id] ?? ['range' => 0, 'month' => 0];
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
                'qualified_views' => $qualified['range'],
                'estimated_earnings_cents' => (int) round($qualified['month'] * $estimatedRate),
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
                'views' => 0,
                'viewers' => 0,
                'qualified_views' => 0,
                'estimated_earnings_cents' => 0,
                'engagement' => (int) $frame->reactions->sum('reactions_count'),
                'comments' => 0,
                'shares' => 0,
                'reactions' => (int) $frame->reactions->sum('reactions_count'),
            ]);
        $storyIds = $stories->pluck('id')->all();
        $storyViewStats = $this->storyViewStats((int) $user->id, $storyIds, $start);
        $storyQualifiedStats = $this->qualifiedStats('story', $storyIds, $start);
        $stories = $stories->map(function (array $story) use ($storyViewStats, $storyQualifiedStats, $estimatedRate): array {
            $views = $storyViewStats[$story['id']] ?? ['views' => 0, 'viewers' => 0];
            $qualified = $storyQualifiedStats[$story['id']] ?? ['range' => 0, 'month' => 0];
            $story['views'] = $views['views'];
            $story['viewers'] = $views['viewers'];
            $story['qualified_views'] = $qualified['range'];
            $story['estimated_earnings_cents'] = (int) round($qualified['month'] * $estimatedRate);
            return $story;
        });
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
                'new_followers' => $follows,
                'total_followers' => (int) $user->followers_count,
                'engagement_scope' => 'lifetime_latest_30_posts',
                'qualified_views' => $qualifiedViews,
                'estimated_earnings_cents' => (int) round($pendingEarnings * $estimatedRate),
                'wallet_balance' => $user->wallet?->balance?->getAmount() ?? 0,
                'wallet_currency' => $user->wallet?->currency,
                'settled_earnings_cents' => (int) $earnings,
                'budget_period' => $budgetPeriod,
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
            'days' => $days,
            'id' => $post->id,
            'type' => $post->type->value,
            'caption' => $post->content,
            'hash_id' => $post->hash_id,
            'preview_url' => $post->media->first()?->thumbnail_url ?: $post->media->first()?->source_url,
            'published_at' => $post->created_at?->toJSON(),
            'reach' => $analytics->reach($post->id, $start),
            'views' => $views['views'],
            'viewers' => $views['viewers'],
            'qualified_views' => (clone $qualified)->where('qualified_at', '>=', $start)->where('qualified_at', '<=', now())->count(),
            'traffic' => $analytics->traffic($user->id, $start, $post->id),
            'audience' => $analytics->audienceSplit($user->id, $start, $post->id),
            'video_metrics' => $post->type->value === 'video' ? $analytics->videoMetrics($post->id, $start) : null,
            'demographics' => $analytics->demographics($user->id, $start, $post->id),
            'share_sources' => $analytics->shareSources($user->id, $start, $post->id),
            'earnings_cents' => (int) round((clone $qualified)->where('qualified_at', '>=', now()->startOfMonth())->where('qualified_at', '<=', now())
                ->count() * $service->estimatedRateCents($user)),
            'engagement' => (int) $post->comments_count + (int) $post->shares_count + (int) $post->bookmarks_count + (int) $post->reactions->sum('reactions_count'),
            'engagement_scope' => 'lifetime',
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
        $timeline = null;

        if ($type !== 'story') {
            $viewCounts = $analytics->viewsQuery($user->id, $start)
                ->selectRaw('post_id, COUNT(*) as views, COUNT(DISTINCT user_id) as viewers')->groupBy('post_id');
            $reactionCounts = DB::table('reactions')->where('reactable_type', (new Post())->getMorphClass())
                ->selectRaw('reactable_id, SUM(reactions_count) as total')->groupBy('reactable_id');
            $timeline = DB::table('posts as posts')->where('posts.user_id', $user->id)->where('posts.status', PostStatus::ACTIVE)
                ->where('posts.created_at', '>=', $start)
                ->when(! in_array($type, ['all', 'story'], true), fn ($query) => $query->where('posts.type', $type))
                ->leftJoinSub($viewCounts, 'creator_content_views', 'creator_content_views.post_id', '=', 'posts.id')
                ->leftJoinSub($reactionCounts, 'creator_content_reactions', 'creator_content_reactions.reactable_id', '=', 'posts.id')
                ->selectRaw("'post' as content_type, posts.id as content_id, posts.created_at as published_at")
                ->selectRaw('COALESCE(creator_content_views.views, 0) as views, COALESCE(creator_content_views.viewers, 0) as viewers')
                ->selectRaw('(posts.comments_count + posts.shares_count + posts.bookmarks_count + COALESCE(creator_content_reactions.total, 0)) as engagement');
        }

        if (in_array($type, ['all', 'story'], true)) {
            $storyViews = DB::table('creator_story_views')->where('creator_id', $user->id)->where('viewed_at', '>=', $start)
                ->selectRaw('frame_id, COUNT(*) as views, COUNT(DISTINCT viewer_id) as viewers')->groupBy('frame_id');
            $storyReactions = DB::table('reactions')->where('reactable_type', (new StoryFrame())->getMorphClass())
                ->selectRaw('reactable_id, SUM(reactions_count) as total')->groupBy('reactable_id');
            $activeStories = DB::table('story_frames as frames')->join('stories', 'stories.id', '=', 'frames.story_id')
                ->where('stories.user_id', $user->id)->where('frames.status', StoryStatus::ACTIVE->value)->whereNotNull('frames.expires_at')
                ->where('frames.expires_at', '>', now())->where('frames.created_at', '>=', $start)
                ->leftJoinSub($storyViews, 'creator_story_view_counts', 'creator_story_view_counts.frame_id', '=', 'frames.id')
                ->leftJoinSub($storyReactions, 'creator_story_reactions', 'creator_story_reactions.reactable_id', '=', 'frames.id')
                ->selectRaw("'story_active' as content_type, frames.id as content_id, frames.created_at as published_at")
                ->selectRaw('COALESCE(creator_story_view_counts.views, 0) as views, COALESCE(creator_story_view_counts.viewers, 0) as viewers')
                ->selectRaw('COALESCE(creator_story_reactions.total, 0) as engagement');
            $archivedStories = DB::table('creator_story_contents as archived')->where('archived.creator_id', $user->id)
                ->where('archived.published_at', '>=', $start)->where('archived.expires_at', '<', now())
                ->leftJoinSub($storyViews, 'creator_story_view_counts', 'creator_story_view_counts.frame_id', '=', 'archived.frame_id')
                ->selectRaw("'story_archived' as content_type, archived.frame_id as content_id, archived.published_at")
                ->selectRaw('COALESCE(creator_story_view_counts.views, 0) as views, COALESCE(creator_story_view_counts.viewers, 0) as viewers, 0 as engagement');
            $stories = $activeStories->unionAll($archivedStories);
            $timeline = $timeline ? $timeline->unionAll($stories) : $stories;
        }

        $ordered = DB::query()->fromSub($timeline, 'creator_items');
        if ($sort === 'views') $ordered->orderByDesc('views');
        if ($sort === 'engagement') $ordered->orderByDesc('engagement');
        $ordered->orderByDesc('published_at')->orderByDesc('content_id')->orderBy('content_type');
        $total = DB::query()->fromSub($timeline, 'creator_items')->count();
        $rows = $ordered->forPage($page, 24)->get();
        $postIds = $rows->where('content_type', 'post')->pluck('content_id')->map(fn ($id) => (int) $id)->all();
        $activeStoryIds = $rows->where('content_type', 'story_active')->pluck('content_id')->map(fn ($id) => (int) $id)->all();
        $archivedStoryIds = $rows->where('content_type', 'story_archived')->pluck('content_id')->map(fn ($id) => (int) $id)->all();
        $posts = Post::query()->where('user_id', $user->id)->whereIn('id', $postIds)->with(['media'])->get()->keyBy('id');
        $activeStories = StoryFrame::query()->whereIn('id', $activeStoryIds)->with(['media', 'story'])->get()->keyBy('id');
        $archivedStories = DB::table('creator_story_contents')->where('creator_id', $user->id)
            ->whereIn('frame_id', $archivedStoryIds)->get()->keyBy('frame_id');
        $postQualifiedStats = $this->qualifiedStats('post', $postIds, $start);
        $storyQualifiedStats = $this->qualifiedStats('story', array_merge($activeStoryIds, $archivedStoryIds), $start);

        $items = $rows->map(function (object $row) use ($posts, $activeStories, $archivedStories, $postQualifiedStats, $storyQualifiedStats, $estimatedRate): ?array {
            $metrics = ['views' => (int) $row->views, 'viewers' => (int) $row->viewers, 'engagement' => (int) $row->engagement];
            if ($row->content_type === 'post') {
                $post = $posts->get((int) $row->content_id);
                return $post ? $this->postItem($post, $metrics, $postQualifiedStats[$post->id] ?? ['range' => 0, 'month' => 0], $estimatedRate) : null;
            }
            if ($row->content_type === 'story_active') {
                $story = $activeStories->get((int) $row->content_id);
                return $story ? $this->storyItem($story, $metrics, $storyQualifiedStats[$story->id] ?? ['range' => 0, 'month' => 0], $estimatedRate) : null;
            }
            $story = $archivedStories->get((int) $row->content_id);
            return $story ? $this->archivedStoryItem($story, $metrics, $storyQualifiedStats[(int) $story->frame_id] ?? ['range' => 0, 'month' => 0], $estimatedRate) : null;
        })->filter()->values();

        return $this->responseSuccess(['data' => [
            'items' => $items->all(),
            'page' => $page,
            'has_more' => $total > $page * 24,
            'total' => $total,
            'days' => (int) ($data['days'] ?? 30),
        ]]);
    }

    public function storyInsights(Request $request, int $frameId, CreatorMonetizationService $service)
    {
        $user = $request->user();
        $this->ensureApproved($user);
        $days = $request->validate(['days' => ['nullable', 'integer', 'in:7,14,30']])['days'] ?? 30;
        $start = now()->subDays($days - 1)->startOfDay();
        $frame = StoryFrame::query()->whereKey($frameId)->whereHas('story', fn ($query) => $query->where('user_id', $user->id))
            ->with('reactions')->first();
        if (! $frame) {
            $archived = DB::table('creator_story_contents')->where('creator_id', $user->id)->where('frame_id', $frameId)->firstOrFail();
            $qualified = $service->monetizableViewsQuery()->where('content_type', 'story')->where('content_id', $frameId);
            $views = DB::table('creator_story_views')->where('frame_id', $frameId)->where('viewed_at', '>=', $start);
            return $this->responseSuccess(['data' => [
                'id' => (int) $archived->frame_id,
                'type' => 'story',
                'caption' => $archived->caption,
                'days' => (int) $days,
                'views' => (clone $views)->count(),
                'viewers' => (clone $views)->distinct()->count('viewer_id'),
                'qualified_views' => (clone $qualified)->where('qualified_at', '>=', $start)->where('qualified_at', '<=', now())->count(),
                'earnings_cents' => (int) round((clone $qualified)->where('qualified_at', '>=', now()->startOfMonth())->where('qualified_at', '<=', now())->count() * $service->estimatedRateCents($user)),
                'engagement' => 0, 'engagement_scope' => 'lifetime', 'comments' => 0, 'shares' => 0, 'reactions' => [],
            ]]);
        }
        $qualified = $service->monetizableViewsQuery()->where('content_type', 'story')->where('content_id', $frame->id);
        $views = DB::table('creator_story_views')->where('frame_id', $frame->id)->where('viewed_at', '>=', $start);

        return $this->responseSuccess(['data' => [
            'id' => $frame->id,
            'type' => 'story',
            'caption' => $frame->content,
            'days' => (int) $days,
            'views' => (clone $views)->count(),
            'viewers' => (clone $views)->distinct()->count('viewer_id'),
            'qualified_views' => (clone $qualified)->where('qualified_at', '>=', $start)->where('qualified_at', '<=', now())->count(),
            'earnings_cents' => (int) round((clone $qualified)->where('qualified_at', '>=', now()->startOfMonth())->where('qualified_at', '<=', now())
                ->count() * $service->estimatedRateCents($user)),
            'engagement' => (int) $frame->reactions->sum('reactions_count'),
            'engagement_scope' => 'lifetime',
            'comments' => 0,
            'shares' => 0,
            'reactions' => $frame->reactions->map(fn ($reaction): array => ['id' => $reaction->unified_id, 'count' => (int) $reaction->reactions_count])->values(),
        ]]);
    }

    private function ensureApproved(User $user): void
    {
        abort_unless(CreatorMonetizationApplication::query()->where('user_id', $user->id)->where('status', 'approved')->exists(), 403);
    }

    private function qualifiedStats(string $contentType, array $contentIds, $start): array
    {
        if ($contentIds === []) return [];
        $monthStart = now()->startOfMonth();
        $from = $start->lt($monthStart) ? $start : $monthStart;
        return DB::table('creator_qualified_views')->where('earning_eligible', true)->where('content_type', $contentType)
            ->whereIn('content_id', $contentIds)->where('qualified_at', '>=', $from)->where('qualified_at', '<=', now())
            ->selectRaw('content_id, SUM(CASE WHEN qualified_at >= ? THEN 1 ELSE 0 END) as range_views', [$start])
            ->selectRaw('SUM(CASE WHEN qualified_at >= ? THEN 1 ELSE 0 END) as month_views', [$monthStart])
            ->groupBy('content_id')->get()->mapWithKeys(fn ($row): array => [(int) $row->content_id => [
                'range' => (int) $row->range_views,
                'month' => (int) $row->month_views,
            ]])->all();
    }

    private function storyViewStats(int $creatorId, array $frameIds, $start): array
    {
        if ($frameIds === []) return [];
        return DB::table('creator_story_views')->where('creator_id', $creatorId)->whereIn('frame_id', $frameIds)
            ->where('viewed_at', '>=', $start)->where('viewed_at', '<=', now())
            ->selectRaw('frame_id, COUNT(*) as views, COUNT(DISTINCT viewer_id) as viewers')->groupBy('frame_id')
            ->get()->mapWithKeys(fn ($row): array => [(int) $row->frame_id => [
                'views' => (int) $row->views,
                'viewers' => (int) $row->viewers,
            ]])->all();
    }

    private function postItem(Post $post, array $metrics, array $qualified, float $estimatedRate): array
    {
        return [
            'id' => $post->id,
            'content_type' => 'post',
            'hash_id' => $post->hash_id,
            'type' => $post->type->value,
            'caption' => $post->content,
            'published_at' => $post->created_at?->toJSON(),
            'preview_url' => $post->media->first()?->thumbnail_url ?: $post->media->first()?->source_url,
            'views' => $metrics['views'],
            'viewers' => $metrics['viewers'],
            'qualified_views' => $qualified['range'],
            'estimated_earnings_cents' => (int) round($qualified['month'] * $estimatedRate),
            'engagement' => $metrics['engagement'],
            'engagement_scope' => 'lifetime',
        ];
    }

    private function storyItem(StoryFrame $frame, array $metrics, array $qualified, float $estimatedRate): array
    {
        return [
            'id' => $frame->id,
            'content_type' => 'story',
            'story_uuid' => $frame->story?->story_uuid,
            'type' => $frame->type->value,
            'caption' => $frame->content,
            'published_at' => $frame->created_at?->toJSON(),
            'preview_url' => $frame->media->first()?->thumbnail_url ?: $frame->media->first()?->source_url,
            'views' => $metrics['views'],
            'viewers' => $metrics['viewers'],
            'qualified_views' => $qualified['range'],
            'estimated_earnings_cents' => (int) round($qualified['month'] * $estimatedRate),
            'engagement' => $metrics['engagement'],
            'engagement_scope' => 'lifetime',
        ];
    }

    private function archivedStoryItem(object $story, array $metrics, array $qualified, float $estimatedRate): array
    {
        return [
            'id' => (int) $story->frame_id,
            'content_type' => 'story',
            'type' => $story->type,
            'caption' => $story->caption,
            'published_at' => $story->published_at,
            'preview_url' => null,
            'views' => $metrics['views'],
            'viewers' => $metrics['viewers'],
            'qualified_views' => $qualified['range'],
            'estimated_earnings_cents' => (int) round($qualified['month'] * $estimatedRate),
            'engagement' => $metrics['engagement'],
            'engagement_scope' => 'lifetime',
        ];
    }

}
