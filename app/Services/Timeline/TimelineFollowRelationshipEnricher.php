<?php

namespace App\Services\Timeline;

use App\Enums\User\FollowStatus;
use App\Enums\User\PrivacyPermit;
use App\Models\Block;
use App\Models\Follow;
use App\Models\User;
use App\Models\UserPermitSettings;

class TimelineFollowRelationshipEnricher
{
    /**
     * Attach viewer follow state to timeline authors with a bounded number of queries.
     */
    public function enrich(array $payload, User $viewer): array
    {
        $observedAt = (int) floor(microtime(true) * 1000);
        if(empty($payload['data']) || ! is_array($payload['data'])) {
            return $payload;
        }

        $creatorIds = collect($payload['data'])
            ->map(fn($item) => data_get($item, 'relations.user.id'))
            ->filter(fn($id) => is_numeric($id) && (int) $id > 0)
            ->map(fn($id) => (int) $id)
            ->unique()
            ->values();

        if($creatorIds->isEmpty()) {
            return $payload;
        }

        $followStatuses = Follow::query()
            ->where('follower_id', $viewer->id)
            ->whereIn('following_id', $creatorIds)
            ->whereIn('status', [FollowStatus::FOLLOWING->value, FollowStatus::REQUESTED->value])
            ->pluck('status', 'following_id');

        $blockedIds = Block::query()
            ->where(function($query) use ($creatorIds, $viewer) {
                $query->where('blocker_id', $viewer->id)->whereIn('blocked_id', $creatorIds);
            })
            ->orWhere(function($query) use ($creatorIds, $viewer) {
                $query->where('blocked_id', $viewer->id)->whereIn('blocker_id', $creatorIds);
            })
            ->get(['blocker_id', 'blocked_id'])
            ->map(fn($block) => (int) ((int) $block->blocker_id === (int) $viewer->id ? $block->blocked_id : $block->blocker_id))
            ->flip();

        $permitSettings = UserPermitSettings::query()
            ->whereIn('user_id', $creatorIds)
            ->get(['user_id', 'followers'])
            ->keyBy('user_id');

        foreach($payload['data'] as &$item) {
            $creatorId = (int) data_get($item, 'relations.user.id', 0);

            if($creatorId < 1 || ! isset($item['relations']['user'])) {
                continue;
            }

            $status = $followStatuses->get($creatorId);
            $permit = $permitSettings->get($creatorId)?->followers ?? PrivacyPermit::ALL;
            $requiresApproval = $permit instanceof PrivacyPermit
                ? $permit->onlyApproved()
                : (string) $permit === PrivacyPermit::APPROVED->value;
            $userMeta = data_get($item, 'relations.user.meta', []);
            $userMeta['relationship']['follow'] = [
                'observed_at' => $observedAt,
                'following' => $status === FollowStatus::FOLLOWING->value,
                'requested' => $status === FollowStatus::REQUESTED->value,
                'can_follow' => $creatorId !== (int) $viewer->id && ! $blockedIds->has($creatorId),
                'requires_approval' => $requiresApproval,
            ];
            $item['relations']['user']['meta'] = $userMeta;
        }
        unset($item);

        return $payload;
    }
}
