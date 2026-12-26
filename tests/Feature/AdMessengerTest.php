<?php

namespace Tests\Feature;

use App\Enums\Ad\{AdApproval, AdStatus};
use App\Enums\User\PrivacyPermit;
use App\Events\User\Chat\MessageReceivedEvent;
use App\Livewire\Business\Ads\Upsert;
use App\Models\{Ad, Block, Chat, Message, User};
use App\Notifications\User\Chat\MessageReceivedNotification;
use App\Services\Ad\AdDestinationResolver;
use App\Services\Ad\AdRewardService;
use App\Services\Ad\FixedViewCampaignBudget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\AdBuilderFixtures;
use Tests\TestCase;

class AdMessengerTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private User $viewer;

    protected function setUp(): void
    {
        parent::setUp();

        config(['ads.messenger_enabled' => true]);
        Event::fake([MessageReceivedEvent::class]);
        Notification::fake();
        $this->owner = AdBuilderFixtures::createUser('merchant-example');
        $this->viewer = AdBuilderFixtures::createUser('customer-example');
        $this->owner->permitSettings()->create(['direct_messages' => PrivacyPermit::ALL]);
    }

    private function campaign(array $attributes = []): Ad
    {
        return $this->owner->advertising()->create($attributes + [
            'status' => AdStatus::PUBLISHED,
            'approval' => AdApproval::APPROVED,
            'source_type' => 'creative',
            'title' => 'Community workshop',
            'content' => 'Register for a weekend workshop.',
            'cta_type' => 'SEND_MESSAGE',
            'cta_text' => 'Send message',
            'destination_type' => 'zulors_message',
            'placement_flags' => ['feed'],
        ]);
    }

    private function entry(Ad $ad): array
    {
        return $this->actingAs($this->viewer)->postJson("/api/ads/{$ad->id}/message-entry", ['placement' => 'feed'])
            ->assertOk()->json('data');
    }

    private function message(array $entry, ?string $content = null): array
    {
        return [
            'chat_id' => $entry['chat_id'],
            'ad_context' => $entry['context'],
            'client_uid' => (string) Str::uuid(),
            'content' => $content,
        ];
    }

    public function test_draft_with_native_message_uses_optional_greeting_instead_of_url(): void
    {
        $ad = $this->owner->advertising()->create(['status' => AdStatus::DRAFT]);
        Livewire::actingAs($this->owner)->test(Upsert::class, ['adData' => $ad, 'upsertType' => 'create'])
            ->set('formData.destination_type', 'zulors_message')
            ->assertSet('formData.cta_type', 'SEND_MESSAGE')
            ->set('formData.message_greeting', ' Ask about opening hours. ')
            ->call('saveDraft')->assertHasNoErrors();

        $this->assertNull($ad->fresh()->target_url);
        $this->assertSame('Ask about opening hours.', trim(data_get($ad->fresh()->builder_payload, 'form.message_greeting')));
        $this->assertSame('https://example.com/chat', app(AdDestinationResolver::class)->resolve(
            $ad->fresh()->fill(['destination_type' => 'message', 'target_url' => 'https://example.com/chat'])
        ));
    }

    public function test_opens_the_same_direct_chat_and_delivers_card_once_with_separate_metrics(): void
    {
        $ad = $this->campaign(['message_greeting' => 'Welcome to our workshop.']);
        $entry = $this->entry($ad);
        $this->assertSame('Welcome to our workshop.', $entry['card']['greeting']);
        $this->assertSame($entry['chat_id'], $this->entry($ad)['chat_id']);
        $this->assertDatabaseCount('chats', 1);
        $this->assertDatabaseCount('messages', 0);
        $this->assertDatabaseCount('ad_messenger_attributions', 1);
        $this->assertDatabaseHas('chats', ['chat_id' => $entry['chat_id'], 'last_activity' => null]);
        Notification::assertNothingSent();

        $payload = $this->message($entry);
        $path = '/api/messenger/send-ad-message';
        $id = $this->postJson($path, $payload)->assertOk()
            ->assertJsonPath('data.relations.ad_context.title', $ad->title)->json('data.id');
        $secondAttempt = $this->message($entry);
        $this->postJson($path, $secondAttempt)->assertOk()->assertJsonPath('data.id', $id);
        $this->postJson($path, array_replace($secondAttempt, ['content' => 'Different']))->assertConflict();
        $this->assertDatabaseCount('messages', 1);
        $this->assertDatabaseHas('ad_messenger_attributions', ['ad_id' => $ad->id, 'viewer_id' => $this->viewer->id, 'first_message_id' => $id]);
        $this->assertDatabaseHas('ad_events', ['ad_id' => $ad->id, 'event_type' => 'cta_click', 'placement' => 'feed']);
        Notification::assertNothingSent();
        Event::assertDispatchedTimes(MessageReceivedEvent::class, 1);

        $this->actingAs($this->owner)->getJson('/api/messenger/chats')->assertOk()
            ->assertJsonFragment(['last_ad_title' => $ad->title]);

        $ad->update(['status' => AdStatus::PAUSED]);
        $this->actingAs($this->viewer)->postJson($path, $payload)->assertOk()->assertJsonPath('data.id', $id)
            ->assertJsonPath('data.relations.ad_context.view_url', null);
        $this->postJson($path, $this->message($entry, 'Is it available?'))->assertNotFound();
    }

    public function test_different_campaign_uses_same_thread_and_existing_privacy_is_enforced(): void
    {
        $first = $this->entry($this->campaign());
        $second = $this->entry($this->campaign(['title' => 'Another campaign']));
        $this->assertSame($first['chat_id'], $second['chat_id']);
        $this->assertNull($second['card']['greeting']);

        $this->postJson('/api/messenger/send-ad-message', $this->message($first, 'First question'))->assertOk();
        $this->postJson('/api/messenger/send-ad-message', $this->message($first, 'Follow-up question'))->assertOk()
            ->assertJsonPath('data.relations.ad_context.reference_only', true);
        $this->postJson('/api/messenger/send-ad-message', $this->message($second, 'Other question'))->assertOk()
            ->assertJsonPath('data.relations.ad_context.title', 'Another campaign');

        Block::query()->create(['blocker_id' => $this->owner->id, 'blocked_id' => $this->viewer->id]);
        $this->postJson('/api/messenger/send-ad-message', $this->message($second, 'Blocked'))->assertForbidden();

        $this->assertSame(1, Chat::count());
        $this->assertSame(3, Message::count());
    }

    public function test_expired_context_can_be_refreshed_without_recording_another_click(): void
    {
        $ad = $this->campaign();
        $entry = $this->entry($ad);
        $this->travel(31)->minutes();

        $payload = $this->message($entry);
        $this->postJson('/api/messenger/send-ad-message', $payload)->assertGone();
        $new = $this->postJson("/api/ads/{$ad->id}/message-entry", [
            'placement' => 'feed',
            'refresh_chat_id' => $entry['chat_id'],
            'refresh_context' => $entry['context'],
        ])->assertOk()->json('data');

        $this->assertSame($entry['chat_id'], $new['chat_id']);
        $this->assertSame(1, (int) $ad->fresh()->clicks_count);
        $this->postJson('/api/messenger/send-ad-message', array_replace($payload, ['ad_context' => $new['context']]))->assertOk();
    }

    public function test_native_message_button_can_be_billed_once_and_sending_is_free(): void
    {
        config(['ads.campaign_fixed_view_enabled' => true]);
        $ad = $this->campaign([
            'approval' => AdApproval::PENDING, 'total_budget' => 1, 'daily_budget' => 4,
            'billing_policy_version' => FixedViewCampaignBudget::CLICK_VERSION, 'price_per_click' => '.05',
        ]);
        $ad->media()->create(['type' => 'image', 'status' => 'processed', 'disk' => 'public', 'source_path' => 'ads/message.jpg']);
        $this->owner->wallet()->create(['wallet_number' => 'CLICK-MESSAGE', 'balance' => 1, 'currency' => 'USD']);
        app(AdRewardService::class)->activate($ad, approve: true);

        $this->actingAs($this->viewer);
        $delivery = $this->getJson('/api/ads/ad?placement=feed')->assertOk()->json('data.delivery_id');
        $this->travel(2)->seconds();
        $this->postJson("/api/ads/deliveries/{$delivery}/viewable", ['visible_ratio' => .6, 'visible_seconds' => 1])
            ->assertOk()->assertJsonPath('data.billable', false);
        $path = "/api/ads/{$ad->id}/message-entry";
        $body = ['placement' => 'feed', 'delivery_id' => $delivery];
        $entry = $this->postJson($path, $body)->assertOk()->json('data');
        $this->postJson($path, $body)->assertOk()->assertJsonPath('data.chat_id', $entry['chat_id']);
        $this->postJson('/api/messenger/send-ad-message', $this->message($entry, 'Hello'))->assertOk();
        $this->assertEquals(.05, $ad->fresh()->spent_budget);
        $this->assertSame(1, (int) $ad->fresh()->clicks_count);
    }
}
