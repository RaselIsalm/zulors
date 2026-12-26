<?php

namespace Tests\Feature;

use App\Models\ChatChange;
use App\Jobs\User\Chat\DeliverChatChange;
use App\Services\Chat\ChatChangeJournal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Event, Queue};
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesMessengerFixtures;
use Tests\TestCase;

class MessengerSyncTest extends TestCase
{
    use RefreshDatabase, CreatesMessengerFixtures;

    public function test_send_journal_is_idempotent_and_worker_rechecks_membership(): void
    {
        [$owner, $member, $chat] = $this->messengerConversation(true);
        Queue::fake();
        $uid = (string) \Illuminate\Support\Str::uuid();
        $first = $this->messengerSend($chat, 'Durable', ['client_uid' => $uid])->assertOk();
        $this->messengerSend($chat, 'Durable', ['client_uid' => $uid])->assertOk();
        $this->assertSame(1, ChatChange::count());
        $change = ChatChange::firstOrFail();
        $this->assertSame($first->json('data.id'), $change->message_id);
        $chat->participants()->where('user_id', $member->id)->delete();
        Event::fake([\App\Events\User\Chat\ChatChangedEvent::class]);
        (new DeliverChatChange($change->id))->handle(app(ChatChangeJournal::class));
        Event::assertDispatchedTimes(\App\Events\User\Chat\ChatChangedEvent::class, 1);
        $this->assertDatabaseMissing('chat_change_deliveries', ['change_id' => $change->id, 'user_id' => $member->id]);
        $this->assertNotNull($change->fresh()->dispatched_at);
    }

    public function test_local_hide_sync_is_viewer_scoped_and_outsider_cannot_sync(): void
    {
        [$owner, $member, $chat] = $this->messengerConversation();
        $id = $this->messengerSend($chat)->assertOk()->json('data.id');
        $cursor = ChatChange::max('id');
        $this->deleteJson('/api/messenger/chat/message/delete', ['message_id' => $id])->assertOk();
        $this->getJson("/api/messenger/chat/{$chat->chat_id}/sync?cursor={$cursor}")
            ->assertOk()->assertJsonPath('data.0.kind', 'chat.messages.hidden')
            ->assertJsonPath('data.0.data.message_ids.0', $id);
        Sanctum::actingAs($member);
        $this->getJson("/api/messenger/chat/{$chat->chat_id}/sync?cursor={$cursor}")->assertOk()->assertJsonCount(0, 'data');
        Sanctum::actingAs($this->messengerUser('outsider'));
        $this->getJson("/api/messenger/chat/{$chat->chat_id}/sync?cursor=0")->assertNotFound();
    }

    public function test_read_requires_visible_cursor_is_monotonic_and_get_has_no_side_effect(): void
    {
        [$owner, $member, $chat] = $this->messengerConversation(true);
        $first = $this->messengerSend($chat, 'First')->assertOk()->json('data.id');
        $second = $this->messengerSend($chat, 'Second')->assertOk()->json('data.id');
        Sanctum::actingAs($member);
        $this->getJson("/api/messenger/chat/{$chat->chat_id}/read")->assertOk()->assertJsonPath('data.status_updated', false);
        $this->postJson("/api/messenger/chat/{$chat->chat_id}/read", [])->assertUnprocessable();
        $this->postJson("/api/messenger/chat/{$chat->chat_id}/read", ['message_id' => $first])->assertOk()->assertJsonPath('data.last_read_message_id', $first);
        $this->assertSame($first, (int) $chat->participants()->where('user_id', $member->id)->value('last_read_message_id'));
        $this->postJson("/api/messenger/chat/{$chat->chat_id}/read", ['message_id' => $second])->assertOk();
        $this->postJson("/api/messenger/chat/{$chat->chat_id}/read", ['message_id' => $first])->assertOk()->assertJsonPath('data.last_read_message_id', $second);
        Sanctum::actingAs($owner);
        $this->getJson("/api/messenger/chat/{$chat->chat_id}")->assertOk()->assertJsonPath('data.relations.participants.0.last_read_message_id', $second);
    }

    public function test_forward_history_is_ordered_and_selectors_cannot_be_combined(): void
    {
        [, , $chat] = $this->messengerConversation();
        $ids = [];
        for ($n = 0; $n < 4; $n++) $ids[] = $this->messengerSend($chat, "Message {$n}")->assertOk()->json('data.id');
        $this->getJson("/api/messenger/chat/{$chat->chat_id}/messages?after_id={$ids[0]}&limit=2")
            ->assertOk()->assertJsonPath('data.0.id', $ids[1])->assertJsonPath('data.1.id', $ids[2])
            ->assertJsonPath('meta.pagination.has_more_newer', true);
        $this->getJson("/api/messenger/chat/{$chat->chat_id}/messages?after_id={$ids[0]}&before_id={$ids[3]}")->assertUnprocessable();
    }

    public function test_transaction_rollback_does_not_leave_a_send_or_delivery_event(): void
    {
        [, , $chat] = $this->messengerConversation();
        DB::beginTransaction();
        $this->messengerSend($chat)->assertOk();
        $this->assertSame(1, ChatChange::count());
        DB::rollBack();
        $this->assertSame(0, ChatChange::count());
        $this->assertSame(0, $chat->messages()->count());
    }
}
