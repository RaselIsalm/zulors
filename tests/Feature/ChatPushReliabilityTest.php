<?php

namespace Tests\Feature;

use App\Enums\Chat\ChatType;
use App\Enums\User\UserRole;
use App\Enums\User\UserStatus;
use App\Enums\User\UserType;
use App\Jobs\User\Chat\SendChatPushNotificationJob;
use App\Models\Chat;
use App\Models\User;
use App\Models\UserNotificationSettings;
use App\Notifications\User\Chat\MessageReceivedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ChatPushReliabilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_message_request_broadcasts_and_queues_push_without_calling_firebase_inline(): void
    {
        [$sender, $recipient, $chat] = $this->createDirectChat();
        $this->createPushSettings($recipient);
        Sanctum::actingAs($sender);
        Notification::fake();
        Queue::fake();
        Http::fake();

        $response = $this->postJson('/api/messenger/send', [
            'chat_id' => $chat->chat_id,
            'content' => 'Queued push message',
            'client_uid' => (string) Str::uuid(),
        ])->assertOk();

        $messageId = $response->json('data.id');

        Notification::assertSentToTimes($recipient, MessageReceivedNotification::class, 1);
        Queue::assertPushed(SendChatPushNotificationJob::class, function ($job) use ($messageId, $recipient) {
            return $this->readPrivateProperty($job, 'messageId') === $messageId
                && $this->readPrivateProperty($job, 'recipientId') === $recipient->id;
        });
        Http::assertNothingSent();
    }

    public function test_deleted_interlocutor_does_not_make_chat_endpoint_fail(): void
    {
        [$sender, $recipient, $chat] = $this->createDirectChat();
        Sanctum::actingAs($sender);

        DB::table('chat_participants')
            ->where('chat_id', $chat->id)
            ->where('user_id', $recipient->id)
            ->delete();

        $this->getJson('/api/messenger/chat/' . $chat->chat_id)
            ->assertOk()
            ->assertJsonPath('data.chat_info.name', __('Deleted user'))
            ->assertJsonPath('data.chat_info.id', null);
    }

    private function createDirectChat(): array
    {
        $sender = $this->createUser('push-sender-' . Str::random(6));
        $recipient = $this->createUser('push-recipient-' . Str::random(6));
        $chat = Chat::query()->create([
            'chat_id' => (string) Str::uuid(),
            'type' => ChatType::DIRECT,
            'last_activity' => now(),
        ]);

        $chat->participants()->create([
            'user_id' => $sender->id,
            'last_read_message_id' => 0,
            'metadata' => ['color' => '#111111'],
            'joined_at' => now(),
        ]);
        $chat->participants()->create([
            'user_id' => $recipient->id,
            'last_read_message_id' => 0,
            'metadata' => ['color' => '#4f46e5'],
            'joined_at' => now(),
        ]);

        return [$sender, $recipient, $chat];
    }

    private function createUser(string $username): User
    {
        return User::query()->create([
            'first_name' => 'Test',
            'last_name' => 'User',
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

    private function createPushSettings(User $user): void
    {
        UserNotificationSettings::query()->create([
            'user_id' => $user->id,
            'type' => 'push',
            'direct_messages' => true,
            'show_message_preview' => true,
            'reactions' => true,
            'comments' => true,
            'shared_posts' => true,
            'followers' => true,
            'follow_request' => true,
            'mentions' => true,
        ]);
    }

    private function readPrivateProperty(object $object, string $property): mixed
    {
        $reflection = new \ReflectionProperty($object, $property);

        return $reflection->getValue($object);
    }
}
