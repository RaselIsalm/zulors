<?php

namespace App\Services\Reaction;

use App\Models\{Post, Reaction};
use Illuminate\Support\Facades\DB;

/** Search index only: legacy reaction rows remain the compatible source of truth. */
class PostReactionMemberships
{
    public function rebuild(Post $post): void
    {
        // Caller holds the parent Post lock, as do all Post reaction writers.
        DB::table('post_reaction_memberships')->where('post_id', $post->id)->delete();
        foreach ($post->reactions()->lockForUpdate()->get() as $reaction) {
            $this->insert($post->id, $reaction->unified_id, $this->ids($reaction->users));
        }
        $post->forceFill(['reaction_memberships_ready_at' => now()])->saveQuietly();
    }

    public function changed(Reaction $reaction, bool $deleted = false, bool $created = false): void
    {
        if ($reaction->reactable_type !== (new Post)->getMorphClass()) return;
        $query = DB::table('post_reaction_memberships')->where('post_id', $reaction->reactable_id)->where('unified_id', $reaction->unified_id);
        $before = $created ? [] : $this->ids($reaction->getOriginal('users'));
        $after = $deleted ? [] : $this->ids($reaction->users);
        $removed = array_values(array_diff($before, $after));
        if ($removed) {
            // Historical concurrent writes could leave two legacy rows for one emoji.
            $others = Reaction::where('reactable_type', $reaction->reactable_type)
                ->where('reactable_id', $reaction->reactable_id)->where('unified_id', $reaction->unified_id)
                ->where('id', '!=', $reaction->id)->get(['users'])->pluck('users')->collapse()->all();
            $removed = array_values(array_diff($removed, $this->ids($others)));
        }
        foreach (array_chunk($removed, 500) as $ids) {
            (clone $query)->whereIn('user_id', $ids)->delete();
        }
        $this->insert($reaction->reactable_id, $reaction->unified_id, array_values(array_diff($after, $before)));
    }

    private function ids(?array $users): array
    {
        return array_values(array_unique(array_filter(array_map('intval', $users ?? []), fn ($id) => $id > 0)));
    }

    private function insert(int $postId, string $emoji, array $users): void
    {
        foreach (array_chunk($users, 250) as $chunk) {
            DB::table('post_reaction_memberships')->insertOrIgnore(array_map(fn ($id) => [
                'post_id' => $postId, 'user_id' => $id, 'unified_id' => $emoji,
            ], $chunk));
        }
    }
}
