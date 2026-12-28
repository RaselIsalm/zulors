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

    public function test_message_request_journals_delivery_without_calling_firebase_inline(): void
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

        Notification::assertNothingSent();
        $change = \App\Models\ChatChange::where('message_id', $messageId)->firstOrFail();
        (new \App\Jobs\User\Chat\DeliverChatChange($change->id))->handle(app(\App\Services\Chat\ChatChangeJournal::class));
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

    public function test_successful_devices_are_not_sent_again_when_another_device_retries(): void
    {
        [$sender, $recipient, $chat] = $this->createDirectChat();
        $this->createPushSettings($recipient);
        config(['notifications.push.enabled' => true]);
        \Illuminate\Support\Facades\Cache::flush();
        $message = $chat->messages()->create([
            'chat_uuid' => $chat->chat_id, 'user_id' => $sender->id,
            'participant_id' => $chat->participants()->where('user_id', $sender->id)->value('id'),
            'content' => 'Retry exactly the failed device', 'text_language' => 'en',
        ]);
        foreach(['first', 'second'] as $device) {
            $recipient->pushTokens()->create([
                'token' => $device, 'token_hash' => hash('sha256', $device),
                'provider' => 'fcm', 'platform' => 'android',
            ]);
        }
        $calls = [];
        $service = \Mockery::mock(\App\Services\Notifications\FirebaseCloudMessagingService::class);
        $service->shouldReceive('sendToToken')->andReturnUsing(function ($token) use (&$calls) {
            $calls[] = $token->token;
            if($token->token === 'second' && count($calls) === 2) {
                throw new \RuntimeException('Temporary Firebase outage');
            }
            return true;
        });
        $job = new SendChatPushNotificationJob($message->id, $recipient->id);
        $payloads = app(\App\Services\Notifications\PushNotificationPayloadFactory::class);
        try {
            $job->handle($service, $payloads);
            $this->fail('A temporary outage must cause a retry.');
        } catch(\RuntimeException $exception) {
            $this->assertSame('Temporary Firebase outage', $exception->getMessage());
        }
        $job->handle($service, $payloads);
        $job->handle($service, $payloads);
        $this->assertSame(['first', 'second', 'second'], $calls);
    }

    public function test_push_job_respects_muted_chat_and_disabled_settings(): void
    {
        [$sender, $recipient, $chat] = $this->createDirectChat();
        $this->createPushSettings($recipient);
        config(['notifications.push.enabled' => true]);
        $message = $chat->messages()->create([
            'chat_uuid' => $chat->chat_id, 'user_id' => $sender->id,
            'participant_id' => $chat->participants()->where('user_id', $sender->id)->value('id'),
            'content' => 'Private message', 'text_language' => 'en',
        ]);
        $service = \Mockery::mock(\App\Services\Notifications\FirebaseCloudMessagingService::class);
        $service->shouldNotReceive('sendToToken');
        $recipient->pushNotificationSettings()->update(['direct_messages' => false]);
        $job = new SendChatPushNotificationJob($message->id, $recipient->id);
        $payloads = app(\App\Services\Notifications\PushNotificationPayloadFactory::class);
        $job->handle($service, $payloads);
        $recipient->pushNotificationSettings()->update(['direct_messages' => true]);
        $chat->participants()->where('user_id', $recipient->id)->update(['notifications_muted_until' => now()->addHour()]);
        $job->handle($service, $payloads);
        $this->addToAssertionCount(1);
    }

    public function test_profile_chat_create_reuses_the_existing_thread(): void
    {
        [$sender, $recipient, $chat] = $this->createDirectChat();
        Sanctum::actingAs($sender);
        $this->postJson('/api/messenger/chats/create', ['user_id' => $recipient->id])
            ->assertOk()->assertJsonPath('data.chat_id', $chat->chat_id);
        $this->postJson('/api/messenger/chats/create', ['user_id' => $recipient->id])
            ->assertOk()->assertJsonPath('data.chat_id', $chat->chat_id);
        $this->assertSame(1, Chat::count());
    }

    public function test_logout_revokes_only_the_device_registered_to_this_session(): void
    {
        [$sender] = $this->createDirectChat();
        foreach(['current-device', 'other-device'] as $value) {
            $sender->pushTokens()->create([
                'token' => $value, 'token_hash' => hash('sha256', $value),
                'platform' => 'android', 'provider' => 'fcm',
            ]);
        }
        $this->actingAs($sender, 'web')
            ->withSession(['push_token_hash' => hash('sha256', 'current-device')])
            ->postJson('/api/auth/logout')->assertOk();
        $this->assertNotNull($sender->pushTokens()->where('token_hash', hash('sha256', 'current-device'))->first()->revoked_at);
        $this->assertNull($sender->pushTokens()->where('token_hash', hash('sha256', 'other-device'))->first()->revoked_at);
    }

    public function test_send_is_durable_when_legacy_notification_transport_is_unavailable(): void
    {
        [$sender, $recipient, $chat] = $this->createDirectChat();
        Sanctum::actingAs($sender);
        Queue::fake();
        Notification::shouldReceive('send')->andThrow(new \RuntimeException('Broadcast is offline'));
        $this->postJson('/api/messenger/send', [
            'chat_id' => $chat->chat_id, 'content' => 'Queue independently',
        ])->assertOk();
        $this->assertSame(1, \App\Models\ChatChange::where('kind', 'chat.message.received')->count());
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
