<?php

namespace App\Http\Controllers\Api\User\Timeline;

use App\Http\Controllers\Controller;
use App\Services\Timeline\PostEngagementService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PostEngagementController extends Controller
{
    public function snapshots(Request $request, PostEngagementService $service)
    {
        abort_unless(config('post_engagement.sync'), 404);
        $data = $request->validate(['ids' => ['required', 'array', 'max:50'], 'ids.*' => ['integer', 'min:1']]);
        $posts = $service->visible($request->user())->whereIn('id', $data['ids'])->with('reactions')->get();
        return response()->json(['data' => $posts->map(fn ($post) => $service->snapshot($post, $request)), 'unavailable' => array_values(array_map('intval', array_diff($data['ids'], $posts->modelKeys())))])->header('Cache-Control', 'private, no-store');
    }

    public function insights(Request $request, string $hashId, PostEngagementService $service)
    {
        abort_unless(config('post_engagement.insights'), 404);
        $data = $request->validate(['days' => ['sometimes', 'integer', 'in:7,14,30']]);
        $post = $service->visible($request->user(), true)->whereHashId($hashId)->firstOrFail();
        $own = $request->user()?->id === $post->user_id;
        $result = [
            'post_id' => $post->id, 'hash_id' => $post->hash_id,
            'views' => (int) $post->views_count,
            'historical_views' => $post->historical_views === null ? null : (int) $post->historical_views,
            'verified_since' => $post->views_verified_since,
            'definition' => 'At least 50% visible for 3 continuous seconds; one qualified view per viewer in a rolling 24 hours. Historical views were not visibility verified.',
            'can_view_breakdown' => $own,
        ];
        if ($own) {
            $days = $data['days'] ?? 7;
            $rows = DB::table('post_view_receipts')->where('post_id', $post->id)->where('counted', true)
                ->where('qualified_at', '>=', now()->subDays($days - 1)->startOfDay());
            $result += [
                'days' => $days,
                'qualified_views' => (clone $rows)->count(),
                'qualified_reach' => (clone $rows)->distinct()->count('viewer_key'),
                'daily' => (clone $rows)->selectRaw('DATE(qualified_at) as day, COUNT(*) as views')->groupByRaw('DATE(qualified_at)')->orderBy('day')->get(),
                'placements' => (clone $rows)->selectRaw('surface, COUNT(*) as views')->groupBy('surface')->get(),
                'share_definition' => 'Recorded share actions, not verified delivery to an external recipient.',
            ];
        }
        return response()->json(['data' => $result])->header('Cache-Control', 'private, no-store');
    }

    public function restore(Request $request, int $postId)
    {
        abort_unless(config('post_engagement.lifecycle'), 404);
        $post = \App\Models\Post::findOrFail($postId);
        abort_unless($post->user_id === $request->user()->id, 403);
        app(\App\Services\Ad\CampaignPostLifecycle::class)->restore($post);
        return response()->json(['data' => ['post_id' => $postId, 'campaigns_resumed' => false]]);
    }
}
