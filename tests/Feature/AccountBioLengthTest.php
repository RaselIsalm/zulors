<?php

namespace Tests\Feature;

use App\Enums\User\UserRole;
use App\Enums\User\UserStatus;
use App\Enums\User\UserType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AccountBioLengthTest extends TestCase
{
    use RefreshDatabase;

    public function test_account_settings_accepts_a_bio_longer_than_the_previous_cap(): void
    {
        $user = $this->createUser();
        Sanctum::actingAs($user);
        $bio = str_repeat('A profile bio without a length cap. ', 39) . 'A profile bio without a length cap.';

        $this->putJson('/api/settings/account/update', [
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'username' => $user->username,
            'gender' => 'male',
            'bio' => $bio,
            'website' => '',
            'caption' => '',
        ])
            ->assertOk()
            ->assertJsonPath('data.bio', $bio);

        $this->assertSame($bio, $user->fresh()->bio);
    }

    public function test_onboarding_bio_tip_accepts_a_short_bio(): void
    {
        $user = $this->createUser();
        Sanctum::actingAs($user);

        $this->postJson('/api/tips/bio/update', [
            'bio' => 'Hi',
            'skip' => false,
        ])->assertOk();

        $this->assertSame('Hi', $user->fresh()->bio);
    }

    public function test_account_settings_advertises_no_minimum_bio_length(): void
    {
        Sanctum::actingAs($this->createUser());

        $this->getJson('/api/settings/account/settings')
            ->assertOk()
            ->assertJsonPath('data.validation_rules.bio', []);
    }

    private function createUser(): User
    {
        $username = 'short_bio_' . Str::lower(Str::random(8));

        return User::query()->create([
            'first_name' => 'Bio',
            'last_name' => 'Tester',
            'username' => $username,
            'caption' => '@' . $username,
            'email' => $username . '@example.test',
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
            'verified' => false,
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
    }
}
