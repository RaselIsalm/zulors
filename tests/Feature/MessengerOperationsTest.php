<?php

namespace Tests\Feature;

use App\Models\{Chat, ChatChange, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Hash, Queue};
use Tests\Concerns\CreatesMessengerFixtures;
use Tests\TestCase;

class MessengerOperationsTest extends TestCase
{
    use RefreshDatabase, CreatesMessengerFixtures;

    public function test_qa_fixture_is_private_idempotent_and_never_prints_credentials(): void
    {
        Queue::fake();
        $path = sys_get_temp_dir().'/zulors-messenger-qa-'.bin2hex(random_bytes(8)).'.json';
        config(['chat.qa_fixture_path' => $path]);
        try {
            $this->artisan('messenger:qa-fixture')->assertSuccessful();
            $this->assertSame(0, User::count());
            $this->artisan('messenger:qa-fixture', ['--create' => true])->assertSuccessful();
            $fixture = json_decode(file_get_contents($path), true);
            $this->assertSame(3, User::count());
            $this->assertSame(3, Chat::count());
            $this->assertSame(0600, fileperms($path) & 0777);
            foreach ($fixture['accounts'] as $actor) {
                $this->assertTrue(Hash::check($actor['password'], User::findOrFail($actor['id'])->getAuthPassword()));
            }
            $group = Chat::where('chat_id', $fixture['chats']['group'])->firstOrFail();
            $this->assertSame('hidden', $group->group->visibility->value);
            $this->assertSame('request', $group->group->privacy->value);
            $this->assertFalse($group->isParticipant($fixture['accounts']['outsider']['id']));
            $this->artisan('messenger:qa-fixture', ['--create' => true])->assertSuccessful();
            $this->assertSame(3, User::count());
        } finally { if (is_file($path)) unlink($path); }
    }

    public function test_repeated_delete_for_me_records_one_viewer_tombstone(): void
    {
        [$owner, , $chat] = $this->messengerConversation();
        $id = $this->messengerSend($chat)->assertOk()->json('data.id');
        $this->deleteJson('/api/messenger/chat/message/delete', ['message_id' => $id])->assertOk();
        $this->deleteJson('/api/messenger/chat/message/delete', ['message_id' => $id])->assertOk();
        $this->assertDatabaseCount('hidden_messages', 1);
        $this->assertSame(1, ChatChange::where('kind', 'chat.messages.hidden')->count());
        $this->artisan('messenger:health', ['--json' => true])->assertSuccessful();
    }

    public function test_signed_notification_reply_obeys_blocks_and_is_idempotent(): void
    {
        [$owner, $recipient, $chat] = $this->messengerConversation();
        $token = app(\App\Services\Notifications\NotificationActionTokenService::class)->make($owner->id, $chat->chat_id, ['reply']);
        $body = ['token' => $token, 'content' => 'Reply from notification'];
        $this->postJson('/api/push-actions/reply', $body)->assertOk();
        $this->postJson('/api/push-actions/reply', $body)->assertOk();
        $this->assertSame(1, $chat->messages()->count());
        $this->assertSame(0, (int) $chat->participants()->where('user_id', $owner->id)->value('last_read_message_id'));
        \App\Models\Block::create(['blocker_id' => $recipient->id, 'blocked_id' => $owner->id]);
        $other = app(\App\Services\Notifications\NotificationActionTokenService::class)->make($owner->id, $chat->chat_id, ['reply']);
        $this->postJson('/api/push-actions/reply', ['token' => $other, 'content' => 'Blocked reply'])->assertForbidden();
        $this->assertSame(1, $chat->messages()->count());
    }

    public function test_signed_read_marks_only_the_message_in_the_notification(): void
    {
        [$owner, $recipient, $chat] = $this->messengerConversation();
        $first = $this->messengerSend($chat, 'Visible in notification')->assertOk()->json('data.id');
        $token = app(\App\Services\Notifications\NotificationActionTokenService::class)->make($recipient->id, $chat->chat_id, ['read'], $first);
        $this->messengerSend($chat, 'Arrived after notification')->assertOk();
        $this->postJson('/api/push-actions/read', ['token' => $token])->assertOk();
        $this->assertSame($first, (int) $chat->participants()->where('user_id', $recipient->id)->value('last_read_message_id'));
    }
}
