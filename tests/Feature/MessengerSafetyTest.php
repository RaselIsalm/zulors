<?php

namespace Tests\Feature;

use App\Enums\User\PrivacyPermit;
use App\Models\Block;
use App\Models\Message;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesMessengerFixtures;
use Tests\TestCase;

class MessengerSafetyTest extends TestCase
{
    public function test_typing_uses_authenticated_identity_and_denies_outsiders_and_blocks(): void
    {
        [$owner, $recipient, $chat] = $this->messengerConversation();
        \Illuminate\Support\Facades\Event::fake([\App\Events\User\Chat\ChatTypingEvent::class]);
        $body = ['data' => ['is_typing' => true, 'session_id' => 'qa-session', 'user' => ['id' => $recipient->id, 'name' => 'Forged']]];
        $this->postJson('/api/messenger/chat/'.$chat->chat_id.'/typing', $body)->assertOk();
        \Illuminate\Support\Facades\Event::assertDispatched(\App\Events\User\Chat\ChatTypingEvent::class, fn ($event) =>
            $event->broadcastWith()['data']['user']['id'] === $owner->id);
        \Laravel\Sanctum\Sanctum::actingAs($this->messengerUser('outsider'));
        $this->postJson('/api/messenger/chat/'.$chat->chat_id.'/typing', $body)->assertNotFound();
        \Laravel\Sanctum\Sanctum::actingAs($owner);
        \App\Models\Block::create(['blocker_id' => $recipient->id, 'blocked_id' => $owner->id]);
        $this->postJson('/api/messenger/chat/'.$chat->chat_id.'/typing', $body)->assertForbidden();
    }

    use RefreshDatabase, CreatesMessengerFixtures;

    public function test_text_message_type_from_the_web_outbox_is_accepted(): void
    {
        [$owner, $member, $chat] = $this->messengerConversation();
        $this->messengerSend($chat, 'Explicit text type', ['message_type' => 'text', 'expected_actor_id' => $owner->id])
            ->assertOk()->assertJsonPath('data.type', 'text');
    }

    public function test_message_time_is_machine_readable_and_locale_independent(): void
    {
        [$owner, $member, $chat] = $this->messengerConversation();
        app()->setLocale('bn');
        $before = now()->getTimestamp();
        $iso = $this->messengerSend($chat)->assertOk()->json('data.date.iso');
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?Z$/', $iso);
        $instant = \Carbon\Carbon::parse($iso)->getTimestamp();
        $this->assertGreaterThanOrEqual($before, $instant);
        $this->assertLessThanOrEqual(now()->getTimestamp(), $instant);
    }

    public function test_legacy_default_text_uid_can_retry_with_explicit_text_type(): void
    {
        [$owner, $member, $chat] = $this->messengerConversation();
        $uid = (string) \Illuminate\Support\Str::uuid();
        $id = $this->messengerSend($chat, 'Retained legacy send', ['client_uid' => $uid])->assertOk()->json('data.id');
        $this->messengerSend($chat, 'Retained legacy send', ['client_uid' => $uid, 'message_type' => 'text'])
            ->assertOk()->assertJsonPath('data.id', $id);
        $this->messengerSend($chat, 'Different content', ['client_uid' => $uid, 'message_type' => 'text'])->assertStatus(409);
        $this->assertSame(1, $chat->messages()->count());
    }

    public function test_existing_text_and_launcher_sends_recheck_block_and_actor(): void
    {
        [$owner, $member, $chat] = $this->messengerConversation();
        $this->messengerSend($chat, 'Wrong actor', ['expected_actor_id' => $member->id])->assertStatus(409);
        Block::create(['blocker_id' => $member->id, 'blocked_id' => $owner->id]);
        $this->messengerSend($chat)->assertForbidden();
        $this->postJson('/api/messenger/chats/launcher-send', ['chat_id' => $chat->chat_id, 'content' => 'Blocked'])->assertForbidden();
        $this->assertSame(0, $chat->messages()->count());
    }

    public function test_existing_conversation_respects_updated_recipient_permissions(): void
    {
        [$owner, $member, $chat] = $this->messengerConversation();
        $member->permitSettings()->update(['direct_messages' => PrivacyPermit::NOBODY]);
        $this->messengerSend($chat)->assertForbidden();
    }

    public function test_reaction_requires_membership_and_visible_message(): void
    {
        [$owner, $member, $chat] = $this->messengerConversation();
        $id = $this->messengerSend($chat)->assertOk()->json('data.id');
        Sanctum::actingAs($this->messengerUser('outsider'));
        $this->postJson('/api/messenger/chat/message/add-reaction', ['message_id' => $id, 'unified_id' => '1f44d'])->assertNotFound();
        Sanctum::actingAs($member);
        $this->deleteJson('/api/messenger/chat/message/delete', ['message_id' => $id])->assertOk();
        $this->postJson('/api/messenger/chat/message/add-reaction', ['message_id' => $id, 'unified_id' => '1f44d'])->assertNotFound();
    }

    public function test_leaving_group_preserves_messages_and_other_members_replies(): void
    {
        [$owner, $member, $chat] = $this->messengerConversation(true);
        Sanctum::actingAs($member);
        $parent = $this->messengerSend($chat, 'Member message')->assertOk()->json('data.id');
        Sanctum::actingAs($owner);
        $reply = $this->messengerSend($chat, 'Owner reply', ['parent_id' => $parent])->assertOk()->json('data.id');
        Sanctum::actingAs($member);
        $this->postJson('/api/messenger/groups/leave', ['chat_id' => $chat->chat_id])->assertOk();
        $this->assertSame(2, $chat->messages()->count());
        $this->assertNull(Message::findOrFail($parent)->participant_id);
        $this->assertSame($parent, Message::findOrFail($reply)->parent_id);
        $this->getJson('/api/messenger/chat/'.$chat->chat_id.'/messages')->assertNotFound();
        Sanctum::actingAs($owner);
        $this->getJson('/api/messenger/chat/'.$chat->chat_id.'/messages')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_hard_deleted_parent_does_not_delete_a_reply(): void
    {
        [$owner, $member, $chat] = $this->messengerConversation(true);
        $parent = $this->messengerSend($chat)->assertOk()->json('data.id');
        $reply = $this->messengerSend($chat, 'Reply survives', ['parent_id' => $parent])->assertOk()->json('data.id');
        Message::findOrFail($parent)->delete();
        $this->assertNull(Message::findOrFail($reply)->parent_id);
    }

    public function test_hidden_parent_does_not_return_in_reply_snapshots_after_reload(): void
    {
        [$owner, $member, $chat] = $this->messengerConversation();
        $parent = $this->messengerSend($chat, 'Parent hidden by owner')->assertOk()->json('data.id');
        $reply = $this->messengerSend($chat, 'Retained reply', ['parent_id' => $parent])->assertOk()->json('data.id');
        $this->deleteJson('/api/messenger/chat/message/delete', ['message_id' => $parent])->assertOk();
        $this->getJson('/api/messenger/chat/'.$chat->chat_id.'/messages')
            ->assertOk()->assertJsonPath('data.0.id', $reply)->assertJsonPath('data.0.relations.parent', null);
        Sanctum::actingAs($member);
        $rows = $this->getJson('/api/messenger/chat/'.$chat->chat_id.'/messages')->assertOk()->json('data');
        $visibleReply = collect($rows)->firstWhere('id', $reply);
        $this->assertSame($parent, $visibleReply['relations']['parent']['id']);
    }

    public function test_delete_for_me_keeps_shared_preview_and_unknown_message_is_not_found(): void
    {
        [$owner, $member, $chat] = $this->messengerConversation();
        $id = $this->messengerSend($chat)->assertOk()->json('data.id');
        Message::findOrFail($id)->linkSnapshot()->create(['url' => 'https://example.test', 'metadata' => []]);
        $this->deleteJson('/api/messenger/chat/message/delete', ['message_id' => $id])->assertOk();
        $this->assertTrue(Message::findOrFail($id)->linkSnapshot()->exists());
        Sanctum::actingAs($member);
        $this->getJson('/api/messenger/chat/'.$chat->chat_id.'/messages')->assertOk()->assertJsonPath('data.0.relations.link_snapshot.url', 'https://example.test');
        $this->deleteJson('/api/messenger/chat/message/delete', ['message_id' => 99999999])->assertNotFound();
    }
}
