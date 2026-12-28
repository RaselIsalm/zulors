<?php

namespace Tests\Feature;

use App\Enums\User\UserRole;
use App\Enums\User\UserStatus;
use App\Enums\User\UserType;
use App\Models\Chat;
use App\Models\HiddenChat;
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

    public function test_starting_a_hidden_direct_conversation_reopens_it(): void
    {
        $sender = $this->createUser('hidden-chat-sender');
        $recipient = $this->createUser('hidden-chat-recipient');
        $recipient->permitSettings()->create([]);
        Sanctum::actingAs($sender);

        $chatId = $this->postJson('/api/messenger/chats/create', ['user_id' => $recipient->id])
            ->assertOk()
            ->json('data.chat_id');
        $chat = Chat::where('chat_id', $chatId)->firstOrFail();

        $this->deleteJson('/api/messenger/chat/' . $chatId . '/delete')->assertOk();
        $this->assertDatabaseHas((new HiddenChat())->getTable(), [
            'chat_id' => $chat->id,
            'user_id' => $sender->id,
        ]);

        $reopenedChatId = $this->postJson('/api/messenger/chats/create', ['user_id' => $recipient->id])
            ->assertOk()
            ->json('data.chat_id');

        $this->assertSame($chatId, $reopenedChatId);
        $this->assertDatabaseMissing((new HiddenChat())->getTable(), [
            'chat_id' => $chat->id,
            'user_id' => $sender->id,
        ]);
        $this->getJson('/api/messenger/chat/' . $chatId)
            ->assertOk()
            ->assertJsonPath('data.chat_id', $chatId);
    }

    public function test_chat_messages_can_be_loaded_around_a_notification_target(): void
    {
        [$sender, $recipient, $chatId] = $this->createDirectConversation('around-message');
        $messageIds = [];

        for($index = 1; $index <= 5; $index++) {
            $this->postJson('/api/messenger/send', [
                'chat_id' => $chatId,
                'content' => 'Test message ' . $index,
                'client_uid' => (string) Str::uuid(),
            ])->assertOk();

            $messageIds[] = Chat::where('chat_id', $chatId)->firstOrFail()->messages()->latest('id')->value('id');
        }

        $targetMessageId = $messageIds[2];

        $this->getJson('/api/messenger/chat/' . $chatId . '/messages?around_message_id=' . $targetMessageId)
            ->assertOk()
            ->assertJsonPath('meta.pagination.target_message_id', $targetMessageId)
            ->assertJsonPath('data.2.id', $targetMessageId);
    }

    public function test_message_and_participant_avatars_use_the_uploaded_avatars_storage_disk(): void
    {
        [$sender, $recipient, $chatId] = $this->createDirectConversation('message-avatar');
        $avatarPath = 'uploads/users/avatars/message-avatar.webp';
        config(['filesystems.static_storage_disk' => 'public']);
        $sender->update(['avatar' => $avatarPath, 'avatar_disk' => 'local']);
        $expectedAvatarUrl = storage_url($avatarPath, 'local');
        $this->assertNotSame(storage_url($avatarPath, 'public'), $expectedAvatarUrl);

        $this->postJson('/api/messenger/send', [
            'chat_id' => $chatId,
            'content' => 'Avatar storage regression',
            'client_uid' => (string) Str::uuid(),
        ])->assertOk()->assertJsonPath('data.relations.user.avatar_url', $expectedAvatarUrl);

        Sanctum::actingAs($recipient);
        $this->getJson('/api/messenger/chat/' . $chatId . '/messages')
            ->assertOk()
            ->assertJsonPath('data.0.relations.user.avatar_url', $expectedAvatarUrl);
        $this->getJson('/api/messenger/chat/' . $chatId . '/participants')
            ->assertOk()
            ->assertJsonPath('data.0.relations.user.avatar_url', $expectedAvatarUrl);
    }

    public function test_direct_chat_supports_mute_and_delivery_receipts(): void
    {
        [$sender, $recipient, $chatId] = $this->createDirectConversation('chat-controls');
        $this->postJson('/api/messenger/send', [
            'chat_id' => $chatId,
            'content' => 'Delivered message',
            'client_uid' => (string) Str::uuid(),
        ])->assertOk();

        $chat = Chat::where('chat_id', $chatId)->firstOrFail();
        $messageId = $chat->messages()->latest('id')->value('id');

        $this->postJson('/api/messenger/chat/' . $chatId . '/mute', ['duration_minutes' => 60])
            ->assertOk()
            ->assertJsonPath('data.chat_id', $chatId);

        $this->assertTrue($chat->participants()->where('user_id', $sender->id)->firstOrFail()->notifications_muted_until->isFuture());

        $this->deleteJson('/api/messenger/chat/' . $chatId . '/mute')->assertOk();
        $this->assertNull($chat->participants()->where('user_id', $sender->id)->firstOrFail()->fresh()->notifications_muted_until);

        Sanctum::actingAs($recipient);
        $this->postJson('/api/messenger/chat/' . $chatId . '/delivered', ['message_id' => $messageId])
            ->assertOk()
            ->assertJsonPath('data.last_delivered_message_id', $messageId);

        $this->assertSame((int) $messageId, (int) $chat->participants()->where('user_id', $recipient->id)->firstOrFail()->fresh()->last_delivered_message_id);
    }

    private function createDirectConversation(string $prefix): array
    {
        $sender = $this->createUser($prefix . '-sender');
        $recipient = $this->createUser($prefix . '-recipient');
        $recipient->permitSettings()->create([]);
        Sanctum::actingAs($sender);

        $response = $this->postJson('/api/messenger/chats/create', ['user_id' => $recipient->id])
            ->assertOk();

        return [$sender, $recipient, $response->json('data.chat_id')];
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
