<?php

namespace App\Services\Ad;

use App\Enums\Ad\AdStatus;
use App\Enums\Ad\AdApproval;
use App\Enums\Wallet\TransactionDirection;
use App\Enums\Wallet\TransactionStatus;
use App\Enums\Wallet\TransactionType;
use App\Models\Ad;
use App\Models\AdRewardAccount;
use App\Models\AdRewardTransaction;
use App\Models\Post;
use App\Models\User;
use App\Models\Wallet;
use App\Enums\Post\PostStatus;
use App\Support\Num;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use App\Services\Wallet\WalletPostingService;
use Illuminate\Support\Str;

class AdRewardService
{
    public function isEnabled(): bool
    {
        return (bool) config('wallet.ads_reward.enabled', true);
    }

    public function monthlyAmount(): float
    {
        return round((float) config('wallet.ads_reward.monthly_amount', 300), 2);
    }

    public function currentPeriod(): string
    {
        return now()->format('Y-m');
    }

    public function currentCycleKey(User $user): string
    {
        $createdAt = $user->created_at ?: now();
        $months = max(0, $createdAt->diffInMonths(now(), false));

        return $createdAt->copy()->addMonthsNoOverflow($months)->format('Y-m-d');
    }

    public function getRewardProgress(User $user): ?array
    {
        if (! $this->isEnabled()) {
            return null;
        }

        $user->loadMissing('wallet');
        $requiredPosts = 7;
        $cycleKey = $this->currentCycleKey($user);
        $cycleStart = $user->created_at->copy()->addMonthsNoOverflow(max(0, $user->created_at->diffInMonths(now(), false)));
        $accountAgeDays = max(0, $user->created_at->startOfDay()->diffInDays(now()->startOfDay()));
        $posts = Post::where('user_id', $user->id)
            ->whereIn('status', [PostStatus::ACTIVE->value, PostStatus::PUBLISHED->value])
            ->whereBetween('created_at', [$cycleStart, now()])
            ->count();
        $account = AdRewardAccount::where('user_id', $user->id)
            ->where('cycle_key', $cycleKey)
            ->first();
        $initialAgeMet = $user->created_at->lte(now()->subDays(7));
        $eligible = $this->isEligible($user) && $initialAgeMet && $posts >= $requiredPosts;
        $claimed = (bool) $account?->claimed_at;

        return [
            'cycle_key' => $cycleKey,
            'required_posts' => $requiredPosts,
            'posts_completed' => min($posts, $requiredPosts),
            'account_age_days' => min($accountAgeDays, 7),
            'account_age_required' => 7,
            'account_age_met' => $initialAgeMet,
            'email_verified' => (bool) $user->verified,
            'eligible' => $eligible,
            'claimed' => $claimed,
            'claimed_at' => $account?->claimed_at?->toIso8601String(),
            'status' => $claimed ? 'claimed' : ($eligible ? 'ready' : 'locked'),
            'reward_amount' => $this->monthlyAmount(),
        ];
    }

    public function claimCurrentReward(User $user): AdRewardAccount
    {
        return DB::transaction(function () use ($user) {
            $user = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $progress = $this->getRewardProgress($user);
            if ($progress === null) {
                throw new \RuntimeException(__('api/wallet.monthly_reward_disabled'));
            }

            if (! $progress['eligible']) {
                throw new \RuntimeException('Complete email verification, account age, and monthly post requirements first.');
            }

            $account = AdRewardAccount::where('user_id', $user->id)
                ->where('cycle_key', $progress['cycle_key'])
                ->lockForUpdate()->first();
            if ($account?->claimed_at) {
                return $account;
            }

            $account ??= AdRewardAccount::create([
                'user_id' => $user->id,
                'period_month' => now()->format('Y-m'),
                'cycle_key' => $progress['cycle_key'],
                'monthly_amount' => $this->monthlyAmount(),
                'available_amount' => $this->monthlyAmount(),
                'used_amount' => 0,
                'status' => 'active',
                'expires_at' => null,
                'claimed_at' => now(),
            ]);
            if ($account->wasRecentlyCreated) {
                $this->recordRewardTransaction($account, [
                    'user_id' => $user->id,
                    'period_month' => $account->period_month,
                    'amount' => $account->monthly_amount,
                    'transaction_type' => 'claim',
                    'direction' => 'incoming',
                    'metadata' => ['source' => ['name' => config('ads.name')], 'reason' => 'monthly_activity_reward'],
                ]);
            }

            return $account;
        });
    }

    public function isEligible(User $user): bool
    {
        return $this->isEnabled() && $this->isVerifiedRewardUser($user);
    }

    private function isVerifiedRewardUser(User $user): bool
    {
        if (! $user->isVerified()) {
            return false;
        }

        $phone = preg_replace('/[^0-9+]/', '', (string) $user->phone);
        if ($phone !== '' && User::where('id', '!=', $user->id)->where('verified', true)
            ->where('phone', $user->phone)->exists()) {
            return false;
        }

        return true;
    }

    public function getWalletSummary(User $user): array
    {
        $user->loadMissing('wallet');

        $wallet = $user->wallet;
        $currency = $wallet->currency ?? (config('app.default_currency') ?: 'USD');
        $cashBalance = $wallet
            ? round(app(WalletPostingService::class)->availableCents($wallet) / 100, 2)
            : 0;
        $rewardBalance = $this->getAvailableCredit($user);
        $totalBalance = round($cashBalance + $rewardBalance, 2);

        return [
            'balance' => $this->moneyData($cashBalance, $currency),
            'campaign_balance' => $this->moneyData($totalBalance, $currency),
            'cash_balance' => $this->moneyData($cashBalance, $currency),
            'transferable_balance' => $this->moneyData($cashBalance, $currency),
            'ads_reward_credit' => $this->moneyData($rewardBalance, $currency),
            'reward_eligible' => $this->isEligible($user),
        ];
    }

    public function getAvailableCredit(User $user): float
    {
        if(! $this->isEligible($user)) {
            return 0;
        }

        return round((float) AdRewardAccount::where('user_id', $user->id)
            ->where('status', 'active')
            ->whereNotNull('claimed_at')
            ->sum('available_amount'), 2);
    }

    public function getFixedCampaignTotals(User $user): array
    {
        $totals = ['reserved' => 0, 'spent' => 0, 'refunded' => 0];
        $user->advertising()->campaigns()->excludeDraft()
            ->whereIn('billing_policy_version', FixedViewCampaignBudget::VERSIONS)
            ->select('id', 'spent_budget', 'funding_metadata')
            ->eachById(function (Ad $ad) use (&$totals) {
                $spent = BangladeshAdBudget::cents($ad->spent_budget);
                $totals['spent'] += $spent;
                $totals['refunded'] += BangladeshAdBudget::cents(data_get($ad->funding_metadata, 'refunded_amount'));
                if (! data_get($ad->funding_metadata, 'settled_at')) {
                    $totals['reserved'] += max(0, BangladeshAdBudget::cents(data_get($ad->funding_metadata, 'total_amount')) - $spent);
                }
            });

        return $totals;
    }

    public function getAvailableAdFunds(User $user): float
    {
        $wallet = Wallet::query()->where('user_id', $user->id)->first();
        if ($wallet?->payment_review_required || (int) ($wallet?->payment_hold_cents ?? 0) > 0) {
            return 0;
        }

        $cashCents = $wallet
            ? app(WalletPostingService::class)->availableCents($wallet)
            : 0;

        return round($cashCents / 100 + $this->getAvailableCredit($user), 2);
    }

    public function grantCurrentMonth(User $user): ?AdRewardAccount
    {
        if(! $this->isEligible($user)) {
            return null;
        }

        return DB::transaction(function () use ($user) {
            $period = $this->currentPeriod();
            $account = AdRewardAccount::where('user_id', $user->id)
                ->where('period_month', $period)
                ->lockForUpdate()
                ->first();

            if($account) {
                if($account->status === 'frozen') {
                    $account->update(['status' => 'active']);
                }

                return $account;
            }

            $amount = $this->monthlyAmount();

            $account = AdRewardAccount::create([
                'user_id' => $user->id,
                'period_month' => $period,
                'cycle_key' => $this->currentCycleKey($user),
                'monthly_amount' => $amount,
                'available_amount' => $amount,
                'used_amount' => 0,
                'status' => 'active',
                'expires_at' => now()->endOfMonth(),
                'claimed_at' => now(),
            ]);

            $this->recordRewardTransaction($account, [
                'user_id' => $user->id,
                'period_month' => $period,
                'amount' => $amount,
                'transaction_type' => 'grant',
                'direction' => 'incoming',
                'metadata' => [
                    'source' => ['name' => config('ads.name')],
                    'reason' => 'monthly_verified_user_reward',
                ],
            ]);

            return $account;
        });
    }

    public function freezeCurrentMonth(User $user, string $reason = 'user_unverified'): void
    {
        DB::transaction(function () use ($user, $reason) {
            $account = AdRewardAccount::where('user_id', $user->id)
                ->where('period_month', $this->currentPeriod())
                ->lockForUpdate()
                ->first();

            if(empty($account) || $account->status === 'frozen') {
                return;
            }

            $account->update(['status' => 'frozen']);

            $this->recordRewardTransaction($account, [
                'user_id' => $user->id,
                'period_month' => $account->period_month,
                'amount' => 0,
                'transaction_type' => 'freeze',
                'direction' => 'neutral',
                'metadata' => [
                    'source' => ['name' => config('ads.name')],
                    'reason' => $reason,
                ],
            ]);
        });
    }

    public function setCurrentCredit(User $user, float $amount, string $reason = 'admin_adjust'): ?AdRewardAccount
    {
        if(! $this->isEligible($user)) {
            return null;
        }

        return DB::transaction(function () use ($user, $amount, $reason) {
            $account = $this->currentAccount($user, true, true);

            if(empty($account)) {
                return null;
            }

            $amount = round(max(0, $amount), 2);
            $currentAmount = round((float) $account->available_amount, 2);
            $delta = round($amount - $currentAmount, 2);

            $account->update([
                'available_amount' => $amount,
                'status' => 'active',
            ]);

            if($delta != 0.0) {
                $this->recordRewardTransaction($account, [
                    'user_id' => $user->id,
                    'period_month' => $account->period_month,
                    'amount' => abs($delta),
                    'transaction_type' => 'admin_adjust',
                    'direction' => $delta > 0 ? 'incoming' : 'outgoing',
                    'metadata' => [
                        'source' => ['name' => config('app.name')],
                        'reason' => $reason,
                        'previous_available_amount' => $currentAmount,
                        'new_available_amount' => $amount,
                    ],
                ]);
            }

            return $account;
        });
    }

    public function setCurrentStatus(User $user, bool $active, string $reason = 'admin_status_change'): void
    {
        if($active) {
            $this->grantCurrentMonth($user);

            return;
        }

        $this->freezeCurrentMonth($user, $reason);
    }

    public function grantCurrentMonthToEligibleUsers(): array
    {
        $period = $this->currentPeriod();
        $stats = [
            'eligible' => 0,
            'granted' => 0,
            'already_granted' => 0,
        ];

        if(! $this->isEnabled()) {
            return $stats;
        }

        User::where('verified', true)->chunkById(200, function($users) use (&$stats, $period) {
            foreach($users as $user) {
                $stats['eligible']++;

                $alreadyGranted = AdRewardAccount::where('user_id', $user->id)
                    ->where('period_month', $period)
                    ->exists();

                if($this->grantCurrentMonth($user)) {
                    if($alreadyGranted) {
                        $stats['already_granted']++;
                    }
                    else {
                        $stats['granted']++;
                    }
                }
            }
        });

        return $stats;
    }

    public function resetMonthlyCredits(): int
    {
        $currentPeriod = $this->currentPeriod();
        $processed = 0;

        AdRewardAccount::where('period_month', '!=', $currentPeriod)
            ->whereIn('status', ['active', 'frozen'])
            ->chunkById(200, function($accounts) use (&$processed) {
                foreach($accounts as $account) {
                    $didExpire = DB::transaction(function () use ($account) {
                        $lockedAccount = AdRewardAccount::whereKey($account->id)->lockForUpdate()->first();

                        if(empty($lockedAccount) || $lockedAccount->status === 'expired') {
                            return false;
                        }

                        $expiredAmount = (float) $lockedAccount->available_amount;

                        if($expiredAmount > 0) {
                            $this->recordRewardTransaction($lockedAccount, [
                                'user_id' => $lockedAccount->user_id,
                                'period_month' => $lockedAccount->period_month,
                                'amount' => $expiredAmount,
                                'transaction_type' => 'expire',
                                'direction' => 'outgoing',
                                'metadata' => [
                                    'source' => ['name' => config('ads.name')],
                                    'reason' => 'monthly_reset_no_carryover',
                                ],
                            ]);
                        }

                        $lockedAccount->update([
                            'available_amount' => 0,
                            'status' => 'expired',
                        ]);
                        return true;
                    });
                    if($didExpire) $processed++;
                }
            });

        $this->grantCurrentMonthToEligibleUsers();

        return $processed;
    }

    public function allocateAdBudget(User $user, Ad $ad, float $amount, float $pricePerView, int $cycle = 1, ?Carbon $before = null, ?int $minimumCents = null): array
    {
        return DB::transaction(function () use ($user, $ad, $amount, $pricePerView, $cycle, $before, $minimumCents) {
            $amount = round($amount, 2);
            $user = User::whereKey($user->id)->firstOrFail();
            $wallet = Wallet::where('user_id', $user->id)->lockForUpdate()->firstOrFail();
            if (($ad->billing_policy_version === BangladeshAdBudget::VERSION || FixedViewCampaignBudget::applies($ad))
                && $wallet->currency !== 'USD') {
                return ['success' => false, 'reason' => 'unsupported_currency'];
            }
            $rewardAccounts = $this->isEligible($user)
                ? AdRewardAccount::where('user_id', $user->id)->where('status', 'active')->whereNotNull('claimed_at')->orderBy('id')->lockForUpdate()->get()
                : collect();
            if ($before?->lte(now())) return ['success' => false, 'reason' => 'window_closed'];

            $rewardAvailable = round((float) $rewardAccounts->sum('available_amount'), 2);
            $cashAvailable = app(WalletPostingService::class)->availableCents($wallet) / 100;
            $totalAvailable = round($rewardAvailable + $cashAvailable, 2);

            if ($minimumCents !== null) {
                $amount = min(BangladeshAdBudget::cents($amount), BangladeshAdBudget::cents($totalAvailable)) / 100;
            }

            if ($totalAvailable < $amount || ($minimumCents !== null && BangladeshAdBudget::cents($amount) < $minimumCents)) {
                return [
                    'success' => false,
                    'available' => $totalAvailable,
                ];
            }

            $rewardAmount = min($amount, $rewardAvailable);
            $cashAmount = round($amount - $rewardAmount, 2);
            $reference = FixedViewCampaignBudget::applies($ad) ? ['allocation_id' => (string) Str::uuid()] : [];

            if($rewardAmount > 0) {
                $remainingReward = $rewardAmount;
                foreach($rewardAccounts as $account) {
                    if($remainingReward <= 0) break;
                    $accountReward = min($remainingReward, (float) $account->available_amount);
                    $account->update([
                        'available_amount' => round(((float) $account->available_amount - $accountReward), 2),
                        'used_amount' => round(((float) $account->used_amount + $accountReward), 2),
                    ]);
                    $this->recordRewardTransaction($account, [
                        'user_id' => $user->id,
                        'ad_id' => $ad->id,
                        'period_month' => $account->period_month,
                        'amount' => $accountReward,
                        'transaction_type' => 'spend',
                        'direction' => 'outgoing',
                        'metadata' => ['source' => ['name' => config('ads.name')], 'reason' => 'ad_budget_allocation', 'ad_cycle' => $cycle, 'price_per_view' => (float) $pricePerView] + $reference,
                    ]);
                    $remainingReward = round($remainingReward - $accountReward, 2);
                }
            }

            if($cashAmount > 0) {
                app(WalletPostingService::class)->postLocked(
                    $wallet,
                    BangladeshAdBudget::cents($cashAmount),
                    TransactionDirection::OUTGOING,
                    TransactionType::ADVERTISING,
                    [
                        'ad_id' => $ad->id,
                        'source' => ['name' => config('ads.name')],
                        'reason' => 'ad_budget_allocation',
                        'ad_cycle' => $cycle,
                        'funding_source' => 'cash_balance',
                        'price_per_view' => (float) $pricePerView,
                    ] + $reference,
                    isset($reference['allocation_id']) ? 'ad-allocation:'.$reference['allocation_id'] : null,
                );
            }

            return [
                'success' => true,
                'reward_amount' => $rewardAmount,
                'cash_amount' => $cashAmount,
                'available' => $totalAvailable,
            ] + $reference;
        });
    }

    public function activate(Ad $ad, bool $approve = false): void
    {
        DB::transaction(function () use ($ad, $approve) {
            $current = Ad::query()->excludeDraft()->lockForUpdate()->findOrFail($ad->id);
            if ($current->archived_at) return;
            if ($approve) {
                if ($current->approval->isApproved()) return;
                abort_unless($current->approval === AdApproval::PENDING, 409);
            } elseif (! $current->status->isPaused() || ! $current->approval->isApproved()) {
                return;
            }
            $wallet = Wallet::query()->where('user_id', $current->user_id)->first();
            $paymentReviewRequired = $wallet && ($wallet->payment_review_required || (int) $wallet->payment_hold_cents > 0);
            if ($current->billing_policy_version === BangladeshAdBudget::VERSION) {
                if ($paymentReviewRequired) {
                    $current->update([
                        'approval' => AdApproval::APPROVED,
                        'status' => AdStatus::PAUSED,
                        'pause_reason' => 'payment_review',
                    ]);
                    $current->recordCampaignActivity($approve ? 'approved' : 'resume_requested', 'payment_review');
                    return;
                }

                app(BangladeshAdBudget::class)->activate($current, $approve);
                $current->refresh();
                $current->recordCampaignActivity($approve ? 'approved' : 'resume_requested', $current->pause_reason);
                return;
            }

            $expired = $current->end_at?->lte(now());
            $partial = FixedViewCampaignBudget::usesPartialFunding($current);
            $complete = $partial && ($expired
                || FixedViewCampaignBudget::remaining($current) < FixedViewCampaignBudget::rateCents($current));
            $funding = match (true) {
                $expired, $complete => [],
                $partial && ! config('ads.campaign_fixed_view_enabled') => ['reason' => 'billing_disabled'],
                $paymentReviewRequired => ['reason' => 'payment_review'],
                default => $this->fundAdForDelivery($current),
            };
            if ($complete) {
                $this->refundUnusedAdBudget($current);
            }
            $funded = ! empty($funding['success']);
            $current->update([
                'approval' => AdApproval::APPROVED,
                'status' => $complete ? AdStatus::COMPLETED : ($funded ? AdStatus::PUBLISHED : AdStatus::PAUSED),
                'pause_reason' => $funded ? null : ($expired ? 'schedule_expired' : ($complete ? 'budget_exhausted' : ($funding['reason'] ?? 'insufficient_funds'))),
                'funding_metadata' => $funding['metadata'] ?? $current->funding_metadata,
                ...($funded && FixedViewCampaignBudget::applies($current) && ! $current->start_at ? ['start_at' => now()] : []),
            ]);
            $current->recordCampaignActivity($approve ? 'approved' : 'resume_requested', $current->pause_reason);
        }, 3);
    }

    public function fundAdForDelivery(Ad $ad): array
    {
        $partial = FixedViewCampaignBudget::usesPartialFunding($ad);
        $minimumCents = $partial ? FixedViewCampaignBudget::rateCents($ad) : null;
        if ($partial && $minimumCents < 1) {
            return ['success' => false, 'reason' => 'delivery_unavailable'];
        }
        if ($partial && ($ad->pause_reason === 'reward_unavailable'
            || FixedViewCampaignBudget::reserved($ad) < $minimumCents)) {
            $this->refundUnusedAdBudget($ad);
        }

        $settled = filled(data_get($ad->funding_metadata, 'settled_at'));
        if (! $settled && ! empty($ad->funding_metadata)) {
            if (! $partial && FixedViewCampaignBudget::applies($ad) && BangladeshAdBudget::cents(data_get($ad->funding_metadata, 'total_amount'))
                < BangladeshAdBudget::cents($ad->total_budget)) {
                return ['success' => false, 'reason' => 'insufficient_funds'];
            }
            return [
                'success' => true,
                'metadata' => $ad->funding_metadata,
            ];
        }

        if (! $settled && $ad->billing_policy_version !== BangladeshAdBudget::VERSION && ! FixedViewCampaignBudget::applies($ad)
            && $this->shouldTreatAdAsLegacyCashFunded($ad) && $ad->approved_at === null) {
            return [
                'success' => true,
                'metadata' => null,
                'legacy_funded' => true,
            ];
        }

        $amount = max(0, round(((float) $ad->total_budget - (float) $ad->spent_budget), 2));

        if($amount <= 0) {
            return [
                'success' => true,
                'metadata' => [
                    'reward_amount' => 0,
                    'cash_amount' => 0,
                    'total_amount' => 0,
                    'price_per_view' => (float) $ad->price_per_view,
                ],
            ];
        }

        $user = $ad->user()->firstOrFail();
        if (! $user->wallet) {
            return ['success' => false, 'available' => 0, 'required' => $amount];
        }
        $allocation = $this->allocateAdBudget($user, $ad, $amount, (float) $ad->price_per_view, minimumCents: $minimumCents);

        if(empty($allocation['success'])) {
            return [
                'success' => false,
                'available' => (float) ($allocation['available'] ?? 0),
                'required' => $minimumCents === null ? $amount : $minimumCents / 100,
                'reason' => $allocation['reason'] ?? 'insufficient_funds',
            ];
        }

        $amount = round($allocation['reward_amount'] + $allocation['cash_amount'], 2);
        $funding = [
            'reward_amount' => (float) ($allocation['reward_amount'] ?? 0),
            'cash_amount' => (float) ($allocation['cash_amount'] ?? 0),
            'total_amount' => $amount + ($settled ? (float) $ad->spent_budget : 0),
            'price_per_view' => (float) $ad->price_per_view,
            ...(isset($allocation['allocation_id']) ? ['allocation_id' => $allocation['allocation_id']] : []),
            ...($settled ? [
                'spent_at_allocation' => (float) $ad->spent_budget,
                'refunded_amount' => (float) data_get($ad->funding_metadata, 'refunded_amount'),
            ] : []),
            ...($partial ? ['partial_funding' => true] : []),
        ];
        FixedCampaignFundingLedger::record($ad, $funding);

        return ['success' => true, 'metadata' => $funding];
    }

    public function refundUnusedAdBudget(Ad $ad): array
    {
        return DB::transaction(function () use ($ad) {
            $current = Ad::query()->lockForUpdate()->findOrFail($ad->id);
            $metadata = $current->funding_metadata;
            $fixed = $current->billing_policy_version === BangladeshAdBudget::VERSION || FixedViewCampaignBudget::applies($current);
            if (($fixed && !$metadata) || isset($metadata['settled_at'])) {
                $ad->funding_metadata = $metadata;
                return ['reward' => 0, 'cash' => 0, 'total' => 0];
            }
            $refund = match (true) {
                isset($metadata['renewal']) => $this->refundRenewedAllocation($current, $metadata),
                FixedViewCampaignBudget::applies($current) && isset($metadata['allocation_id']) => $this->refundFixedAllocation($current, $metadata),
                default => $this->refundRemainingAllocation($current),
            };
            $metadata ??= [];
            $metadata['settled_at'] = now()->toIso8601String();
            $metadata['refunded_amount'] = round((float) ($metadata['refunded_amount'] ?? 0) + $refund['total'], 2);
            FixedCampaignFundingLedger::record($current, $metadata, $refund);
            $current->update(['funding_metadata' => $metadata]);
            $ad->funding_metadata = $metadata;
            return $refund;
        }, 3);
    }

    private function refundFixedAllocation(Ad $ad, array $metadata): array
    {
        $spent = max(0, BangladeshAdBudget::cents($ad->spent_budget) - BangladeshAdBudget::cents($metadata['spent_at_allocation'] ?? 0));
        $wallet = Wallet::where('user_id', $ad->user_id)->lockForUpdate()->first();
        $user = $ad->user;
        $rewardRefund = 0;
        $transactions = AdRewardTransaction::where('ad_id', $ad->id)->where('transaction_type', 'spend')
            ->where('metadata->allocation_id', $metadata['allocation_id'])->orderBy('id')->get();
        foreach ($transactions as $transaction) {
            $allocated = BangladeshAdBudget::cents($transaction->amount);
            $unused = max(0, $allocated - $spent);
            $spent = max(0, $spent - $allocated);
            if ($unused < 1) continue;

            $account = $transaction->account()->lockForUpdate()->first();
            if (! $account || $account->period_month !== $this->currentPeriod()
                || $account->status !== 'active' || ! $this->isVerifiedRewardUser($user)) continue;

            $account->update([
                'available_amount' => (BangladeshAdBudget::cents($account->available_amount) + $unused) / 100,
                'used_amount' => max(0, BangladeshAdBudget::cents($account->used_amount) - $unused) / 100,
            ]);
            $this->recordRewardTransaction($account, [
                'user_id' => $ad->user_id, 'ad_id' => $ad->id, 'period_month' => $account->period_month,
                'amount' => $unused / 100, 'transaction_type' => 'refund', 'direction' => 'incoming',
                'metadata' => ['source' => ['name' => config('ads.name')], 'reason' => 'unused_ad_budget', 'allocation_id' => $metadata['allocation_id']],
            ]);
            $rewardRefund += $unused;
        }
        $cashRefund = $this->refundCash($ad, max(0, BangladeshAdBudget::cents($metadata['cash_amount'] ?? 0) - $spent),
            wallet: $wallet, allocationId: $metadata['allocation_id']);

        return ['reward' => $rewardRefund / 100, 'cash' => $cashRefund / 100, 'total' => ($rewardRefund + $cashRefund) / 100];
    }

    private function refundRemainingAllocation(Ad $ad): array
    {
        $allocation = $ad->funding_metadata;
        $spentBudget = round((float) $ad->spent_budget - (float) ($allocation['spent_at_allocation'] ?? 0), 2);
        $rewardAllocated = $allocation['reward_amount'] ?? $this->rewardAllocatedForAd($ad);
        $cashAllocated = $allocation['cash_amount'] ?? $this->cashAllocatedForAd($ad);

        $rewardSpent = min($spentBudget, $rewardAllocated);
        $cashSpent = max(0, round($spentBudget - $rewardAllocated, 2));
        $rewardRefund = max(0, round($rewardAllocated - $rewardSpent, 2));
        $cashRefund = max(0, round($cashAllocated - $cashSpent, 2));

        return DB::transaction(function () use ($ad, $rewardRefund, $cashRefund) {
            $wallet = Wallet::where('user_id', $ad->user_id)->lockForUpdate()->first();
            $rewardRefunded = 0;
            if($rewardRefund > 0) {
                $spendTransaction = AdRewardTransaction::where('ad_id', $ad->id)
                    ->where('transaction_type', 'spend')
                    ->where('direction', 'outgoing')
                    ->latest('id')
                    ->first();

                $account = $spendTransaction?->account()->lockForUpdate()->first();
                $user = $ad->user()->first();

                if($account && $user && $account->period_month === $this->currentPeriod() && $this->isVerifiedRewardUser($user) && $account->status === 'active') {
                    $account->update([
                        'available_amount' => round(((float) $account->available_amount + $rewardRefund), 2),
                        'used_amount' => max(0, round(((float) $account->used_amount - $rewardRefund), 2)),
                    ]);

                    $this->recordRewardTransaction($account, [
                        'user_id' => $account->user_id,
                        'ad_id' => $ad->id,
                        'period_month' => $account->period_month,
                        'amount' => $rewardRefund,
                        'transaction_type' => 'refund',
                        'direction' => 'incoming',
                        'metadata' => [
                            'source' => ['name' => config('ads.name')],
                            'reason' => 'unused_ad_budget',
                        ],
                    ]);
                    $rewardRefunded = $rewardRefund;
                }
            }

            $cashRefunded = $this->refundCash($ad, BangladeshAdBudget::cents($cashRefund), wallet: $wallet) / 100;
            return [
                'reward' => $rewardRefunded,
                'cash' => $cashRefunded,
                'total' => round($rewardRefunded + $cashRefunded, 2),
            ];
        });
    }

    private function refundRenewedAllocation(Ad $ad, array $metadata): array
    {
        $boundary = $ad->renewal_at->copy()->setTimezone(BangladeshAdBudget::ZONE)->toDateString();
        $firstSpent = (int) DB::table('ad_daily_spend')->where('ad_id', $ad->id)
            ->where('day', '<', $boundary)->sum('spent_cents');
        $spends = AdRewardTransaction::where('ad_id', $ad->id)->where('transaction_type', 'spend')
            ->where('direction', 'outgoing')->orderBy('id')->get()->groupBy(fn ($entry) => (int) data_get($entry->metadata, 'ad_cycle', 1));

        // Keep the campaign → wallet → reward account lock order used by allocation.
        $wallet = Wallet::where('user_id', $ad->user_id)->lockForUpdate()->first();
        $user = $ad->user;
        $rewardRefund = 0;
        $cashRefund = 0;
        foreach ([1 => [$metadata, $firstSpent], 2 => [$metadata['renewal'], max(0, BangladeshAdBudget::cents($ad->spent_budget) - $firstSpent)]] as $cycle => [$allocation, $spent]) {
            foreach ($spends->get($cycle, []) as $entry) {
                $allocated = BangladeshAdBudget::cents($entry->amount);
                $unused = max(0, $allocated - $spent);
                $spent = max(0, $spent - $allocated);
                if (!$unused) continue;

                $account = $entry->account()->lockForUpdate()->first();
                if (!$account || $account->period_month !== $this->currentPeriod() || !$this->isVerifiedRewardUser($user) || $account->status !== 'active') continue;

                $account->update([
                    'available_amount' => (BangladeshAdBudget::cents($account->available_amount) + $unused) / 100,
                    'used_amount' => max(0, BangladeshAdBudget::cents($account->used_amount) - $unused) / 100,
                ]);
                $this->recordRewardTransaction($account, [
                    'user_id' => $account->user_id, 'ad_id' => $ad->id, 'period_month' => $account->period_month,
                    'amount' => $unused / 100, 'transaction_type' => 'refund', 'direction' => 'incoming',
                    'metadata' => ['source' => ['name' => config('ads.name')], 'reason' => 'unused_ad_budget', 'ad_cycle' => $cycle],
                ]);
                $rewardRefund += $unused;
            }
            $unusedCash = max(0, BangladeshAdBudget::cents($allocation['cash_amount'] ?? 0) - $spent);
            $cashRefund += $this->refundCash($ad, $unusedCash, $cycle, $wallet);
        }

        return ['reward' => $rewardRefund / 100, 'cash' => $cashRefund / 100, 'total' => ($rewardRefund + $cashRefund) / 100];
    }

    private function refundCash(Ad $ad, int $amount, int $cycle = 1, ?Wallet $wallet = null, ?string $allocationId = null): int
    {
        if ($amount <= 0) return 0;
        $wallet ??= Wallet::where('user_id', $ad->user_id)->lockForUpdate()->first();
        if (!$wallet) return 0;

        app(WalletPostingService::class)->postLocked(
            $wallet,
            $amount,
            TransactionDirection::INCOMING,
            TransactionType::REFUND,
            [
                'ad_id' => $ad->id, 'source' => ['name' => config('ads.name')], 'reason' => 'unused_ad_budget',
                'funding_source' => 'cash_balance', 'ad_cycle' => $cycle,
                'total_budget' => (float) $ad->total_budget, 'spent_budget' => (float) $ad->spent_budget,
                ...($allocationId ? ['allocation_id' => $allocationId] : []),
            ],
            'ad-reserve-refund:'.$ad->id.':'.($allocationId ?: 'cycle-'.$cycle),
        );
        return $amount;
    }

    public function pauseRewardOnlyAdsWithoutCash(User $user): void
    {
        $user->loadMissing('wallet');

        if(app(WalletPostingService::class)->availableCents($user->wallet) > 0) {
            return;
        }

        $user->advertising()
            ->published()
            ->whereColumn('spent_budget', '<', 'total_budget')
            ->where(function ($query) {
                $query->whereNull('funding_metadata->renewal->cash_amount')->orWhere('funding_metadata->renewal->cash_amount', 0);
            })
            ->where(function($query) {
                $query->whereNull('funding_metadata')
                    ->orWhere('funding_metadata->cash_amount', 0);
            })
            ->update([
                'status' => AdStatus::PAUSED->value,
                'pause_reason' => 'reward_unavailable',
                'campaign_status' => \App\Enums\Ad\CampaignStatus::NEEDS_ATTENTION,
                'delivery_generation' => DB::raw('delivery_generation + 1'),
            ]);
    }

    private function currentAccount(User $user, bool $create, bool $lock = false): ?AdRewardAccount
    {
        $query = AdRewardAccount::where('user_id', $user->id)
            ->where(function ($query) use ($user) {
                $query->where('cycle_key', $this->currentCycleKey($user))
                    ->orWhere(function ($legacy) {
                        $legacy->whereNull('cycle_key')->where('period_month', $this->currentPeriod());
                    });
            });

        if($lock) {
            $query->lockForUpdate();
        }

        $account = $query->first();

        if(empty($account) && $create) {
            return $this->grantCurrentMonth($user);
        }

        return $account;
    }

    private function recordRewardTransaction(AdRewardAccount $account, array $data): AdRewardTransaction
    {
        $data['ad_reward_account_id'] = $account->id;
        $data['status'] = $data['status'] ?? 'completed';
        $data['metadata'] = $data['metadata'] ?? [];

        return AdRewardTransaction::create($data);
    }

    private function moneyData(float $amount, string $currency): array
    {
        return [
            'raw' => round($amount, 2),
            'formatted' => Num::currency($amount, $currency),
        ];
    }

    private function rewardAllocatedForAd(Ad $ad): float
    {
        return round((float) AdRewardTransaction::where('ad_id', $ad->id)
            ->where('transaction_type', 'spend')
            ->where('direction', 'outgoing')
            ->sum('amount'), 2);
    }

    private function cashAllocatedForAd(Ad $ad): float
    {
        $wallet = $ad->user()->with('wallet')->first()?->wallet;

        if(empty($wallet)) {
            return 0;
        }

        $allocatedAmount = round((float) $wallet->transactions()
            ->where('transaction_type', TransactionType::ADVERTISING->value)
            ->where('direction', TransactionDirection::OUTGOING->value)
            ->get()
            ->filter(fn($transaction) => (int) data_get($transaction->metadata, 'ad_id') === (int) $ad->id)
            ->sum('amount'), 2);

        if($allocatedAmount <= 0 && empty($ad->funding_metadata) && $this->shouldTreatAdAsLegacyCashFunded($ad)) {
            return round((float) $ad->total_budget, 2);
        }

        return $allocatedAmount;
    }

    private function shouldTreatAdAsLegacyCashFunded(Ad $ad): bool
    {
        if($ad->approval->isPending()) {
            return false;
        }

        if(in_array($ad->pause_reason, ['insufficient_funds', 'reward_unavailable'], true)) {
            return false;
        }

        return $ad->approval->isApproved();
    }
}
