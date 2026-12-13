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

namespace App\Actions\User;

use App\Models\User;
use App\Enums\F2AType;
use App\Enums\User\UserStatus;
use App\Models\Wallet;
use Illuminate\Support\Str;
use App\Enums\User\UserType;
use App\Enums\NotificationType;
use App\Models\UserNotificationSettings;
use App\Services\User\AutoVerifyUserService;
use App\Enums\Wallet\TransactionDirection;
use App\Enums\Wallet\TransactionType;
use App\Services\Wallet\WalletPostingService;

class CreateUserAction
{
    public $userData;

    public function __construct(array $userData = [])
    {
        $this->userData = $userData;
    }

    public function execute()
    {
        $userData = User::create(array_merge([
            'username' => '',
            'category' => config('user.category'),
            'email' => '',
            'password' => '',
            'avatar' => null,
            'cover' => config('user.cover'),
            'language' => config('user.language'),
            'gender' => config('user.gender'),
            'status' => UserStatus::ONBOARDING,
            'verified' => config('user.verified'),
            'tips' => config('user.tips'),
            'theme' => theme_name(),
            'last_active' => now(),
            'ip_address' => request()->ip(),
            'type' => config('user.authorize_users') ? UserType::AUTHOR : UserType::READER
        ], $this->userData));

        app(AutoVerifyUserService::class)->verifyIfEnabled($userData);

        $defaultBalanceCents = (int) round((float) config('wallet.default_balance') * 100);
        $wallet = $userData->wallet()->create([
            'wallet_number' => $this->generateUniqueWalletNumber(),
            'balance' => 0,
            'currency' => config('app.default_currency') ?: 'USD',
        ]);
        if ($defaultBalanceCents > 0) {
            app(WalletPostingService::class)->post(
                $userData,
                $defaultBalanceCents,
                TransactionDirection::INCOMING,
                TransactionType::ADJUSTMENT,
                ['reason' => 'wallet_opening_balance'],
                'wallet-opening-balance:'.$wallet->id,
                $wallet->currency,
            );
        }

        // Create privacy settings (Default all are set to: false)
        $userData->privacySettings()->create([]);

        // Create permit settings (Default all are set to: all)
        $userData->permitSettings()->create([]);

        // Create email notification settings (Default all are set to: false)
        UserNotificationSettings::create([
            'user_id' => $userData->id,
            'type' => NotificationType::EMAIL,
            ...UserNotificationSettings::defaultEmailPreferences(),
        ]);

        // Create push notification settings (Default social apps behavior: enabled, with previews visible)
        UserNotificationSettings::create([
            'user_id' => $userData->id,
            'type' => NotificationType::PUSH,
            ...UserNotificationSettings::defaultPushPreferences(),
        ]);

        // Create security settings (Default all are set to: false)
        $userData->securitySettings()->create([
            '2fa' => false,
            '2fa_type' => F2AType::EMAIL,
            'login_notification' => false,
            'login_notification_type' => NotificationType::EMAIL
        ]);

        $userData->businessAccount()->create([
            'name' => $userData->name,
            'billing_address' => []
        ]);

        return $userData;
    }

    private function generateUniqueWalletNumber()
    {
        do {
            $number = strtoupper(Str::random(16));

            $prefix = config('wallet.wallet_number_prefix');

            if($prefix) {
                $number = "{$prefix}-{$number}";
            }
        }

        while (Wallet::where('wallet_number', $number)->exists());

        return $number;
    }
}
