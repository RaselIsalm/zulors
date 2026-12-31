<?php

namespace Tests\Feature;

use App\Actions\Ad\DeleteAdAction;
use App\Database\Configs\Table;
use App\Enums\Ad\AdApproval;
use App\Enums\Ad\AdStatus;
use App\Enums\NotificationType;
use App\Enums\Post\PostStatus;
use App\Enums\User\UserRole;
use App\Enums\User\UserStatus;
use App\Enums\User\UserType;
use App\Livewire\Admin\Config\Wallet as AdminWalletSettings;
use App\Livewire\Business\Wallet\Overview as BusinessWalletOverview;
use App\Models\Ad;
use App\Models\User;
use App\Models\UserNotificationSettings;
use App\Providers\SettingsServiceProvider;
use App\Services\Ad\AdRewardService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

class AdRewardCreditTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_hide_monthly_reward_and_disable_claims_until_reenabled(): void
    {
        $admin = $this->createUser('monthly-reward-admin', verified: true);
        $admin->update(['role' => UserRole::ADMIN]);
        $user = $this->createUser('monthly-reward-eligible', verified: true);
        $user->forceFill(['created_at' => now()->subDays(8)])->save();
        $this->createWallet($user, 50);

        for ($post = 1; $post <= 7; $post++) {
            $user->posts()->create([
                'content' => "Monthly task post {$post}",
                'type' => 'text',
                'status' => PostStatus::ACTIVE,
            ]);
        }

        $this->actingAs($user)->getJson('/api/wallet/data')
            ->assertOk()
            ->assertJsonPath('data.reward_progress.status', 'ready');
        $businessWallet = Livewire::test(BusinessWalletOverview::class)->assertSee('Claim Reward');

        $this->saveMonthlyRewardSetting($admin, false);
        $this->actingAs($user)->getJson('/api/wallet/data')
            ->assertOk()
            ->assertJsonPath('data.reward_progress', null)
            ->assertJsonPath('data.balance.raw', 50);
        $businessWallet->call('$refresh')->assertDontSee('Monthly Reward');

        $disabledMessage = __('api/wallet.monthly_reward_disabled');
        $this->postJson('/api/wallet/reward/claim')->assertUnprocessable()->assertJsonPath('message', $disabledMessage);
        $this->post(route('business.wallet.reward.claim'))
            ->assertRedirectToRoute('business.wallet.index')
            ->assertSessionHas('errorMessage', $disabledMessage);
        $this->assertDatabaseCount(Table::AD_REWARD_ACCOUNTS, 0);

        $this->saveMonthlyRewardSetting($admin, true);
        $this->actingAs($user)->getJson('/api/wallet/data')
            ->assertOk()
            ->assertJsonPath('data.reward_progress.status', 'ready')
            ->assertJsonPath('data.reward_progress.posts_completed', 7);
        $businessWallet->call('$refresh')->assertSee('Claim Reward');

        $this->postJson('/api/wallet/reward/claim')
            ->assertOk()
            ->assertJsonPath('data.reward_progress.status', 'claimed')
            ->assertJsonPath('data.wallet.ads_reward_credit.raw', 300);
        $this->assertDatabaseCount(Table::AD_REWARD_ACCOUNTS, 1);
    }

    public function test_verified_user_wallet_summary_includes_campaign_only_reward_credit(): void
    {
        config([
            'wallet.ads_reward.enabled' => true,
            'wallet.ads_reward.monthly_amount' => 300,
        ]);

        $user = $this->createUser('reward-summary-user', verified: true);
        $this->createWallet($user, 550);

        $service = app(AdRewardService::class);
        $service->grantCurrentMonth($user);

        $summary = $service->getWalletSummary($user->refresh());

        $this->assertSame(850.0, $summary['campaign_balance']['raw']);
        $this->assertSame(550.0, $summary['balance']['raw']);
        $this->assertSame(550.0, $summary['cash_balance']['raw']);
        $this->assertSame(550.0, $summary['transferable_balance']['raw']);
        $this->assertSame(300.0, $summary['ads_reward_credit']['raw']);
        $this->assertTrue($summary['reward_eligible']);
    }

    public function test_unverified_user_does_not_receive_reward_credit(): void
    {
        config([
            'wallet.ads_reward.enabled' => true,
            'wallet.ads_reward.monthly_amount' => 300,
        ]);

        $user = $this->createUser('reward-unverified-user', verified: false);
        $this->createWallet($user, 550);

        $service = app(AdRewardService::class);

        $this->assertNull($service->grantCurrentMonth($user));
        $this->assertSame(0.0, $service->getWalletSummary($user)['ads_reward_credit']['raw']);
    }

    public function test_transfer_can_only_use_cash_balance_not_reward_credit(): void
    {
        config([
            'wallet.ads_reward.enabled' => true,
            'wallet.ads_reward.monthly_amount' => 300,
            'wallet.transfer.min_amount' => 10,
            'wallet.transfer.max_amount' => 1000000,
            'wallet.commission.transfer' => 1,
        ]);

        $sender = $this->createUser('reward-transfer-sender', verified: true);
        $receiver = $this->createUser('reward-transfer-receiver', verified: true);
        $this->createWallet($sender, 550);
        $this->createWallet($receiver, 0);

        app(AdRewardService::class)->grantCurrentMonth($sender);

        $this->actingAs($sender)
            ->withoutMiddleware()
            ->postJson('/api/wallet/transfer', [
                'wallet_number' => $receiver->wallet->wallet_number,
                'amount' => 551,
            ])
            ->assertStatus(422);

        $this->actingAs($sender)
            ->withoutMiddleware()
            ->postJson('/api/wallet/transfer', [
                'wallet_number' => $receiver->wallet->wallet_number,
                'amount' => 550,
            ])
            ->assertOk();
    }

    public function test_ad_budget_uses_reward_credit_before_cash_and_refunds_by_source(): void
    {
        config([
            'wallet.ads_reward.enabled' => true,
            'wallet.ads_reward.monthly_amount' => 300,
        ]);

        $user = $this->createUser('reward-ad-owner', verified: true);
        $this->createWallet($user, 550);
        app(AdRewardService::class)->grantCurrentMonth($user);
        $ad = $this->createAd($user, [
            'total_budget' => 400,
            'spent_budget' => 250,
        ]);

        $allocation = app(AdRewardService::class)->allocateAdBudget($user, $ad, 400, 0.01);

        $this->assertTrue($allocation['success']);
        $this->assertSame(300.0, $allocation['reward_amount']);
        $this->assertSame(100.0, $allocation['cash_amount']);
        $this->assertSame(450.0, $user->wallet->refresh()->balance->getAmount());
        $this->assertDatabaseHas(Table::AD_REWARD_ACCOUNTS, [
            'user_id' => $user->id,
            'available_amount' => 0,
        ]);

        config(['wallet.ads_reward.enabled' => false]);
        (new DeleteAdAction($ad->refresh()))->execute();

        $this->assertSame(550.0, $user->wallet->refresh()->balance->getAmount());
        $this->assertDatabaseHas(Table::AD_REWARD_ACCOUNTS, [
            'user_id' => $user->id,
            'available_amount' => 50,
        ]);
        $this->assertSame(0.0, app(AdRewardService::class)->getAvailableCredit($user));

        config(['wallet.ads_reward.enabled' => true]);
        $this->assertSame(50.0, app(AdRewardService::class)->getAvailableCredit($user));
    }

    public function test_current_grant_does_not_overwrite_existing_credit_and_next_reset_uses_saved_amount(): void
    {
        Carbon::setTestNow('2026-09-16 10:00:00');

        config([
            'wallet.ads_reward.enabled' => true,
            'wallet.ads_reward.monthly_amount' => 300,
        ]);

        $firstUser = $this->createUser('reward-monthly-first', verified: true);
        $secondUser = $this->createUser('reward-monthly-second', verified: true);
        $unverifiedUser = $this->createUser('reward-monthly-unverified', verified: false);

        $service = app(AdRewardService::class);
        $this->assertTrue($service->isEnabled());
        $this->assertSame(2, User::where('verified', true)->count());
        $stats = $service->grantCurrentMonthToEligibleUsers();

        $this->assertSame(2, $stats['eligible']);
        $this->assertSame(2, $stats['granted']);
        $this->assertSame(0, $stats['already_granted']);
        $this->assertDatabaseHas(Table::AD_REWARD_ACCOUNTS, [
            'user_id' => $firstUser->id,
            'period_month' => '2026-09',
            'monthly_amount' => 300,
            'available_amount' => 300,
        ]);
        $this->assertDatabaseMissing(Table::AD_REWARD_ACCOUNTS, [
            'user_id' => $unverifiedUser->id,
            'period_month' => '2026-09',
        ]);

        config(['wallet.ads_reward.monthly_amount' => 500]);

        $stats = $service->grantCurrentMonthToEligibleUsers();

        $this->assertSame(2, $stats['eligible']);
        $this->assertSame(0, $stats['granted']);
        $this->assertSame(2, $stats['already_granted']);
        $this->assertDatabaseHas(Table::AD_REWARD_ACCOUNTS, [
            'user_id' => $secondUser->id,
            'period_month' => '2026-09',
            'monthly_amount' => 300,
            'available_amount' => 300,
        ]);

        Carbon::setTestNow('2026-10-01 00:10:00');

        $this->assertSame(2, $service->resetMonthlyCredits());
        $this->assertDatabaseHas(Table::AD_REWARD_ACCOUNTS, [
            'user_id' => $firstUser->id,
            'period_month' => '2026-09',
            'available_amount' => 0,
            'status' => 'expired',
        ]);
        $this->assertDatabaseHas(Table::AD_REWARD_ACCOUNTS, [
            'user_id' => $firstUser->id,
            'period_month' => '2026-10',
            'monthly_amount' => 500,
            'available_amount' => 500,
        ]);

        Carbon::setTestNow();
    }

    private function saveMonthlyRewardSetting(User $admin, bool $enabled): void
    {
        Livewire::actingAs($admin)->test(AdminWalletSettings::class)
            ->set('formData.ads_reward_enabled', $enabled)
            ->call('submitForm')
            ->assertHasNoErrors()
            ->assertRedirectToRoute('admin.config.wallet');

        // Apply the saved settings the way the next request bootstraps them.
        $this->app->getProvider(SettingsServiceProvider::class)->boot();
    }

    private function createUser(string $username, bool $verified): User
    {
        $user = User::query()->create([
            'first_name' => 'Reward',
            'last_name' => 'User',
            'username' => $username,
            'caption' => '@' . $username,
            'email' => "{$username}@example.com",
            'phone' => '',
            'website' => '',
            'bio' => '',
            'country' => null,
            'city' => null,
            'birth_day' => null,
            'birth_month' => null,
            'birth_year' => null,
            'age' => null,
            'gender' => 'male',
            'last_active' => now()->timestamp,
            'language' => 'en',
            'avatar' => null,
            'cover' => null,
            'verified' => $verified,
            'verified_at' => $verified ? now() : null,
            'tips' => [],
            'email_verified_at' => now(),
            'password' => Hash::make('password'),
            'role' => UserRole::USER,
            'theme' => 'light',
            'publications_count' => 0,
            'followers_count' => 0,
            'following_count' => 0,
            'status' => UserStatus::ACTIVE,
            'type' => UserType::AUTHOR,
        ]);

        UserNotificationSettings::query()->create([
            'user_id' => $user->id,
            'type' => NotificationType::EMAIL,
        ]);

        UserNotificationSettings::query()->create([
            'user_id' => $user->id,
            'type' => NotificationType::PUSH,
        ]);

        return $user;
    }

    private function createWallet(User $user, float $balance): void
    {
        $user->wallet()->create([
            'wallet_number' => 'ZLR-TEST-' . strtoupper($user->username),
            'balance' => $balance,
            'currency' => config('app.default_currency') ?: 'USD',
        ]);
    }

    private function createAd(User $user, array $overrides = []): Ad
    {
        return Ad::query()->create(array_merge([
            'user_id' => $user->id,
            'title' => 'Reward credit campaign',
            'content' => 'Reward credit campaign content for testing.',
            'cta_text' => 'Open',
            'status' => AdStatus::PUBLISHED,
            'type' => 'image',
            'total_budget' => 100,
            'spent_budget' => 0,
            'price_per_view' => 0.01,
            'target_url' => 'https://example.com',
            'target_topics' => ['tech'],
            'approval' => AdApproval::APPROVED,
            'views_count' => 0,
            'clicks_count' => 0,
        ], $overrides));
    }
}
