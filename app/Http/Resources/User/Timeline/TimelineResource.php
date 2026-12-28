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

namespace App\Http\Resources\User\Timeline;

use App\Support\Num;
use Illuminate\Http\Request;
use App\Http\Resources\User\Media\MediaResource;
use Illuminate\Http\Resources\Json\JsonResource;
use App\Http\Resources\User\Timeline\PollResource;
use App\Http\Resources\User\Timeline\QuoteResource;
use App\Http\Resources\User\User\UserPreviewResource;
use App\Http\Resources\User\Morph\LinkSnapshotResource;
use App\Http\Resources\User\Timeline\ReactionCollection;

class TimelineResource extends JsonResource
{
    public function toArray(Request $request):array
    {
        $viewerId = auth_check() ? me()->id : null;
        $isOwner = $viewerId !== null && $viewerId === $this->user_id;

        $apiData = [
            'id' => $this->id,
            'engagement_version' => (int) $this->engagement_version,
            // JSON consumers escape text at render time. Encoding here causes
            // visible entities such as `&#039;` in the feed and profile.
            'content' => html_entity_decode((string) $this->content, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            'type' => $this->type,
            'status' => $this->status,
            'text_language' => $this->text_language,
            'hash_id' => $this->hash_id,
            'relations' => [
                'user' => UserPreviewResource::make($this->user),
                'reactions' => ReactionCollection::forPost($this->resource),
                'comments' => $this->getPreviewComments()
            ],
            'views_count' => [
                'raw' => $this->views_count,
                'formatted' => Num::abbreviate($this->views_count)
            ],
            'comments_count' => [
                'raw' => (int) $this->comments_count,
                'formatted' => Num::abbreviate($this->comments_count)
            ],
            'bookmarks_count' => [
                'raw' => $this->bookmarks_count,
                'formatted' => Num::abbreviate($this->bookmarks_count)
            ],
            'shares_count' => [
                'raw' => $this->shares_count,
                'formatted' => Num::abbreviate($this->shares_count)
            ],
            'date' => [
                'iso' => $this->created_at->getIso(),
                'time_ago' => $this->created_at->getTimeAgo(),
                'timestamp' => $this->created_at->getTimestamp()
            ],
            'meta' => [
                'post_engagement' => config('post_engagement'),
                'permissions' => [
                    'can_like' => true,
                    'can_comment' => true,
                    'can_edit' => auth_check() ? me()->can('update', $this->resource) : false,
                    'can_delete' => auth_check() ? me()->can('delete', $this->resource) : false,
                    'can_report' => auth_check() ? empty($isOwner) : false
                ],
                'activity' => [
                    'bookmarked' => $viewerId ? $this->isBookmarkedBy($viewerId) : false
                ],
                'is_translatable' => $this->isContentTranslatable(),
                'is_quoting' => $this->is_quoting,
                'is_sensitive' => $this->is_sensitive,
                'startup_cacheable' => !$this->is_sensitive && !$this->is_quoting
                    && $this->status === \App\Enums\Post\PostStatus::ACTIVE
                    && in_array($this->type->value, ['text', 'image', 'video'], true),
                'is_edited' => $this->edited,
                'is_ai_generated' => $this->is_ai_generated
            ],
        ];

        if(! is_null($this->ranking_score)) {
            $apiData['meta']['ranking'] = [
                'version' => $this->ranking_version ?: 'candidate_ranking_v1',
                'candidate_source' => $this->candidate_source ?: null,
                'reasons' => array_values(array_filter($this->ranking_reasons ?: [])),
            ];

            if($this->shouldExposeDebugRanking($request)) {
                $apiData['meta']['ranking']['score'] = (float) $this->ranking_score;
                $apiData['meta']['ranking']['signals'] = $this->ranking_signals ?: [];
            }
        }

        if($this->type->isMedia()) {
            $apiData['relations']['media'] = $this->media->map(function($item) {
                return MediaResource::make($item);
            });
        }

        else if($this->type->isPoll()) {
            $apiData['relations']['poll'] = PollResource::make($this->poll);
        }

        if($this->quotedPost) {
            $apiData['relations']['quoted_post'] = QuoteResource::make($this->quotedPost);
        }

        if($this->linkSnapshot) {
            $apiData['relations']['link_snapshot'] = LinkSnapshotResource::make($this->linkSnapshot);
        }
        
        return $apiData;
    }

    private function getPreviewComments(): array
    {
        if (! $this->resource->relationLoaded('comments')) {
            return [];
        }

        return $this->comments->unique('user.id')->map(function($item) {
            return [
                'id' => $item->id,
                'user' => [
                    'avatar_url' => $item->user->avatar_url
                ]
            ];  
        })->toArray();
    }

    private function shouldExposeDebugRanking(Request $request): bool
    {
        return app()->environment(['local', 'testing'])
            || $request->boolean('debug_ranking')
            || $request->header('X-Zulors-Debug-Ranking') === '1';
    }
}
