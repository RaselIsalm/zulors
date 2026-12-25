<?php

namespace App\Models;

use App\Enums\User\UserRole;
use App\Enums\User\UserType;
use App\Enums\User\UserStatus;
use App\Support\DateFormatter;
use App\Database\Configs\Table;
use App\Enums\NotificationType;
use Laravel\Sanctum\HasApiTokens;
use App\Services\World\WorldService;
use Illuminate\Notifications\Notifiable;
use App\Models\Traits\User\FetchesDrafts;
use App\Support\Casts\ModelTimestampCast;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use App\Models\Traits\Pagination\SupportsManualPagination;

class User extends Authenticatable
{
    use FetchesDrafts,
        SupportsManualPagination,
        Notifiable,
        HasApiTokens,
        Notifiable,
        HasFactory;

    public $table = Table::USERS;

    public static $snakeAttributes = true;

    protected $guarded = [];

    protected $attributes = [
        'bio' => '',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'verified' => 'boolean',
            'tips' => 'array',
            'status' => UserStatus::class,
            'role' => UserRole::class,
            'auto_test_reactions_per_post' => 'integer',
            'verified_at' => ModelTimestampCast::class,
            'type' => UserType::class
        ];
    }

    protected $hidden = [
        'password',
        'remember_token',
        'auto_test_reactions_per_post',
    ];

    public function getCreatedAt()
    {
        return new DateFormatter($this->created_at);
    }

    public function getLastActive()
    {
        return new DateFormatter($this->last_active);
    }

    public function notifications()
    {
        return $this->morphMany(Notification::class, 'notifiable', 'notifiable_type', 'notifiable_id', 'id');
    }

    public function getUnreadNotificationsCount()
    {
        return $this->unreadNotifications()->count();
    }

    public function story()
    {
        return $this->hasOne(Story::class, 'user_id', 'id');
    }

    public function mutes()
    {
        return $this->hasMany(Mute::class, 'muter_id', 'id');
    }

    public function groups()
    {
        return $this->hasMany(Group::class, 'user_id', 'id');
    }

    public function payments()
    {
        return $this->hasMany(Payment::class, 'user_id', 'id');
    }

    public function linkedAccounts()
    {
        return $this->hasMany(User::class, 'owner_account_id', 'id');
    }

    public function masterAccount()
    {
        return $this->belongsTo(User::class, 'owner_account_id', 'id');
    }

    public function products()
    {
        return $this->hasMany(Product::class, 'user_id', 'id');
    }

    public function jobListings()
    {
        return $this->hasMany(JobListing::class, 'user_id', 'id');
    }

    public function advertising()
    {
        return $this->hasMany(Ad::class, 'user_id', 'id');
    }

    public function reports()
    {
        return $this->morphMany(Report::class, 'reportable', 'reportable_type', 'reportable_id', 'id');
    }

    public function interestScores()
    {
        return $this->hasMany(UserInterestScore::class, 'user_id', 'id');
    }

    public function adInterestScores()
    {
        return $this->hasMany(UserAdInterestScore::class, 'user_id', 'id');
    }

    public function adPreference()
    {
        return $this->hasOne(UserAdPreference::class, 'user_id', 'id');
    }

    public function safetyScore()
    {
        return $this->hasOne(UserSafetyScore::class, 'user_id', 'id');
    }

    public function pins()
    {
        return $this->hasMany(Pin::class, 'user_id', 'id');
    }

    public function socialLinks()
    {
        return $this->morphMany(SocialLink::class, 'linkable', 'linkable_type', 'linkable_id', 'id')
            ->whereIn('platform', array_column(social_links(), 'platform'));
    }

    public function followers()
    {
        return $this->hasMany(Follow::class, 'following_id', 'id')->with('follower');
    }

    public function privacySettings()
    {
        return $this->hasOne(UserPrivacySettings::class, 'user_id', 'id');
    }

    public function permitSettings()
    {
        return $this->hasOne(UserPermitSettings::class, 'user_id', 'id');
    }

    public function emailNotificationSettings()
    {
        return $this->hasOne(UserNotificationSettings::class, 'user_id', 'id')
            ->where('type', NotificationType::EMAIL)
            ->withDefault(function (UserNotificationSettings $settings, self $user) {
                $settings->forceFill(array_merge([
                    'user_id' => $user->id,
                    'type' => NotificationType::EMAIL,
                ], UserNotificationSettings::defaultEmailPreferences()));
            });
    }

    public function pushNotificationSettings()
    {
        return $this->hasOne(UserNotificationSettings::class, 'user_id', 'id')
            ->where('type', NotificationType::PUSH)
            ->withDefault(function (UserNotificationSettings $settings, self $user) {
                $settings->forceFill(array_merge([
                    'user_id' => $user->id,
                    'type' => NotificationType::PUSH,
                ], UserNotificationSettings::defaultPushPreferences()));
            });
    }

    public function resolveEmailNotificationSettings(): UserNotificationSettings
    {
        return $this->emailNotificationSettings()->firstOrCreate([
            'type' => NotificationType::EMAIL,
        ], UserNotificationSettings::defaultEmailPreferences());
    }

    public function resolvePushNotificationSettings(): UserNotificationSettings
    {
        return $this->pushNotificationSettings()->firstOrCreate([
            'type' => NotificationType::PUSH,
        ], UserNotificationSettings::defaultPushPreferences());
    }

    public function pushTokens()
    {
        return $this->hasMany(UserPushToken::class, 'user_id', 'id');
    }

    public function securitySettings()
    {
        return $this->hasOne(UserSecuritySettings::class, 'user_id', 'id');
    }

    public function followings()
    {
        return $this->hasMany(Follow::class, 'follower_id', 'id')->with('following');
    }

    public function creatorPayoutAccount()
    {
        return $this->hasOne(CreatorPayoutAccount::class, 'creator_id', 'id');
    }

    public function cashouts()
    {
        return $this->hasMany(Cashout::class, 'user_id', 'id');
    }

    public function scopeReader($query)
    {
        return $query->where('type', UserType::READER);
    }

    public function scopeAuthor($query)
    {
        return $query->where('type', UserType::AUTHOR);
    }

    public function scopeExcludeSelf($query)
    {
        return $query->where('id', '!=', me()->id);
    }

    public function scopeActive($query)
    {
        return $query->where('status', UserStatus::ACTIVE);
    }

    public function scopeOnboarded($query)
    {
        return $query->whereNot('status', UserStatus::ONBOARDING);
    }

    public function requiresOnboarding(): bool
    {
        return $this->status === UserStatus::ONBOARDING;
    }

    public function scopeActiveByUsername($query, $username)
    {
        return $query->active()->where('username', $username);
    }

    public function scopeActiveById($query, $id)
    {
        return $query->active()->where('id', $id);
    }

    public function getCaption()
    {
        if(empty($this->caption)) {
            return "@{$this->username}";
        }

        return $this->caption;
    }

    public function getNameAttribute()
    {
        return $this->first_name . ' ' . $this->last_name;
    }

    public function getCountryNameAttribute()
    {
        if($this->country === null) {
            return "";
        }

        return (new WorldService)->getCountryName($this->country);
    }

    public function getBirthDateAttribute()
    {
        if (
            ! is_numeric($this->birth_day)
            || ! is_numeric($this->birth_month)
            || ! is_numeric($this->birth_year)
        ) {
            return null;
        }

        $day = (int) $this->birth_day;
        $month = (int) $this->birth_month;
        $year = (int) $this->birth_year;

        if (! checkdate($month, $day, $year)) {
            return null;
        }

        $monthName = __('labels.months.' . str_pad((string) $month, 2, '0', STR_PAD_LEFT));

        return "{$day} {$monthName}, {$year}";
    }

    public function getHasTipsAttribute()
    {
        return empty($this->tips) != true;
    }

    public function hasDefaultAvatar()
    {
        return $this->avatar == config('user.avatar');
    }

    public function hasDefaultCover()
    {
        return $this->cover == config('user.cover');
    }

    public function hasCustomAvatar()
    {
        return ! empty($this->avatar) && ! $this->hasDefaultAvatar();
    }

    public function hasCustomCover()
    {
        return ! empty($this->cover) && ! $this->hasDefaultCover();
    }

    public function getAvatarUrlAttribute()
    {
        if (! $this->hasCustomAvatar()) {
            return asset(config('user.avatar'));
        }

        return storage_url($this->avatar, $this->avatar_disk ?: static_storage_disk());
    }

    public function getCoverUrlAttribute()
    {
        if (! $this->hasCustomCover()) {
            return asset(config('user.cover'));
        }

        return storage_url($this->cover, $this->cover_disk ?: static_storage_disk());
    }

    public function getProfileUrlAttribute()
    {
        return url("@{$this->username}");
    }

    public function socialAccounts()
    {
        return $this->hasMany(SocialAccount::class, 'user_id', 'id');
    }

    public function posts()
    {
        return $this->hasMany(Post::class, 'user_id', 'id');
    }

    public function authorshipRequest()
    {
        return $this->hasOne(AuthorshipRequest::class, 'user_id', 'id');
    }

    public function devices()
    {
        return $this->hasMany(Device::class, 'user_id', 'id');
    }

    public function isAdmin()
    {
        return $this->role === UserRole::ADMIN;
    }

    public function canUseAutoTestReactions(): bool
    {
        return $this->status === UserStatus::ACTIVE && ($this->isAdmin() || $this->isRoot());
    }

    public function scopeActiveTestAccounts($query)
    {
        return $query->active()->whereRaw('LOWER(email) LIKE ?', ['%.test']);
    }

    public function isRoot()
    {
        return $this->role === UserRole::ROOT;
    }

    public function isAuthor()
    {
        return $this->type === UserType::AUTHOR;
    }

    public function isOnline()
    {
        return $this->getLastActive()->isGt(now()->subMinutes(config('user.online_interval_in_minutes')));
    }

    public function decrementValue(string $columnName, int $value = 1)
    {
        $columnNewValue = ($this->$columnName - $value);

        $this->update([
            $columnName => ($columnNewValue > 0) ? $columnNewValue : 0
        ]);
    }

    public function wallet()
    {
        return $this->hasOne(Wallet::class, 'user_id', 'id');
    }

    public function adRewardAccounts()
    {
        return $this->hasMany(AdRewardAccount::class, 'user_id', 'id');
    }

    public function adRewardTransactions()
    {
        return $this->hasMany(AdRewardTransaction::class, 'user_id', 'id');
    }

    public function businessAccount()
    {
        return $this->hasOne(BusinessAccount::class, 'user_id', 'id');
    }

    public function isMasterAccount()
    {
        return empty($this->owner_account_id);
    }

    public function isVerified()
    {
        return $this->verified;
    }
}
