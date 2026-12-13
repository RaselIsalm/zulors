<?php

namespace App\Http\Controllers\Api\User\Pin;

use App\Models\Pin;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Services\Timeline\TimelineFollowRelationshipEnricher;
use App\Traits\Http\Api\SupportsApiResponses;
use App\Http\Resources\User\Timeline\TimelineResource;

class PinController extends Controller
{
    use SupportsApiResponses;

    public function getGlobalPinnedPosts(Request $request)
    {
        $pinedPosts = Pin::query()->globalPinnedPosts()->with(['pinnable' => function($query) {
            $query->timelineFormatPosts();
        }])->latest()->get();
        $timelinePosts = $pinedPosts->map(function($pin) use ($request) {
            return TimelineResource::make($pin->pinnable)
                ->response($request)
                ->getData(true)['data'] ?? [];
        })->all();
        $timelinePosts = app(TimelineFollowRelationshipEnricher::class)
            ->enrich(['data' => $timelinePosts], me())['data'];

        return $this->responseSuccess([
            'data' => $timelinePosts
        ]);
    }
}
