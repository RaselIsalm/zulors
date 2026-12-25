<?php

namespace Tests\Feature;

use App\Enums\User\UserRole;
use App\Enums\User\UserStatus;
use App\Enums\User\UserType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PersonalInfoSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_personal_info_returns_null_for_an_unset_birthdate(): void
    {
        $user = $this->createUser('personal-info-empty-birthdate');

        $this->actingAs($user)
            ->getJson('/api/settings/personal/settings')
            ->assertOk()
            ->assertJsonPath('data.birth_date', null);
    }

    public function test_personal_info_returns_null_for_an_invalid_stored_birthdate(): void
    {
        $user = $this->createUser('personal-info-invalid-birthdate');
        $user->forceFill([
            'birth_day' => '31',
            'birth_month' => '02',
            'birth_year' => '2000',
        ])->save();

        $this->actingAs($user)
            ->getJson('/api/settings/personal/settings')
            ->assertOk()
            ->assertJsonPath('data.birth_date', null);
    }

    public function test_birthdate_settings_rejects_an_impossible_calendar_date(): void
    {
        $user = $this->createUser('personal-info-rejects-invalid-date');

        $this->actingAs($user)
            ->putJson('/api/settings/personal/birthdate/update', [
                'birth_date' => [
                    'day' => '31',
                    'month' => '02',
                    'year' => '2000',
                ],
                'birthdate_privacy' => false,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('birth_date.day');

        $this->assertNull($user->fresh()->birth_day);
        $this->assertNull($user->fresh()->birth_month);
        $this->assertNull($user->fresh()->birth_year);
    }

    public function test_birthdate_settings_accepts_and_persists_a_valid_leap_day(): void
    {
        $user = $this->createUser('personal-info-valid-leap-day');

        $this->actingAs($user)
            ->putJson('/api/settings/personal/birthdate/update', [
                'birth_date' => [
                    'day' => '29',
                    'month' => '02',
                    'year' => '2000',
                ],
                'birthdate_privacy' => true,
            ])
            ->assertOk();

        $this->assertSame('29', $user->fresh()->birth_day);
        $this->assertSame('02', $user->fresh()->birth_month);
        $this->assertSame('2000', $user->fresh()->birth_year);
        $this->assertTrue((bool) $user->fresh()->privacySettings->birthdate_privacy);
    }

    private function createUser(string $username): User
    {
        $user = User::query()->create([
            'first_name' => 'Settings',
            'last_name' => 'Tester',
            'username' => $username,
            'caption' => "@{$username}",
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
            'verified' => false,
            'tips' => [],
            'email_verified_at' => now(),
            'password' => Hash::make('password'),
            'role' => UserRole::USER,
            'theme' => 'light',
            'status' => UserStatus::ACTIVE,
            'type' => UserType::AUTHOR,
        ]);

        $user->privacySettings()->create([]);

        return $user;
    }
}
