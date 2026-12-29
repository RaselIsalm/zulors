<?php

namespace App\Services\Ad;

use App\Enums\Post\PostStatus;
use App\Models\Post;
use App\Models\User;
use App\Models\UserAdPreference;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

final class AdRelevanceSignals
{
    private const WEIGHTS = ['view' => 1, 'reaction' => 4, 'comment' => 5, 'bookmark' => 8, 'share' => 8, 'hide' => -12];

    public static function collecting(): bool
    {
        return (app()->environment('staging', 'testing') || config('campaign_delivery.enabled') || app(\App\Services\Timeline\FeedPolicy::class)->enabled(auth()->user()))
            && config('ads.campaign_relevance_signals');
    }

    public function enabled(?User $user): bool
    {
        return $user && !$user->is_feed_test_account && self::collecting()
            && config('ads.personalization.enabled')
            && $user->adPreference?->personalized_ads
            && $user->adPreference->consented_at !== null
            && (app(UserAdInterestService::class)->age($user) ?? 0) >= 18;
    }

    public function search(User $user, string $query): void
    {
        $query = trim($query);
        if (! $this->enabled($user) || mb_strlen($query) < 3 || mb_strlen($query) > 160
            || preg_match('/@|\p{N}{5,}/u', $query)) {
            return;
        }
        $topics = self::topics($query);
        if ($topics && ! $this->matchesAccountName($query)) {
            $this->record($user, $topics, 'search', 0, 8, now());
        }
    }

    private function matchesAccountName(string $query): bool
    {
        return User::query()->whereRaw('LOWER(username) = ?', [mb_strtolower($query)])
            ->orWhere(fn ($builder) => $builder->whereRaw("LOWER(CONCAT(first_name, ' ', last_name)) = ?", [mb_strtolower($query)]))
            ->exists();
    }

    public function postDwell(?int $actorId, Post $post, array $metadata, CarbonInterface $at): void
    {
        if ($actorId && (float) ($metadata['visible_ms'] ?? 0) >= 2000
            && (float) ($metadata['viewport_ratio'] ?? 0) >= 0.5) {
            $this->post($actorId, $post, 'view', at: $at);
        }
    }

    public function post(User|int $actor, Post $post, string $action, bool $undo = false, bool $meaningfulWatch = false, ?CarbonInterface $at = null): void
    {
        if (! self::collecting() || ! isset(self::WEIGHTS[$action])) return;
        $user = $actor instanceof User ? $actor : User::find($actor);
        if (! $user || $user->is_feed_test_account || ! $this->enabled($user)) return;

        $at ??= now();
        if ($undo) {
            $this->withConsentLock($user, $at, fn () => DB::table('ad_relevance_signals')
                ->where('user_id', $user->id)->where('post_id', $post->id)->where('action', $action)
                ->where('occurred_at', '<=', $at)->delete());
            return;
        }
        if ((int) $post->user_id === (int) $user->id || $post->status !== PostStatus::ACTIVE || $post->is_sensitive) return;

        $text = (string) $post->title.' '.mb_substr((string) $post->content, 0, 600);
        if (app(AdTopicPolicy::class)->containsSensitiveTerms($text)) return;
        $topics = array_values(array_unique([...self::topics($text), ...self::topics($post->topics()->pluck('topic')->implode(' '))]));
        $this->record($user, array_slice($topics, 0, 3), $action, $post->id,
            $meaningfulWatch && $action === 'view' ? 2 : self::WEIGHTS[$action], $at);
    }

    public static function topics(string $text): array
    {
        if (app(AdTopicPolicy::class)->containsSensitiveTerms($text)) return [];

        return array_slice(AdInterestCatalog::matchText($text), 0, 10);
    }

    /** @return array{search: array<string, float>, interest: array<string, float>} */
    public function profile(?User $user): array
    {
        $profile = ['search' => [], 'interest' => []];
        if (! $this->enabled($user)) return $profile;

        $at = now();
        // Join fresh consent so stale user models cannot use data after opt-out.
        $rows = DB::table('ad_relevance_signals as signals')
            ->join('user_ad_preferences as preference', 'preference.user_id', '=', 'signals.user_id')
            ->where('signals.user_id', $user->id)->where('preference.personalized_ads', true)
            ->whereColumn('signals.occurred_at', '>=', 'preference.consented_at')
            ->where(fn ($query) => $query->whereNull('preference.interests_reset_at')
                ->orWhereColumn('signals.occurred_at', '>', 'preference.interests_reset_at'))
            ->where('signals.occurred_at', '>=', $at->copy()->subDays(90))
            ->where(fn ($query) => $query->where('signals.action', '!=', 'search')
                ->orWhere('signals.occurred_at', '>=', $at->copy()->subDays(7)))
            ->get(['signals.topic', 'signals.action', 'signals.weight', 'signals.occurred_at']);

        foreach ($rows as $row) {
            $source = $row->action === 'search' ? 'search' : 'interest';
            $days = max(0, ($at->timestamp - strtotime($row->occurred_at)) / 86400);
            $profile[$source][$row->topic] = ($profile[$source][$row->topic] ?? 0)
                + $row->weight * pow(0.5, $days / ($source === 'search' ? 1 : 14));
        }

        return $profile;
    }

    private function record(User $user, array $topics, string $action, int $postId, int $weight, CarbonInterface $at): void
    {
        if (! $topics || $at->lt(now()->subDays($action === 'search' ? 7 : 90))) return;
        $this->withConsentLock($user, $at, function () use ($user, $topics, $action, $postId, $weight, $at) {
            $cutoff = $action === 'search' ? $at->copy()->subMinutes(30) : $at->copy()->subDay();
            // Keep separate contributions for each accepted time window so decay and expiry
            // apply to the original action. Views can be upgraded once within their window.
            $recent = DB::table('ad_relevance_signals')->where('user_id', $user->id)
                ->where('action', $action)->where('post_id', $postId)->whereIn('topic', $topics)
                ->where('occurred_at', '>', $cutoff)->orderByDesc('occurred_at')->get()->unique('topic')->keyBy('topic');
            if ($action === 'reaction' || $action === 'bookmark') {
                // The most recent active reaction/save replaces its older contribution.
                DB::table('ad_relevance_signals')->where('user_id', $user->id)->where('post_id', $postId)
                    ->where('action', $action)->where('occurred_at', '<=', $cutoff)->delete();
            }
            foreach ($topics as $topic) {
                if ($row = $recent->get($topic)) {
                    if ($action === 'view' && $weight > $row->weight) {
                        DB::table('ad_relevance_signals')->where('id', $row->id)->update(['weight' => $weight]);
                    }
                    continue;
                }
                DB::table('ad_relevance_signals')->insert([
                    'user_id' => $user->id, 'post_id' => $postId, 'topic' => $topic,
                    'action' => $action, 'weight' => $weight, 'occurred_at' => $at,
                ]);
            }
        });
    }

    private function withConsentLock(User $user, CarbonInterface $at, callable $callback): void
    {
        DB::transaction(function () use ($user, $at, $callback) {
            $fresh = User::query()->lockForUpdate()->find($user->id);
            if (! $fresh || ! $this->enabled($fresh)) return;
            $preference = UserAdPreference::query()->where('user_id', $user->id)->first();
            if ($at->lt($preference->consented_at)
                || ($preference->interests_reset_at && $at->lte($preference->interests_reset_at))) return;

            $callback();
        }, 3);
    }
}
