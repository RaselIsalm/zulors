<?php

namespace App\Services\Creator;

use App\Events\User\Creator\CreatorDashboardUpdatedEvent;
use App\Models\CreatorMonetizationApplication;
use App\Models\CreatorPayoutAccount;
use App\Models\CreatorQualifiedView;
use App\Models\Post;
use App\Models\StoryFrame;
use App\Models\User;
use App\Enums\Story\StoryStatus;
use App\Settings\CreatorMonetizationSettings;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CreatorMonetizationService
{
    public function settings(): CreatorMonetizationSettings
    {
        return app(CreatorMonetizationSettings::class);
    }

    public function eligibility(User $user): array
    {
        $settings = $this->settings();
        $application = CreatorMonetizationApplication::query()->where('user_id', $user->id)->first();
        $payoutAccount = CreatorPayoutAccount::query()->where('creator_id', $user->id)->first();
        $followers = (int) $user->followers_count;
        $walletCurrency = strtoupper((string) $user->wallet?->currency);

        return [
            'enabled' => $settings->enabled,
            'minimum_followers' => $settings->minimum_followers,
            'followers' => $followers,
            'wallet_currency' => $walletCurrency ?: null,
            'budget_currency' => strtoupper($settings->currency),
            'earning_eligible' => $settings->enabled && $application?->status === 'approved'
                && $walletCurrency === strtoupper($settings->currency)
                && $payoutAccount?->status === 'verified' && $payoutAccount?->verified_at !== null,
            'payout_methods' => array_values(array_filter(array_map('strval', (array) config('wallet.cashout.methods', [])))),
            'payout_account' => $payoutAccount ? [
                'status' => $payoutAccount->status,
                'payment_method' => $payoutAccount->payment_method,
                'review_reason' => $payoutAccount->review_reason,
                'submitted_at' => $payoutAccount->submitted_at?->toIso8601String(),
                'reviewed_at' => $payoutAccount->reviewed_at?->toIso8601String(),
                'verified_at' => $payoutAccount->verified_at?->toIso8601String(),
            ] : null,
            'can_apply' => $settings->enabled && $followers >= $settings->minimum_followers
                && (! $application || in_array($application->status, ['rejected', 'cancelled'], true)),
            'application' => $application ? [
                'status' => $application->status,
                'reason' => $application->review_reason,
                'applied_at' => $application->applied_at?->toIso8601String(),
                'approved_at' => $application->approved_at?->toIso8601String(),
            ] : null,
        ];
    }

    public function recordQualifiedPostView(User|int|null $viewer, Post $post, array $metadata, string $legacyEventType, CarbonInterface $occurredAt): bool
    {
        $settings = $this->settings();
        if (! $settings->enabled || ! $this->walletMatchesCurrency((int) $post->user_id, $settings->currency)) {
            $this->recordRejection((int) $post->user_id, $viewer instanceof User ? $viewer->id : (int) $viewer, 'post', $post->id,
                $settings->enabled ? 'wallet_currency_mismatch' : 'program_disabled', $metadata, $occurredAt);
            return false;
        }
        $viewerId = $viewer instanceof User ? $viewer->id : (int) $viewer;
        if (! $viewerId || $viewerId === (int) $post->user_id || User::activeTestAccounts()->whereKey($viewerId)->exists()
            || ! in_array($post->type->value, ['image', 'video'], true)) {
            $this->recordRejection((int) $post->user_id, $viewerId ?: null, 'post', $post->id,
                ! $viewerId ? 'missing_viewer' : ($viewerId === (int) $post->user_id ? 'self_view' : 'unsupported_or_test_view'), $metadata, $occurredAt);
            return false;
        }

        $application = CreatorMonetizationApplication::query()
            ->where('user_id', $post->user_id)
            ->where('status', 'approved')
            ->where('approved_at', '<=', $occurredAt)
            ->first();
        if (! $application) {
            $this->recordRejection((int) $post->user_id, $viewerId, 'post', $post->id, 'creator_not_approved', $metadata, $occurredAt);
            return false;
        }
        if (! $this->hasVerifiedPayoutAccountAt((int) $post->user_id, $occurredAt)) {
            $this->recordRejection((int) $post->user_id, $viewerId, 'post', $post->id, 'payout_account_not_verified', $metadata, $occurredAt);
            return false;
        }

        $watchSeconds = (float) ($metadata['watch_time_seconds'] ?? 0);
        $visibleMs = (int) ($metadata['visible_ms'] ?? 0);
        $durationSeconds = (float) ($metadata['duration_seconds'] ?? 0);
        $qualified = $post->type->value === 'image'
            ? ($legacyEventType === 'post_dwell' && $visibleMs >= 3000)
            : ($watchSeconds >= 5 || ($legacyEventType === 'video_complete' && $durationSeconds > 0
                && $durationSeconds <= 5 && $watchSeconds >= $durationSeconds));
        if (! $qualified) {
            $this->recordRejection((int) $post->user_id, $viewerId, 'post', $post->id,
                $post->type->value === 'image' ? 'below_image_threshold' : 'below_video_threshold', $metadata, $occurredAt);
            return false;
        }

        if ($post->type->value === 'video') {
            $startedAt = $metadata['server_playback_started_at'] ?? null;
            if (! $startedAt) {
                $this->recordRejection((int) $post->user_id, $viewerId, 'post', $post->id, 'missing_server_playback', $metadata, $occurredAt);
                return false;
            }
            try {
                $startedAt = Carbon::parse($startedAt);
            } catch (\Throwable) {
                $this->recordRejection((int) $post->user_id, $viewerId, 'post', $post->id, 'invalid_server_playback', $metadata, $occurredAt);
                return false;
            }
            $requiredMs = $durationSeconds > 0 && $durationSeconds <= 5 && $legacyEventType === 'video_complete'
                ? (int) round($durationSeconds * 1000) : 5000;
            if ($startedAt->gt($occurredAt) || $startedAt->diffInMilliseconds($occurredAt) < $requiredMs) {
                $this->recordRejection((int) $post->user_id, $viewerId, 'post', $post->id, 'insufficient_server_watch', $metadata, $occurredAt);
                return false;
            }
        }

        return DB::transaction(function () use ($post, $viewerId, $metadata, $occurredAt, $settings): bool {
            Post::query()->whereKey($post->id)->lockForUpdate()->first();
            $recentViewExists = CreatorQualifiedView::query()->where('creator_id', $post->user_id)
                ->where('viewer_id', $viewerId)->where('content_type', 'post')->where('content_id', $post->id)
                ->where('qualified_at', '>', $occurredAt->copy()->subDay())->exists();
            if ($recentViewExists) {
                $this->recordRejection((int) $post->user_id, $viewerId, 'post', $post->id, 'duplicate_within_24_hours', $metadata, $occurredAt);
                return false;
            }

            $this->ensurePeriod($settings, $occurredAt);

            return DB::table('creator_qualified_views')->insertOrIgnore([
                'creator_id' => $post->user_id,
                'viewer_id' => $viewerId,
                'content_type' => 'post',
                'content_id' => $post->id,
                'currency' => strtoupper($settings->currency),
                'view_date' => $occurredAt->toDateString(),
                'source' => mb_substr((string) ($metadata['source'] ?? 'feed'), 0, 32),
                'earning_eligible' => true,
                'qualified_at' => $occurredAt,
                'created_at' => now(),
                'updated_at' => now(),
            ]) === 1;
        }, 3);
    }

    public function recordQualifiedStoryView(User|int|null $viewer, StoryFrame $frame, int $watchTimeMs, CarbonInterface $occurredAt): bool
    {
        $settings = $this->settings();
        $durationMs = (int) round((float) $frame->duration_seconds * 1000);
        $thresholdMs = $frame->type->value === 'video' ? min(5000, $durationMs ?: 5000) : 3000;
        if (! $settings->enabled || ! $this->storyAvailableAt($frame, $occurredAt) || $watchTimeMs < $thresholdMs) {
            $this->recordRejection((int) $frame->story?->user_id, $viewer instanceof User ? $viewer->id : (int) $viewer, 'story', $frame->id,
                ! $settings->enabled ? 'program_disabled' : (! $this->storyAvailableAt($frame, $occurredAt)
                    ? 'story_not_active' : 'below_story_threshold'), ['watch_time_ms' => $watchTimeMs], $occurredAt);
            return false;
        }

        $viewerId = $viewer instanceof User ? $viewer->id : (int) $viewer;
        $creatorId = (int) $frame->story?->user_id;
        if (! $viewerId || ! $creatorId || $viewerId === $creatorId || User::activeTestAccounts()->whereKey($viewerId)->exists()
            || ! in_array($frame->type->value, ['image', 'video'], true)
            || ! $this->walletMatchesCurrency($creatorId, $settings->currency)) {
            $this->recordRejection($creatorId, $viewerId ?: null, 'story', $frame->id,
                $viewerId === $creatorId ? 'self_view' : 'wallet_currency_mismatch', ['watch_time_ms' => $watchTimeMs], $occurredAt);
            return false;
        }

        $approved = CreatorMonetizationApplication::query()->where('user_id', $creatorId)
            ->where('status', 'approved')->where('approved_at', '<=', $occurredAt)->exists();
        if (! $approved) {
            $this->recordRejection($creatorId, $viewerId, 'story', $frame->id, 'creator_not_approved', ['watch_time_ms' => $watchTimeMs], $occurredAt);
            return false;
        }
        if (! $this->hasVerifiedPayoutAccountAt($creatorId, $occurredAt)) {
            $this->recordRejection($creatorId, $viewerId, 'story', $frame->id, 'payout_account_not_verified', ['watch_time_ms' => $watchTimeMs], $occurredAt);
            return false;
        }

        return DB::transaction(function () use ($creatorId, $viewerId, $frame, $occurredAt, $settings): bool {
            StoryFrame::query()->whereKey($frame->id)->lockForUpdate()->first();
            $recentViewExists = CreatorQualifiedView::query()->where('creator_id', $creatorId)
                ->where('viewer_id', $viewerId)->where('content_type', 'story')->where('content_id', $frame->id)
                ->where('qualified_at', '>', $occurredAt->copy()->subDay())->exists();
            if ($recentViewExists) {
                $this->recordRejection($creatorId, $viewerId, 'story', $frame->id, 'duplicate_within_24_hours', [], $occurredAt);
                return false;
            }

            $this->ensurePeriod($settings, $occurredAt);

            return DB::table('creator_qualified_views')->insertOrIgnore([
                'creator_id' => $creatorId,
                'viewer_id' => $viewerId,
                'content_type' => 'story',
                'content_id' => $frame->id,
                'currency' => strtoupper($settings->currency),
                'view_date' => $occurredAt->toDateString(),
                'source' => 'story',
                'earning_eligible' => true,
                'qualified_at' => $occurredAt,
                'created_at' => now(),
                'updated_at' => now(),
            ]) === 1;
        }, 3);
    }

    public function startStoryViewSession(User $viewer, StoryFrame $frame): ?string
    {
        $creatorId = (int) $frame->story?->user_id;
        if (! $this->settings()->enabled || ! $this->storyAvailableAt($frame, now()) || $creatorId === $viewer->id
            || ! in_array($frame->type->value, ['image', 'video'], true)
            || User::activeTestAccounts()->whereKey($viewer->id)->exists()
            || ! $this->walletMatchesCurrency($creatorId, $this->settings()->currency)
            || ! CreatorMonetizationApplication::query()->where('user_id', $creatorId)->where('status', 'approved')->exists()
            || ! $this->hasVerifiedPayoutAccountAt($creatorId, now())) {
            return null;
        }

        $token = (string) Str::uuid();
        DB::table('creator_story_view_sessions')->insert([
            'id' => $token,
            'viewer_id' => $viewer->id,
            'frame_id' => $frame->id,
            'started_at' => now(),
        ]);

        return $token;
    }

    public function completeStoryViewSession(User $viewer, StoryFrame $frame, string $token): bool
    {
        return DB::transaction(function () use ($viewer, $frame, $token): bool {
            $session = DB::table('creator_story_view_sessions')->where('id', $token)
                ->where('viewer_id', $viewer->id)->where('frame_id', $frame->id)
                ->lockForUpdate()->first();
            if (! $session || $session->completed_at) return false;

            $startedAt = Carbon::parse($session->started_at);
            $elapsedMs = $startedAt->diffInMilliseconds(now());
            if ($elapsedMs > 30 * 60 * 1000) {
                DB::table('creator_story_view_sessions')->where('id', $token)->update(['completed_at' => now()]);
                return false;
            }

            $qualified = $this->recordQualifiedStoryView($viewer, $frame, $elapsedMs, now());
            DB::table('creator_story_view_sessions')->where('id', $token)->update(['completed_at' => now()]);

            return $qualified;
        }, 3);
    }

    public function settlePreviousMonth(): int
    {
        $periodIds = DB::table('creator_monetization_periods')
            ->where('period_start', '<', now()->startOfMonth()->toDateString())
            ->whereNull('settled_at')->orderBy('id')->pluck('id');
        $credited = 0;

        foreach ($periodIds as $periodId) {
            $credited += $this->settlePeriod((int) $periodId);
        }

        return $credited;
    }

    public function estimatedRateCents(User $creator): float
    {
        $currency = strtoupper((string) $creator->wallet?->currency);
        $start = now()->startOfMonth();
        $period = DB::table('creator_monetization_periods')
            ->where('period_start', $start->toDateString())
            ->where('currency', $currency)->first();
        if (! $period || $period->settled_at) return 0;

        $totalViews = $this->monetizableViewsQuery()->where('currency', $currency)
            ->where('qualified_at', '>=', $start)->where('qualified_at', '<', $start->copy()->addMonth())->count();

        return $totalViews > 0 ? (int) $period->budget_cents / $totalViews : 0;
    }

    public function budgetPeriod(): array
    {
        $start = now()->startOfMonth();
        $currency = strtoupper((string) $this->settings()->currency);
        $period = DB::table('creator_monetization_periods')->where('period_start', $start->toDateString())
            ->where('currency', $currency)->first();
        $configuredBudget = max(0, (int) $this->settings()->monthly_budget_cents);
        $locked = $period !== null;

        return [
            'period_start' => $start->toDateString(),
            'settlement_date' => $start->copy()->addMonth()->toDateString(),
            'currency' => $currency,
            'budget_cents' => $locked ? (int) $period->budget_cents : $configuredBudget,
            'locked' => $locked,
            'next_month_budget_cents' => $locked ? $configuredBudget : null,
        ];
    }

    public function monetizableViewsQuery(): \Illuminate\Database\Eloquent\Builder
    {
        return CreatorQualifiedView::query()->where('earning_eligible', true);
    }

    public function hasVerifiedPayoutAccountAt(int $creatorId, CarbonInterface $occurredAt): bool
    {
        return CreatorPayoutAccount::query()->where('creator_id', $creatorId)
            ->where('status', 'verified')->whereNotNull('verified_at')->where('verified_at', '<=', $occurredAt)
            ->exists();
    }

    private function settlePeriod(int $periodId): int
    {
        return DB::transaction(function () use ($periodId): int {
            $period = DB::table('creator_monetization_periods')->where('id', $periodId)
                ->lockForUpdate()->first();
            if (! $period || $period->settled_at) {
                return 0;
            }

            $start = Carbon::parse($period->period_start)->startOfMonth();
            $end = $start->copy()->addMonth();
            $creatorViews = $this->monetizableViewsQuery()
                ->where('currency', strtoupper($period->currency))
                ->where('qualified_at', '>=', $start)
                ->where('qualified_at', '<', $end)
                ->selectRaw('creator_id, COUNT(*) as view_count')
                ->groupBy('creator_id')
                ->pluck('view_count', 'creator_id')
                ->map(fn ($count): int => (int) $count);

            $totalViews = (int) $creatorViews->sum();
            if ($totalViews === 0 || (int) $period->budget_cents === 0) {
                DB::table('creator_monetization_periods')->where('id', $period->id)->update([
                    'qualified_views' => $totalViews,
                    'settled_at' => now(),
                    'updated_at' => now(),
                ]);
                return 0;
            }

            $allocations = $creatorViews->map(function (int $views, int $creatorId) use ($period, $totalViews): array {
                $weightedCents = (int) $period->budget_cents * $views;
                return [
                    'creator_id' => $creatorId,
                    'views' => $views,
                    'amount_cents' => intdiv($weightedCents, $totalViews),
                    'remainder' => $weightedCents % $totalViews,
                ];
            })->values();
            $leftover = (int) $period->budget_cents - (int) $allocations->sum('amount_cents');
            $remainderOrder = $allocations->sort(fn (array $a, array $b): int =>
                $b['remainder'] <=> $a['remainder'] ?: $a['creator_id'] <=> $b['creator_id'])
                ->pluck('creator_id')->values();
            $allocationsByCreator = $allocations->keyBy('creator_id');
            for ($index = 0; $index < $leftover; $index++) {
                $creatorId = $remainderOrder[$index] ?? null;
                if ($creatorId === null) break;
                $allocation = $allocationsByCreator->get($creatorId);
                if (! $allocation) continue;
                $allocation['amount_cents']++;
                $allocationsByCreator->put($creatorId, $allocation);
            }

            $credited = 0;
            foreach ($allocationsByCreator as $allocation) {
                if ($allocation['amount_cents'] < 1) continue;
                DB::table('creator_monetization_earnings')->insertOrIgnore([
                    'period_id' => $period->id,
                    'creator_id' => $allocation['creator_id'],
                    'qualified_views' => $allocation['views'],
                    'amount_cents' => $allocation['amount_cents'],
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $this->creditPeriodEarnings((int) $period->id, strtoupper($period->currency), $credited);
            DB::table('creator_monetization_periods')->where('id', $period->id)->update([
                'qualified_views' => $totalViews,
                'settled_at' => now(),
                'updated_at' => now(),
            ]);

            return $credited;
        }, 3);
    }

    private function creditPeriodEarnings(int $periodId, string $currency, int &$credited): void
    {
        $earnings = DB::table('creator_monetization_earnings')
            ->where('period_id', $periodId)
            ->whereNull('credited_at')
            ->orderBy('creator_id')
            ->get();

        foreach ($earnings as $earning) {
            app(\App\Services\Wallet\WalletPostingService::class)->post(
                User::query()->findOrFail($earning->creator_id),
                (int) $earning->amount_cents,
                \App\Enums\Wallet\TransactionDirection::INCOMING,
                \App\Enums\Wallet\TransactionType::ADJUSTMENT,
                [
                    'source' => ['name' => 'Creator Earnings'],
                    'creator_earning_id' => $earning->id,
                    'period_start' => DB::table('creator_monetization_periods')->where('id', $periodId)->value('period_start'),
                ],
                'creator-earning:'.$earning->id,
                $currency,
            );
            DB::table('creator_monetization_earnings')->where('id', $earning->id)->update([
                'credited_at' => now(),
                'updated_at' => now(),
            ]);
            $creatorId = (int) $earning->creator_id;
            DB::afterCommit(fn () => CreatorDashboardUpdatedEvent::dispatchSafely($creatorId));
            $credited++;
        }
    }

    private function ensurePeriod(CreatorMonetizationSettings $settings, CarbonInterface $occurredAt): void
    {
        DB::table('creator_monetization_periods')->insertOrIgnore([
            'period_start' => $occurredAt->copy()->startOfMonth()->toDateString(),
            'currency' => strtoupper($settings->currency),
            'budget_cents' => max(0, $settings->monthly_budget_cents),
            'qualified_views' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function walletMatchesCurrency(int $creatorId, string $currency): bool
    {
        return DB::table('wallets')->where('user_id', $creatorId)
            ->where('currency', strtoupper($currency))->exists();
    }

    private function storyAvailableAt(StoryFrame $frame, CarbonInterface $occurredAt): bool
    {
        $status = $frame->status instanceof StoryStatus ? $frame->status->value : (string) $frame->status;
        if ($status !== StoryStatus::ACTIVE->value || ! $frame->expires_at) return false;

        return Carbon::parse($frame->created_at)->lte($occurredAt)
            && Carbon::parse($frame->expires_at)->gt($occurredAt);
    }

    public function rejectionSummary(User $creator, ?CarbonInterface $start = null): array
    {
        return DB::table('creator_view_rejections')->where('creator_id', $creator->id)
            ->when($start, fn ($query) => $query->where('occurred_at', '>=', $start))
            ->selectRaw('reason_code, COUNT(*) as total')->groupBy('reason_code')->orderByDesc('total')
            ->pluck('total', 'reason_code')->map(fn ($count): int => (int) $count)->all();
    }

    private function recordRejection(int $creatorId, ?int $viewerId, string $contentType, int $contentId, string $reason, array $metadata, CarbonInterface $occurredAt): void
    {
        if ($creatorId < 1) return;
        DB::table('creator_view_rejections')->insert([
            'creator_id' => $creatorId,
            'viewer_id' => $viewerId ?: null,
            'content_type' => $contentType,
            'content_id' => $contentId,
            'reason_code' => $reason,
            'source' => mb_substr((string) ($metadata['source'] ?? 'feed'), 0, 32),
            'metadata' => json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'occurred_at' => $occurredAt,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        if ($viewerId && in_array($reason, ['duplicate_within_24_hours', 'missing_server_playback', 'insufficient_server_watch', 'unsupported_or_test_view'], true)) {
            $flag = DB::table('creator_traffic_flags')->where('creator_id', $creatorId)->where('viewer_id', $viewerId)
                ->where('reason_code', $reason)->where('status', 'open')->first();
            if ($flag) {
                DB::table('creator_traffic_flags')->where('id', $flag->id)->update([
                    'event_count' => ((int) $flag->event_count) + 1, 'updated_at' => now(),
                ]);
            } else {
                DB::table('creator_traffic_flags')->insert([
                    'creator_id' => $creatorId, 'viewer_id' => $viewerId, 'reason_code' => $reason,
                    'event_count' => 1, 'status' => 'open', 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }
}
