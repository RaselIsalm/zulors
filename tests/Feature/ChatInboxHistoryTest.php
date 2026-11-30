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

class ChatInboxHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_direct_conversation_without_messages_is_visible_in_inbox(): void
    {
        $sender = $this->createUser('inbox-sender');
        $recipient = $this->createUser('inbox-recipient');
        $recipient->permitSettings()->create([]);
        Sanctum::actingAs($sender);

        $createResponse = $this->postJson('/api/messenger/chats/create', ['user_id' => $recipient->id])
            ->assertOk()
            ->assertJsonPath('data.chat.chat_info.id', $recipient->id);
        $chatId = $createResponse->json('data.chat_id');

        $this->getJson('/api/messenger/chats?type=direct&limit=40')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.chat_id', $chatId)
            ->assertJsonPath('data.0.last_message', null)
            ->assertJsonPath('meta.pagination.has_more', false);
    }

    private function createUser(string $prefix): User
    {
        $username = $prefix . '-' . Str::lower(Str::random(8));

        return User::query()->create([
            'first_name' => 'Inbox',
            'last_name' => 'Tester',
            'username' => $username,
            'caption' => '@' . $username,
            'email' => $username . '@example.com',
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
