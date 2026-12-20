<?php

namespace App\Services\Creator;

use App\Models\FeedEvent;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class CreatorPostAnalyticsService
{
    public function viewsQuery(int $creatorId, CarbonInterface $start, ?int $postId = null): Builder
    {
        $imageViews = DB::table('feed_events as event')
            ->join('posts as post', 'post.id', '=', 'event.post_id')
            ->where('post.user_id', $creatorId)
            ->where('post.type', '!=', 'video')
            ->where('event.event_type', 'post_dwell')
            ->where('event.watch_time_seconds', '>=', 3)
            ->where('event.created_at', '>=', $start)
            ->when($postId, fn (Builder $query) => $query->where('event.post_id', $postId))
            ->selectRaw('event.post_id, event.user_id, event.created_at as viewed_at, event.metadata');

        $videoViews = DB::table('feed_events as event')
            ->join('posts as post', 'post.id', '=', 'event.post_id')
            ->where('post.user_id', $creatorId)
            ->where('post.type', 'video')
            ->whereIn('event.event_type', ['video_play', 'video_watch', 'video_complete', 'video_skip', 'video_loop'])
            ->where('event.created_at', '>=', $start)
            ->when($postId, fn (Builder $query) => $query->where('event.post_id', $postId))
            ->groupBy('event.post_id', 'event.user_id')
            ->groupByRaw('COALESCE(event.session_id, CAST(event.id AS CHAR))')
            ->havingRaw('SUM(event.watch_time_seconds) >= 3')
            ->selectRaw('event.post_id, event.user_id, MIN(event.created_at) as viewed_at, MIN(event.metadata) as metadata');

        return DB::query()->fromSub($imageViews->unionAll($videoViews), 'creator_views');
    }

    public function summary(int $creatorId, CarbonInterface $start, ?int $postId = null): array
    {
        $query = $this->viewsQuery($creatorId, $start, $postId);

        $threeSecondSessions = DB::table('feed_events')->where('post_id', $postId)
            ->where('created_at', '>=', $start)
            ->whereIn('event_type', ['video_play', 'video_watch', 'video_complete', 'video_skip', 'video_loop'])
            ->selectRaw('user_id, COALESCE(session_id, CAST(id AS CHAR)) as playback_session, SUM(watch_time_seconds) as watched')
            ->groupBy('user_id', 'playback_session')->having('watched', '>=', 3)->get();

        return [
            'views' => (clone $query)->count(),
            'viewers' => (clone $query)->whereNotNull('user_id')->distinct()->count('user_id'),
        ];
    }

    public function overallSummary(int $creatorId, CarbonInterface $start): array
    {
        $query = $this->overallViewsQuery($creatorId, $start);

        return [
            'views' => (clone $query)->count(),
            'viewers' => (clone $query)->whereNotNull('user_id')->distinct()->count('user_id'),
        ];
    }

    public function byPost(int $creatorId, CarbonInterface $start): array
    {
        return $this->viewsQuery($creatorId, $start)
            ->selectRaw('post_id, COUNT(*) as views, COUNT(DISTINCT user_id) as viewers')
            ->groupBy('post_id')->get()->keyBy('post_id')->all();
    }

    public function daily(int $creatorId, CarbonInterface $start): array
    {
        return $this->overallViewsQuery($creatorId, $start)
            ->selectRaw('DATE(viewed_at) as day, COUNT(*) as total')
            ->groupByRaw('DATE(viewed_at)')->orderBy('day')->get()
            ->map(fn ($row): array => ['date' => $row->day, 'views' => (int) $row->total])->all();
    }

    private function overallViewsQuery(int $creatorId, CarbonInterface $start): Builder
    {
        $postViews = $this->viewsQuery($creatorId, $start)
            ->select('post_id', 'user_id', 'viewed_at', 'metadata');
        $storyViews = DB::table('creator_story_views')->where('creator_id', $creatorId)
            ->where('viewed_at', '>=', $start)
            ->selectRaw('frame_id as post_id, viewer_id as user_id, viewed_at, NULL as metadata');

        return DB::query()->fromSub($postViews->unionAll($storyViews), 'creator_all_views');
    }

    public function reach(int $postId, CarbonInterface $start): int
    {
        return FeedEvent::query()->where('post_id', $postId)->where('event_type', 'post_impression')
            ->where('created_at', '>=', $start)->whereNotNull('user_id')
            ->distinct()->count('user_id');
    }

    public function traffic(int $creatorId, CarbonInterface $start, int $postId): array
    {
        return $this->viewsQuery($creatorId, $start, $postId)
            ->selectRaw("JSON_EXTRACT(metadata, '$.source') as source, COUNT(*) as views")
            ->groupByRaw("JSON_EXTRACT(metadata, '$.source')")
            ->get()->map(fn ($row): array => [
                'source' => trim((string) ($row->source ?? 'unknown'), '"') ?: 'unknown',
                'views' => (int) $row->views,
            ])->all();
    }

    public function audienceSplit(int $creatorId, CarbonInterface $start, int $postId): array
    {
        $views = $this->viewsQuery($creatorId, $start, $postId);
        $followers = (clone $views)->whereExists(function ($query) use ($creatorId): void {
            $query->selectRaw('1')->from('follows')
                ->whereColumn('follows.follower_id', 'creator_views.user_id')
                ->where('follows.following_id', $creatorId)
                ->where('follows.status', 'following');
        })->count();
        $total = (clone $views)->count();

        return [
            'followers' => $followers,
            'non_followers' => max(0, $total - $followers),
        ];
    }

    public function videoMetrics(int $postId, CarbonInterface $start): array
    {
        $events = FeedEvent::query()->where('post_id', $postId)->where('created_at', '>=', $start)
            ->whereIn('event_type', ['video_play', 'video_watch', 'video_complete', 'video_skip', 'video_loop']);
        $watch = (float) (clone $events)->sum('watch_time_seconds');
        $plays = (int) (clone $events)->whereIn('event_type', ['video_play', 'video_watch'])->count();
        $completions = (int) (clone $events)->where('event_type', 'video_complete')->count();
        $threeSecondSessions = DB::table('feed_events')->where('post_id', $postId)
            ->where('created_at', '>=', $start)
            ->whereIn('event_type', ['video_play', 'video_watch', 'video_complete', 'video_skip', 'video_loop'])
            ->selectRaw('user_id, COALESCE(session_id, CAST(id AS CHAR)) as playback_session, SUM(watch_time_seconds) as watched')
            ->groupBy('user_id', 'playback_session')->having('watched', '>=', 3)->get();

        return [
            'watch_time_seconds' => round($watch, 3),
            'average_watch_time_seconds' => $plays > 0 ? round($watch / $plays, 3) : 0,
            'three_second_views' => $threeSecondSessions->pluck('user_id')->filter()->unique()->count(),
            'completions' => $completions,
            'completion_rate' => $plays > 0 ? round($completions / $plays, 4) : 0,
        ];
    }

    public function demographics(int $creatorId, CarbonInterface $start, int $postId): array
    {
        $viewers = $this->viewsQuery($creatorId, $start, $postId)->whereNotNull('user_id')
            ->select('user_id')->distinct()->pluck('user_id');
        if ($viewers->isEmpty()) return ['countries' => [], 'genders' => [], 'ages' => []];

        $users = DB::table('users')->whereIn('id', $viewers)->get(['country', 'gender', 'age']);
        return [
            'countries' => $users->groupBy(fn ($user) => $user->country ?: 'unknown')->map->count()->all(),
            'genders' => $users->groupBy(fn ($user) => $user->gender ?: 'unknown')->map->count()->all(),
            'ages' => $users->groupBy(function ($user): string {
                $age = (int) ($user->age ?? 0);
                return $age < 18 ? 'under_18' : ($age <= 24 ? '18_24' : ($age <= 34 ? '25_34' : ($age <= 44 ? '35_44' : '45_plus')));
            })->map->count()->all(),
        ];
    }

    public function shareSources(int $creatorId, CarbonInterface $start, int $postId): array
    {
        return DB::table('creator_post_interactions')->where('creator_id', $creatorId)->where('post_id', $postId)
            ->where('interaction_type', 'share')->where('occurred_at', '>=', $start)
            ->selectRaw('source, COUNT(*) as total')->groupBy('source')->orderByDesc('total')->get()
            ->map(fn ($row): array => ['source' => $row->source ?: 'unknown', 'shares' => (int) $row->total])->all();
    }
}
