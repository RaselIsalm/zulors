<?php
/*
|--------------------------------------------------------------------------
| Zulors - The Zulors Web Application.
|--------------------------------------------------------------------------
| Author: Mansur Terla. Full-Stack Web Developer, UI/UX Designer.
| Website: www.terla.me
| E-mail: mansurtl.contact@gmail.com
| Instagram: @mansur_terla
| Telegram: @mansurtl_contact
|--------------------------------------------------------------------------
| Copyright (c)  Zulors. All rights reserved.
|--------------------------------------------------------------------------
*/

namespace App\Http\Controllers\Api\User\Story;

use App\Actions\Recommend\FetchFollowRecommendation;
use App\Actions\Story\DeleteStoryFrameAction;
use App\Database\Configs\Table;
use App\Enums\Media\MediaStatus;
use App\Enums\Story\StoryStatus;
use App\Events\User\Story\StoryCreatedEvent;
use App\Events\User\Story\StoryRailChangedEvent;
use App\Events\User\Creator\CreatorDashboardUpdatedEvent;
use App\Jobs\User\Story\ProcessStoryVideo;
use App\Http\Controllers\Controller;
use App\Http\Resources\User\Story\FeedCollection;
use App\Http\Resources\User\Story\FeedResource;
use App\Http\Resources\User\Story\StoryCollection;
use App\Http\Resources\User\Story\ViewCollection;
use App\Http\Resources\User\Recommend\FollowResource;
use App\Models\Story;
use App\Models\StoryFrame;
use App\Models\StoryMusicTrack;
use App\Notifications\User\Story\StoryLikedNotification;
use App\Rules\X\XRule;
use App\Services\Reaction\ReactionService;
use App\Services\Media\Cloudflare\CloudflareStreamService;
use App\Traits\Http\Api\SupportsApiResponses;
use App\Traits\Http\Controllers\Api\User\Story\InteractsWithDraftStoryFrame;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

class StoryController extends Controller
{
    use InteractsWithDraftStoryFrame,
        AuthorizesRequests,
        SupportsApiResponses;

    public function __construct()
    {
        $this->fetchOrInitializeDraftStoryFrame();
    }

    public function getStories(Request $request, string $storyId)
    {
        if(Str::isUuid($storyId)) {
            $storyData = $this->visibleStoriesQuery()->where('story_uuid', $storyId)->with($this->storyViewerRelations())->first();

            if($storyData) {
                if($request->boolean('focus')) {
                    return $this->responseSuccess(['data' => StoryCollection::make(collect([$storyData]))]);
                }

                $otherRelevantStories = $this->visibleStoriesQuery()->whereNot('story_uuid', $storyId)->with($this->storyViewerRelations())->get();
                $stories = $otherRelevantStories->prepend($storyData);

                return $this->responseSuccess([
                    'data' => StoryCollection::make($stories)
                ]);
            }
        }

        return $this->responseResourceNotFoundError('Story', $storyId);
    }

    public function getFeed(Request $request)
    {
        $storiesFeed = $this->visibleStoriesQuery()->with($this->storyFeedRelations())->latest('updated_at')->get();

        return $this->responseSuccess([
            'data' => FeedCollection::make($storiesFeed)
        ]);
    }

    public function getRail(Request $request)
    {
        $suggestionsOnly = $request->query('part') === 'suggestions';
        $storyOffset = min(10000, max(0, $request->integer('offset', 0)));
        $storyLimit = min(48, max(1, $request->integer('story_limit', 24)));
        $storyItems = collect();

        if($suggestionsOnly) {
            $storyOwnerIds = $this->visibleStoriesQuery()->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        }
        else {
            $storiesFeed = $this->visibleStoriesQuery()
                ->with($this->storyFeedRelations())
                ->latest('updated_at')
                ->get();

            $storyItems = $storiesFeed
                ->map(function (Story $story) use ($request) {
                    $feed = FeedResource::make($story)->resolve($request);
                    $user = $story->user;
                    $previewFrame = $story->frames->first(fn ($frame) => $frame->status === StoryStatus::ACTIVE);
                    $previewMedia = $previewFrame?->media?->first();

                    return array_merge($feed, [
                        'type' => 'story',
                        'preview_url' => $previewMedia?->type?->isVideo()
                            ? ($previewMedia->thumbnail_url ?: $previewMedia->lqip_base64)
                            : ($previewMedia?->lqip_base64 ?: $previewMedia?->thumbnail_url ?: $previewMedia?->source_url),
                        'user' => [
                            'id' => $user?->id,
                            'name' => $user?->name,
                            'username' => $user?->username,
                            'avatar_url' => $user?->avatar_url,
                            'verified' => (bool) $user?->verified,
                        ],
                    ]);
                })
                ->sortByDesc(function (array $storyItem) {
                    return ($storyItem['is_owner'] ? 100000 : 0)
                        + (! $storyItem['is_seen'] ? 10000 : 0);
                })
                ->values();

            $storyOwnerIds = $storiesFeed->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        }

        if(! $suggestionsOnly && ! $request->boolean('include_suggestions', true)) {
            return $this->responseSuccess([
                'data' => [
                    'items' => $storyItems->slice($storyOffset, $storyLimit)->values()->all(),
                    'meta' => [
                        'generated_at' => now()->toIso8601String(),
                        'story_count' => $storyItems->count(),
                        'next_offset' => $storyOffset + $storyLimit < $storyItems->count() ? $storyOffset + $storyLimit : null,
                        'suggestion_count' => 0,
                    ],
                ],
            ]);
        }

        $recommendationLimit = min(12, max(4, $request->integer('limit', 8)));
        $recommendations = (new FetchFollowRecommendation())->handle($recommendationLimit);
        $recommendationIds = $recommendations->pluck('id')->map(fn ($id) => (int) $id)->all();
        $activeStoryOwnerIds = Story::query()
            ->whereIn('user_id', $recommendationIds)
            ->whereHas('frames', fn ($query) => $query->relevantStories())
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->flip();

        $viewer = me();
        $suggestions = $recommendations
            ->reject(fn ($user) => in_array((int) $user->id, $storyOwnerIds, true))
            ->map(function ($user) use ($request, $viewer, $activeStoryOwnerIds) {
                $userData = FollowResource::make($user)->resolve($request);
                $sameCity = filled($viewer->city) && filled($user->city) && $viewer->city === $user->city;
                $sameCountry = filled($viewer->country) && filled($user->country) && $viewer->country === $user->country;
                $reason = $sameCity
                    ? 'same_city'
                    : ($sameCountry ? 'same_country' : ((int) ($user->mutual_followers_count ?? 0) > 0 ? 'mutual_followers' : 'recommended'));

                return [
                    'type' => 'suggestion',
                    'user' => $userData,
                    'has_active_story' => $activeStoryOwnerIds->has((int) $user->id),
                    'reason' => $reason,
                ];
            })
            ->values();

        $hasOtherStories = collect($storyOwnerIds)->contains(fn (int $ownerId) => $ownerId !== (int) $viewer->id);
        $suggestionLimit = $hasOtherStories ? 3 : 8;
        $displayedSuggestions = $suggestions->take($suggestionLimit);

        $items = $suggestionsOnly ? $displayedSuggestions : $storyItems->slice($storyOffset, $storyLimit)->concat($displayedSuggestions);

        return $this->responseSuccess([
            'data' => [
                'items' => $items->values()->all(),
                'meta' => [
                    'generated_at' => now()->toIso8601String(),
                    'story_count' => count($storyOwnerIds),
                    'next_offset' => $storyOffset + $storyLimit < $storyItems->count() ? $storyOffset + $storyLimit : null,
                    'suggestion_count' => $displayedSuggestions->count(),
                ],
            ],
        ]);
    }

    public function create(Request $request)
    {
        $storyMedia = $this->draftStoryFrame->media()->first();

        if(empty($storyMedia)) {
            return $this->responseValidationError([
                'message' => 'Media file is required before creating a story.',
                'errors' => [
                    'media' => [
                        'Media file is required before creating a story.'
                    ]
                ]
            ]);
        }

        else{
            $request->validate([
                'content' => ['nullable', 'string', XRule::join('max', config('story.validation.content.max'))],
                'story_music_track_id' => ['nullable', 'integer'],
                'story_music_baked' => ['nullable', 'boolean'],
                'story_image_transform' => ['nullable', 'array'],
                'story_image_transform.scale' => ['nullable', 'numeric', 'between:1,4'],
                'story_image_transform.translateX' => ['nullable', 'numeric', 'between:-10000,10000'],
                'story_image_transform.translateY' => ['nullable', 'numeric', 'between:-10000,10000'],
                'story_image_transform.rotation' => ['nullable', 'numeric', 'between:-360,360'],
            ]);

            $selectedMusicTrack = $this->findSelectedStoryMusicTrack($request);

            if($request->filled('story_music_track_id') && empty($selectedMusicTrack)) {
                return $this->responseValidationError([
                    'message' => 'Selected story music is no longer available.',
                    'errors' => [
                        'story_music_track_id' => [
                            'Selected story music is no longer available.'
                        ]
                    ]
                ]);
            }

            $isVideo = $this->draftStoryFrame->type->isVideo();
            $isUploadedR2Video = $isVideo
                && in_array(data_get($storyMedia->metadata, 'provider'), ['r2', 'r2_temp', 'r2_direct'], true)
                && data_get($storyMedia->metadata, 'upload_state') === 'uploaded';
            $shouldDispatchR2Video = $isUploadedR2Video
                && data_get($storyMedia->metadata, 'processing_dispatch_source') !== 'story_controller';
            $publishedAt = now();
            $expiresAt = $publishedAt->copy()->addHours(max(1, (int) config('story.expire_after_hours', 24)));

            if(
                $isVideo
                && in_array(data_get($storyMedia->metadata, 'provider'), ['r2', 'r2_temp', 'r2_direct'], true)
                && data_get($storyMedia->metadata, 'upload_state') !== 'uploaded'
            ) {
                return $this->responseValidationError([
                    'message' => 'Please wait until the story video upload reaches 100%.',
                    'errors' => [
                        'media' => [
                            'Please wait until the story video upload reaches 100%.'
                        ]
                    ]
                ]);
            }

            $frameMeta = $this->draftStoryFrame->meta ?? [];

            if(! $isVideo && $request->filled('story_image_transform')) {
                data_set($frameMeta, 'story_image_transform', [
                    'canvas' => ['width' => 1080, 'height' => 1920, 'aspect_ratio' => '9:16'],
                    'foreground' => [
                        'scale' => (float) $request->input('story_image_transform.scale', 1),
                        'translate_x' => (float) $request->input('story_image_transform.translateX', 0),
                        'translate_y' => (float) $request->input('story_image_transform.translateY', 0),
                        'rotation' => (float) $request->input('story_image_transform.rotation', 0),
                        'fit' => 'contain',
                    ],
                    'background' => ['type' => 'blurred_duplicate', 'dark_overlay' => true],
                ]);
            }

            if($selectedMusicTrack) {
                data_set($frameMeta, 'story_music.selected_track', $this->storyMusicSelectionPayload($selectedMusicTrack));
                data_set($frameMeta, 'story_music.mute_original_media', true);
                data_set($frameMeta, 'story_music.baked_into_media', $request->boolean('story_music_baked'));
            }
            else {
                data_forget($frameMeta, 'story_music.selected_track');
                data_forget($frameMeta, 'story_music.mute_original_media');
                data_forget($frameMeta, 'story_music.baked_into_media');
            }

            $canonicalPlaybackPolicy = app(\App\Services\Media\CanonicalVideoPlaybackPolicy::class);
            $videoPlaybackReady = $isVideo && $canonicalPlaybackPolicy->isReady($storyMedia);
            $requiresCanonicalPlayback = $isVideo && ! $videoPlaybackReady;

            $updateData = [
                'content' => e($request->string('content')),
                'status' => $isVideo && ! $videoPlaybackReady ? StoryStatus::PROCESSING : StoryStatus::ACTIVE,
                'created_at' => $publishedAt,
                'expires_at' => $expiresAt,
                'meta' => $frameMeta,
            ];

            if(! $isVideo) {
                $updateData['duration_seconds'] = config('story.image_clip_size');
            }

            $this->draftStoryFrame->update($updateData);

            if($selectedMusicTrack) {
                $selectedMusicTrack->increment('usage_count');
            }

            if($isVideo) {
                $metadata = array_merge($storyMedia->metadata ?? [], [
                    'upload_progress' => 100,
                    'upload_state' => 'uploaded',
                    'upload_completed_at' => now()->toIso8601String(),
                    'processing_progress' => 1,
                    'processing_state' => 'queued',
                    'processing_dispatched_at' => $isUploadedR2Video ? now()->toIso8601String() : null,
                    'processing_updated_at' => now()->toIso8601String()
                ]);

                if($isUploadedR2Video) {
                    $metadata = array_merge($metadata, [
                        'playback_state' => 'processing',
                        'background_processing_state' => 'queued',
                        'background_processing_progress' => 1,
                        'instant_publish' => false,
                        'processing_dispatch_source' => 'story_controller',
                    ]);
                }

                if($requiresCanonicalPlayback) {
                    $metadata['playback_readiness'] = \App\Services\Media\CanonicalVideoPlaybackPolicy::MODE;
                }

                $storyMedia->status = $isUploadedR2Video ? MediaStatus::PROCESSED : MediaStatus::PROCESSING;
                $storyMedia->metadata = $metadata;
                $storyMedia->save();

                if($shouldDispatchR2Video) {
                    ProcessStoryVideo::dispatch($this->draftStoryFrame)->afterCommit();
                }
            }

            event(new StoryCreatedEvent($this->draftStoryFrame));
            if($this->draftStoryFrame->status === StoryStatus::ACTIVE) {
                StoryRailChangedEvent::dispatchSafely();
            }
            CreatorDashboardUpdatedEvent::dispatchSafely((int) $request->user()->id);

            $myStory = $this->draftStoryFrame->story()->with($this->storyFeedRelations())->first();

            return $this->responseSuccess([
                'data' => FeedResource::make($myStory)
            ]);
        }
    }

    public function recordView(Request $request)
    {
        $storyFrameId = $request->integer('frame_id');

        if(is_positive($storyFrameId)) {
            $frameData = $this->findVisibleStoryFrame($storyFrameId);

            if($frameData) {
                if($this->ensureStoryFrameViewed($frameData)) {
                    CreatorDashboardUpdatedEvent::dispatchSafely((int) $frameData->story()->value('user_id'));
                }

                return $this->responseSuccess([
                   'data' => null
                ]);
            }
        }

        return $this->responseResourceNotFoundError('StoryFrame', $storyFrameId);
    }

    public function startCreatorViewSession(Request $request)
    {
        $data = $request->validate([
            'frame_id' => ['required', 'integer', 'min:1'],
        ]);
        $frame = $this->findVisibleStoryFrame((int) $data['frame_id'], ['story']);
        if (! $frame) return $this->responseResourceNotFoundError('StoryFrame', (int) $data['frame_id']);

        $token = app(\App\Services\Creator\CreatorMonetizationService::class)->startStoryViewSession(me(), $frame);

        return $this->responseSuccess(['data' => ['token' => $token]]);
    }

    public function completeCreatorViewSession(Request $request)
    {
        $data = $request->validate([
            'frame_id' => ['required', 'integer', 'min:1'],
            'token' => ['required', 'uuid'],
        ]);
        $frame = $this->findVisibleStoryFrame((int) $data['frame_id'], ['story']);
        if (! $frame) return $this->responseResourceNotFoundError('StoryFrame', (int) $data['frame_id']);

        $qualified = app(\App\Services\Creator\CreatorMonetizationService::class)->completeStoryViewSession(
            me(), $frame, $data['token']);

        if ($qualified) {
            CreatorDashboardUpdatedEvent::dispatchSafely((int) $frame->story->user_id);
        }

        return $this->responseSuccess(['data' => ['qualified' => $qualified]]);
    }

    private function findSelectedStoryMusicTrack(Request $request): ?StoryMusicTrack
    {
        $trackId = $request->integer('story_music_track_id');

        if(! is_positive($trackId)) {
            return null;
        }

        $track = StoryMusicTrack::query()->active()->find($trackId);

        if($track && $track->isAvailable()) {
            return $track;
        }

        return null;
    }

    private function storyMusicSelectionPayload(StoryMusicTrack $track): array
    {
        return [
            'track_id' => $track->id,
            'title' => $track->title,
            'artist' => $track->artist,
            'duration_seconds' => $track->duration_seconds,
            'collection' => $track->collection,
            'source' => $track->source,
            'license_type' => $track->license_type,
            'selected_at' => now()->toIso8601String(),
        ];
    }

    public function toggleLike(Request $request, ReactionService $reactionService)
    {
        $request->merge([
            'unified_id' => StoryFrame::PRIVATE_LIKE_UNIFIED_ID,
        ]);

        return $this->toggleReaction($request, $reactionService);
    }

    public function toggleReaction(Request $request, ReactionService $reactionService)
    {
        $storyFrameId = $request->integer('frame_id');
        $reactionUnifiedId = strtolower((string) $request->string('unified_id', StoryFrame::PRIVATE_LIKE_UNIFIED_ID));

        if(is_positive($storyFrameId)) {
            $frameData = $this->findVisibleStoryFrame($storyFrameId, [
                'story.user.pushNotificationSettings',
                'media',
                'reactions',
            ]);

            if($frameData) {
                if($frameData->story->user_id === me()->id) {
                    return $this->responseError([
                        'message' => __('api/story.cannot_react_own_story'),
                        'errors' => [
                            'frame_id' => [
                                __('api/story.cannot_react_own_story'),
                            ],
                        ],
                    ], 403);
                }

                $this->ensureStoryFrameViewed($frameData);

                try {
                    $hasReacted = $reactionService
                        ->setReactable($frameData)
                        ->setUserId(me()->id)
                        ->setUnifiable($reactionUnifiedId)
                        ->handleReaction();
                }
                catch (InvalidArgumentException $exception) {
                    return $this->responseError([
                        'message' => __('api/story.invalid_reaction'),
                        'errors' => [
                            'unified_id' => [
                                __('api/story.invalid_reaction'),
                            ],
                        ],
                    ], 422);
                }

                $frameData->load('reactions');
                CreatorDashboardUpdatedEvent::dispatchSafely((int) $frameData->story->user_id);

                if($hasReacted) {
                    $frameData->story->user?->notify(new StoryLikedNotification($frameData, $reactionUnifiedId));
                }

                return $this->responseSuccess([
                    'data' => $this->buildStoryFrameReactionPayload($frameData),
                ]);
            }
        }

        return $this->responseResourceNotFoundError('StoryFrame', $storyFrameId);
    }

    public function deleteStory(Request $request)
    {
        $storyFrameId = $request->integer('frame_id');

        if(is_positive($storyFrameId)) {
            $frameData = StoryFrame::where('id', $storyFrameId)->with('story')->first();

            try {
                if(empty($frameData)) {
                    return $this->responseResourceNotFoundError('StoryFrame', $storyFrameId);
                }

                $this->authorize('delete', $frameData);

                $storyId = $frameData->story_id;
                $creatorId = (int) $frameData->story->user_id;

                (new DeleteStoryFrameAction($frameData))->execute();
                StoryRailChangedEvent::dispatchSafely();
                CreatorDashboardUpdatedEvent::dispatchSafely($creatorId);

                $updatedStory = $this->visibleStoriesQuery()->where('id', $storyId)->with($this->storyFeedRelations())->first();

                return $this->responseSuccess([
                    'data' => $updatedStory ? FeedResource::make($updatedStory) : null
                ]);
            } catch (Throwable $th) {
                return $this->responseResourceNotFoundError('StoryFrame', $storyFrameId);
            }
        }

        return $this->responseResourceNotFoundError('StoryFrame', $storyFrameId);
    }

    public function getStoryViews(Request $request, $frameId)
    {
        if(is_positive($frameId)) {
            $frameData = $this->findVisibleStoryFrame($frameId, [
                'story',
                'reactions',
            ]);

            if($frameData) {
                if(! me()->isRoot() && ($frameData->story?->user_id !== me()->id)) {
                    return $this->responseError([
                        'message' => __('errors.unauthorized'),
                    ], 403);
                }

                $viewerReactionMap = $this->getStoryFrameViewerReactionMap($frameData);
                $frameViews = $frameData->views()->withUser()->get()->map(function($viewItem) use ($viewerReactionMap) {
                    $reactionItem = $viewerReactionMap->get((int) $viewItem->user_id);
                    $reactionUnifiedId = $reactionItem?->unified_id;

                    $viewItem->setAttribute('has_liked_story', $reactionUnifiedId === StoryFrame::PRIVATE_LIKE_UNIFIED_ID);
                    $viewItem->setAttribute('has_reacted_story', ! empty($reactionUnifiedId));
                    $viewItem->setAttribute('story_reaction_unified_id', $reactionUnifiedId);
                    $viewItem->setAttribute('story_reaction_image_url', $reactionUnifiedId ? reaction_image_url($reactionUnifiedId) : null);

                    return $viewItem;
                })->sortByDesc(function($viewItem) {
                    return (int) $viewItem->getAttribute('has_reacted_story');
                })->values();

                return $this->responseSuccess([
                   'data' => ViewCollection::make($frameViews),
                   'meta' => [
                        'likes_count' => $this->getStoryFrameLikesCount($frameData),
                        'reactions_count' => $this->getStoryFrameReactionsCount($frameData),
                        'reactions_summary' => $this->getStoryFrameReactionsSummary($frameData),
                        'views_count' => [
                            'raw' => $frameData->views_count,
                            'formatted' => $frameData->views_count,
                        ],
                   ],
                ]);
            }
        }

        return $this->responseResourceNotFoundError('StoryFrame', $frameId);
    }

    private function visibleStoriesQuery()
    {
        return Story::query()->where(function($query) {
            $query->whereHas('frames', function($hasQuery) {
                $hasQuery->relevantStories()->visibleTo(me());
            })->orWhere(function($ownerQuery) {
                $ownerQuery->where('user_id', me()->id)->whereHas('frames', function($hasQuery) {
                    $this->applyVisibleProcessingFrameQuery($hasQuery);
                });
            });
        })->whereNotIn('user_id', function($query) {
            $query->select('blocked_id')->from(Table::BLOCKS)->where('blocker_id', me()->id);
        })->whereNotIn('user_id', function($query) {
            $query->select('blocker_id')->from(Table::BLOCKS)->where('blocked_id', me()->id);
        });
    }

    private function storyViewerRelations(): array
    {
        return [
            // avatar_disk is required by User::avatar_url. Without it a
            // custom avatar stored outside the default disk is resolved to
            // the wrong URL in the story viewer header.
            'user:id,avatar,avatar_disk,first_name,last_name,username,verified',
            'frames' => function($withQuery) {
                $this->applyVisibleStoryFrameQuery($withQuery);
            },
            'frames.views' => fn ($query) => $query->where('user_id', me()->id),
            'frames.reactions',
            'frames.media'
        ];
    }

    private function storyFeedRelations(): array
    {
        return [
            // Keep the feed avatar URL on the same storage disk as the
            // profile/avatar settings used by the user resource.
            'user:id,avatar,avatar_disk,first_name,last_name',
            'frames' => function($withQuery) {
                $this->applyVisibleStoryFrameQuery($withQuery);
            },
            'frames.views' => fn ($query) => $query->where('user_id', me()->id),
            'frames.media'
        ];
    }

    private function findVisibleStoryFrame(int $frameId, array $relations = [])
    {
        return StoryFrame::query()->relevantStories()->where('id', $frameId)->whereHas('story', function($storyQuery) {
            $storyQuery->whereIn('id', $this->visibleStoriesQuery()->select('id'));
        })->with($relations)->first();
    }

    private function ensureStoryFrameViewed(StoryFrame $frameData): bool
    {
        $recorded = \Illuminate\Support\Facades\DB::transaction(function () use ($frameData): bool {
            StoryFrame::query()->whereKey($frameData->id)->lockForUpdate()->firstOrFail();
            if ($frameData->views()->where('user_id', me()->id)->exists()) return false;

            $frameData->views()->create(['user_id' => me()->id, 'viewed_at' => now()]);
            $frameData->increment('views_count');

            $creatorId = $frameData->story()->value('user_id');
            if ($creatorId) {
                \Illuminate\Support\Facades\DB::table('creator_story_views')->insertOrIgnore([
                    'creator_id' => $creatorId,
                    'viewer_id' => me()->id,
                    'frame_id' => $frameData->id,
                    'viewed_at' => now(),
                ]);
            }

            return true;
        }, 3);
        if (! $recorded) return false;

        try {
            $media = $frameData->media()->first();
            if ($media && data_get($media->metadata, 'stream.state') === 'ready') {
                // Story views are unique per viewer, so use the full frame
                // duration as a conservative delivery estimate.
                app(CloudflareStreamService::class)->recordDeliveredSeconds(
                    (float) ($frameData->duration_seconds ?: data_get($media->metadata, 'duration_seconds', 0))
                );
            }
        } catch (Throwable $error) {
            report($error);
        }

        return true;
    }

    private function getStoryFrameLikesCount(StoryFrame $frameData): array
    {
        $likesCount = $this->getStoryFrameReactionsCollection($frameData)
            ->firstWhere('unified_id', StoryFrame::PRIVATE_LIKE_UNIFIED_ID)?->reactions_count ?? 0;

        return [
            'raw' => $likesCount,
            'formatted' => $likesCount,
        ];
    }

    private function getStoryFrameReactionsCount(StoryFrame $frameData): array
    {
        $reactionsCount = (int) $this->getStoryFrameReactionsCollection($frameData)->sum('reactions_count');

        return [
            'raw' => $reactionsCount,
            'formatted' => $reactionsCount,
        ];
    }

    private function getStoryFrameReactionsSummary(StoryFrame $frameData): array
    {
        return $this->getStoryFrameReactionsCollection($frameData)->sortByDesc('reactions_count')->values()->map(function($reactionItem) {
            return [
                'unified_id' => $reactionItem->unified_id,
                'image_url' => reaction_image_url($reactionItem->unified_id),
                'total' => (int) $reactionItem->reactions_count,
                'has_reacted' => collect($reactionItem->users ?? [])->contains(me()->id),
            ];
        })->toArray();
    }

    private function getStoryFrameViewerReactionMap(StoryFrame $frameData): Collection
    {
        return $this->getStoryFrameReactionsCollection($frameData)->reduce(function(Collection $carry, $reactionItem) {
            collect($reactionItem->users ?? [])->each(function($userId) use ($carry, $reactionItem) {
                $carry->put((int) $userId, $reactionItem);
            });

            return $carry;
        }, collect());
    }

    private function getStoryFrameReactionForUser(StoryFrame $frameData, int $userId)
    {
        return $this->getStoryFrameReactionsCollection($frameData)->first(function($reactionItem) use ($userId) {
            return collect($reactionItem->users ?? [])->contains($userId);
        });
    }

    private function getStoryFrameReactionsCollection(StoryFrame $frameData): Collection
    {
        if($frameData->relationLoaded('reactions')) {
            return $frameData->reactions;
        }

        return $frameData->reactions()->get();
    }

    private function buildStoryFrameReactionPayload(StoryFrame $frameData): array
    {
        return [
            'frame_id' => $frameData->id,
            'likes_count' => $this->getStoryFrameLikesCount($frameData),
            'reactions_count' => $this->getStoryFrameReactionsCount($frameData),
            'reactions_summary' => $this->getStoryFrameReactionsSummary($frameData),
            'activity' => [
                ...$this->getStoryFrameActivity($frameData),
                'is_seen' => true,
            ],
        ];
    }

    private function getStoryFrameActivity(StoryFrame $frameData): array
    {
        $reactionItem = $this->getStoryFrameReactionForUser($frameData, me()->id);
        $reactionUnifiedId = $reactionItem?->unified_id;

        return [
            'has_liked' => $reactionUnifiedId === StoryFrame::PRIVATE_LIKE_UNIFIED_ID,
            'has_reacted' => ! empty($reactionUnifiedId),
            'reaction_unified_id' => $reactionUnifiedId,
            'reaction_image_url' => $reactionUnifiedId ? reaction_image_url($reactionUnifiedId) : null,
        ];
    }

    private function applyVisibleStoryFrameQuery($query): void
    {
        $query->visibleTo(me());
        $query->whereNotNull('expires_at')->where('expires_at', '>', now())->where(function($frameQuery) {
            $frameQuery->where('status', StoryStatus::ACTIVE)->orWhere(function($processingQuery) {
                $processingQuery->where('status', StoryStatus::PROCESSING)->whereHas('story', function($storyQuery) {
                    $storyQuery->where('user_id', me()->id);
                })->whereHas('media', function($mediaQuery) {
                    $this->applyProcessableStoryMediaQuery($mediaQuery);
                });
            });
        });
    }

    private function applyVisibleProcessingFrameQuery($query): void
    {
        $query->where('expires_at', '>', now())
            ->where('status', StoryStatus::PROCESSING)
            ->whereHas('media', function($mediaQuery) {
                $this->applyProcessableStoryMediaQuery($mediaQuery);
            });
    }

    private function applyProcessableStoryMediaQuery($query): void
    {
        $query->where('status', '!=', MediaStatus::FAILED)
            ->where(function($metadataQuery) {
                $metadataQuery->whereNull('metadata->processing_state')
                    ->orWhere('metadata->processing_state', '!=', 'failed');
            });
    }
}
