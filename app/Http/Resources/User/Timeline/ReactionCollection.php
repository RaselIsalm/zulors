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

use App\Models\Post;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\ResourceCollection;

class ReactionCollection extends ResourceCollection
{
    private ?array $testUsersByReaction = null;

    public static function forPost(Post $post): self
    {
        $resource = new self($post->reactions);
        $resource->testUsersByReaction = $post->auto_test_reaction_users ?? [];

        return $resource;
    }

    /**
     * Transform the resource collection into an array.
     *
     * @return array<int|string, mixed>
     */
    public function toArray(Request $request): array
    {
        $reactions = $this->collection->map(function($item) {
            $hasReacted = $this->checkIfReactionMade($item->users);

            $reactionData = [
                'unified_id' => $item->unified_id,
                'image_url' => reaction_image_url($item->unified_id),
                'native_symbol' => null,
                'total' => $item->reactions_count,
                'has_reacted' => $hasReacted
            ];

            return $reactionData;
        });

        if ($this->testUsersByReaction === null) {
            return $reactions->all();
        }

        $testTotals = [];
        $manualUsers = $this->testUsersByReaction === [] ? []
            : array_fill_keys($this->collection->pluck('users')->collapse()->all(), true);
        foreach ($this->testUsersByReaction as $unifiedId => $testUsers) {
            $testCount = count(array_diff_key(array_fill_keys($testUsers, true), $manualUsers));
            if ($testCount > 0) {
                $testTotals[$unifiedId] = $testCount;
            }
        }

        $reactions = $reactions->map(function (array $item) use (&$testTotals): array {
            $unifiedId = $item['unified_id'];
            $item['test_total'] = $testTotals[$unifiedId] ?? 0;
            unset($testTotals[$unifiedId]);

            return $item;
        });

        foreach ($testTotals as $unifiedId => $testCount) {
            $reactions->push([
                'unified_id' => $unifiedId,
                'image_url' => reaction_image_url($unifiedId),
                'native_symbol' => null,
                'total' => 0,
                'has_reacted' => false,
                'test_total' => $testCount,
            ]);
        }

        // Keep test-account totals included in reaction counts, but never show
        // the internal test-reaction label in post reaction UI.
        $reactions = $reactions->map(function (array $reaction): array {
            if ($reaction['test_total'] > 0) {
                $reaction['show_test_reaction_label'] = false;
            }

            return $reaction;
        });

        return $reactions->values()->all();
    }

    private function checkIfReactionMade(array $usersList): bool
    {
        if(auth_check()) {
            return in_array(me()->id, $usersList);
        }

        return false;
    }
}
