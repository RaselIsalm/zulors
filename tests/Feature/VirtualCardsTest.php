<?php

namespace Tests\Feature;

use App\Enums\User\UserRole;
use App\Enums\Wallet\TransactionDirection;
use App\Enums\Wallet\TransactionType;
use App\Models\VirtualCard;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\Issuing\CardActivity;
use App\Services\Issuing\CardBudgets;
use App\Services\Issuing\CardOrders;
use App\Services\Wallet\WalletPostingService;
use App\Settings\VirtualCardSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\AdBuilderFixtures;
use Tests\TestCase;

final class VirtualCardsTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = '/api/wallet/virtual-cards';
    private const ISSUER = 'https://api.airwallex.com/api/v1/';
    private const SANDBOX = 'https://api.sandbox.airwallex.com/api/v1/';

    protected function setUp(): void
    {
        parent::setUp();
        config(['issuing.live.account' => 'acct_sandbox', 'issuing.live.webhook_account' => '19621303213',
            'issuing.test.account' => 'acct_demo', 'wallet.enabled' => true, 'features.wallet.enabled' => true]);
        Http::preventStrayRequests();
        $settings = app(VirtualCardSettings::class);
        $settings->airwallex_live = array_replace($settings->profile('live'), [
            'enabled' => true, 'company_fee_cents' => 500, 'program' => 'COMMERCIAL',
            'client_id' => 'test-client', 'api_key' => 'test-key',
            'account_id' => 'acct_sandbox', 'remote_secret' => 'test-remote', 'webhook_secret' => 'test-webhook',
        ]);
        $settings->airwallex_mode = 'live';
        $settings->save();
        cache()->put($settings->probeKey('live'), 'ready', 180);
    }

    public function test_pending_order_reserves_once_and_captures_only_after_provider_confirmation(): void
    {
        $user = $this->user('card-owner', 5);
        $this->actingAs($user);
        $input = $this->order();
        Http::fake([
            self::ISSUER.'authentication/login' => Http::response(['token' => 'test-access-token']),
            self::ISSUER.'issuing/config' => Http::response($this->remoteConfig('live')),
            self::ISSUER.'issuing/cardholders/create' => Http::response(['cardholder_id' => 'holder-01', 'status' => 'READY', 'type' => 'DELEGATE', 'email' => $user->email], 202),
            self::ISSUER.'issuing/cards/create' => Http::response($this->issuerCard('PENDING'), 202),
            self::ISSUER.'issuing/cards/provider-card' => Http::response($this->issuerCard('ACTIVE')),
        ]);
        $this->actingAs($user);
        $order = $this->postJson(self::ENDPOINT, $input)->assertAccepted()->assertJsonPath('data.status', 'processing');
        $id = $order->json('data.id');
        $this->assertSame(500, (int) $user->wallet()->first()->virtual_card_reserved_cents);
        $this->assertSame(0, app(WalletPostingService::class)->availableCents($user->wallet()->first()));
        $this->assertSame(0, WalletTransaction::count());
        $this->postJson(self::ENDPOINT, [...$input, 'request_id' => (string) Str::uuid()])->assertUnprocessable();
        $this->postJson(self::ENDPOINT, $input)->assertAccepted()->assertJsonPath('data.id', $id);
        $this->getJson(self::ENDPOINT)->assertOk()->assertJsonPath('data.cards.0.status', 'active')->assertJsonPath('data.cards.0.last_four', '1234');
        $this->assertSame(0, (int) $user->wallet()->first()->virtual_card_reserved_cents);
        $this->assertSame(0.0, (float) $user->wallet()->first()->balance->getAmount());
        $this->postJson(self::ENDPOINT, $input)->assertAccepted()->assertJsonPath('data.id', $id);
        $this->assertSame(1, WalletTransaction::count());
        $this->assertSame(1, VirtualCard::count());
        $this->getJson('/api/wallet/transactions')->assertOk()->assertSee('Virtual card order fee');
        $this->assertStringNotContainsString('2000-02-05', DB::table('virtual_card_profiles')->value('submission'));
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/cards/create')
            && $request['form_factor'] === 'VIRTUAL' && $request['request_id'] === $id
            && $request['is_personalized'] === false && $request['nick_name'] === 'Test User'
            && $request['authorization_controls']['allowed_transaction_count'] === 'MULTIPLE'
            && $request['authorization_controls']['transaction_limits']['limits'][0] === ['amount' => 5000, 'interval' => 'MONTHLY']);
        $this->assertStringNotContainsString('Sandbox Lane', DB::table('virtual_cards')->value('billing'));
        $this->assertDatabaseCount('virtual_card_audit', 1);
        $this->postJson(self::ENDPOINT.'/'.$id.'/limits', ['interval' => 'DAILY', 'limit_cents' => 100])->assertConflict();
    }

    public function test_a_timeout_reuses_the_same_request_and_a_confirmed_failure_releases_its_fee(): void
    {
        $user = $this->user('card-timeout', 8);
        Http::fake([
            self::ISSUER.'authentication/login' => Http::response(['token' => 'test-access-token']),
            self::ISSUER.'issuing/config' => Http::response($this->remoteConfig('live')),
            self::ISSUER.'issuing/cardholders/create' => Http::response(['cardholder_id' => 'holder-01', 'status' => 'READY', 'type' => 'DELEGATE', 'email' => $user->email], 202),
            self::ISSUER.'issuing/cards/create' => Http::response([], 504),
            self::ISSUER.'issuing/cards?*' => Http::response(['items' => [['card_id' => 'provider-card']]]),
            self::ISSUER.'issuing/cards/provider-card' => fn () => Http::response($this->issuerCard('FAILED') + [
                'request_id' => VirtualCard::first()->id, 'cardholder_id' => 'holder-01',
            ]),
        ]);
        $this->actingAs($user);
        $input = $this->order();
        $first = $this->postJson(self::ENDPOINT, $input)->assertAccepted()->assertJsonPath('data.status', 'processing');
        $this->assertSame(500, (int) $user->wallet()->first()->virtual_card_reserved_cents);
        $this->postJson(self::ENDPOINT, $input)->assertAccepted()->assertJsonPath('data.status', 'failed');
        $this->assertSame(0, (int) $user->wallet()->first()->virtual_card_reserved_cents);
        $this->assertSame(0, WalletTransaction::count());
        $sent = Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/cards/create'))->values();
        $this->assertCount(1, $sent);
        $this->assertSame($first->json('data.id'), $sent[0][0]['request_id']);

    }

    public function test_one_dollar_order_and_purchase_holds_cannot_spend_more_than_the_owners_wallet(): void
    {
        $user = $this->user('card-budget', 403);
        $user->wallet()->update(['balance' => 403.20]);
        $this->actingAs($user);
        $settings = app(VirtualCardSettings::class);
        $settings->airwallex_live = array_replace($settings->profile('live'), ['enabled' => false, 'company_fee_cents' => 100]);
        $settings->save();
        $this->getJson(self::ENDPOINT)->assertOk()->assertJsonPath('data.ordering', false)
            ->assertJsonPath('data.available_cents', 40320)->assertJsonPath('data.fee_cents', 100);
        Http::assertNothingSent();

        $settings->airwallex_live = array_replace($settings->profile('live'), ['enabled' => true]);
        $settings->save();
        Http::fake([
            self::ISSUER.'authentication/login' => Http::response(['token' => 'test-access-token']),
            self::ISSUER.'issuing/config' => Http::response($this->remoteConfig('live')),
            self::ISSUER.'issuing/cardholders/create' => Http::response(['cardholder_id' => 'holder-01', 'status' => 'READY', 'type' => 'DELEGATE', 'email' => $user->email]),
            self::ISSUER.'issuing/cards/create' => Http::response($this->issuerCard('ACTIVE')),
            self::ISSUER.'issuing/cards/provider-card/limits' => Http::response(['currency' => 'USD',
                'limits' => [['interval' => 'MONTHLY', 'remaining' => 5000]]]),
        ]);
        $this->artisan('virtual-cards:readiness')->assertSuccessful();
        $this->getJson(self::ENDPOINT)->assertOk()->assertJsonPath('data.ordering', true)
            ->assertJsonPath('data.eligible_member', true)->assertJsonPath('data.eligible_wallet', true);
        $order = $this->order();
        $id = $this->postJson(self::ENDPOINT, $order)->assertAccepted()->assertJsonPath('data.status', 'active')->json('data.id');
        $this->postJson(self::ENDPOINT, $order)->assertAccepted()->assertJsonPath('data.id', $id);
        $this->getJson(self::ENDPOINT.'/'.$id)->assertOk()->assertJsonPath('data.available_cents', 40220)
            ->assertJsonPath('data.spendable_cents', 40220)->assertJsonPath('data.remaining_cents', 500000);

        $authorize = fn (string $ref, float $amount) => app(CardActivity::class)->authorize([
            'card_id' => 'provider-card', 'account_id' => 'acct_sandbox', 'card_transaction_id' => $ref,
            'card_transaction_event_id' => 'event-'.$ref, 'transaction_type' => 'AUTHORIZATION',
            'transaction_category' => 'PURCHASE', 'transaction_currency' => 'USD', 'transaction_amount' => $amount,
        ], 'nonce-'.$ref, 'live');
        $this->assertFalse($authorize('over', 403));
        $this->assertTrue($authorize('first', 400));
        $this->assertFalse($authorize('second', 3));
        $this->getJson(self::ENDPOINT.'/'.$id)->assertOk()->assertJsonPath('data.available_cents', 220)
            ->assertJsonPath('data.spendable_cents', 220)->assertJsonPath('data.remaining_cents', 460000);
        $this->assertTrue($authorize('exact', 2.20));
        $this->assertFalse($authorize('extra', 0.01));
        $this->assertSame(1, WalletTransaction::count());
        $this->assertSame(40220, (int) $user->wallet()->first()->virtual_card_reserved_cents);
    }

    public function test_funding_probe_exposes_only_health_and_expires(): void
    {
        config(['issuing.live.monitor_balance' => true, 'issuing.live.balance_alert_cents' => 100]);
        Http::fake([
            self::ISSUER.'authentication/login' => Http::response(['token' => 'test-access-token']),
            self::ISSUER.'balances/current' => Http::sequence()
                ->push([['currency' => 'USD', 'available_amount' => 0]])
                ->push([['currency' => 'USD', 'available_amount' => 20]])
                ->push([], 403),
        ]);
        $this->artisan('virtual-cards:funding-health')->expectsOutput('empty')->assertSuccessful();
        $this->artisan('virtual-cards:funding-health')->expectsOutput('ready')->assertSuccessful();
        $this->artisan('virtual-cards:funding-health')->expectsOutput('unknown')->assertFailed();
        $this->travel(121)->seconds();
        $this->assertNull(cache()->get('issuing:health:'.hash('sha256', 'acct_sandbox')));
    }

    public function test_declined_aud_attempt_is_visible_without_freezing_or_posting(): void
    {
        $this->actingAs($user = $this->user('aud-decline', 20));
        $card = $this->activeCard($user);
        $card->update(['issuer_account' => 'acct_sandbox', 'funded_limit_cents' => 0]);
        $event = ['id' => 'paypal-aud', 'card_id' => $card->provider_id, 'status' => 'DECLINED',
            'merchant' => ['name' => 'PAYPAL'], 'failure_reason' => 'CURRENCY_NOT_ALLOWED',
            'billing_amounts' => ['currency' => 'AUD', 'total_declined' => 1, 'total_pending' => 0,
                'total_debited' => 0, 'total_credited' => 0]];
        $activity = app(CardActivity::class);
        $activity->apply($event, 'live');
        $activity->apply($event, 'live');
        $this->assertFalse((bool) $card->refresh()->freeze_requested);
        $this->assertNull($card->issue);
        $this->assertDatabaseCount('virtual_card_transactions', 1);
        $this->getJson(self::ENDPOINT.'/'.$card->id.'/activity')->assertOk()
            ->assertJsonPath('data.items.0.issue', null)
            ->assertJsonPath('data.items.0.details.failure_reason', 'CURRENCY_NOT_ALLOWED')
            ->assertJsonPath('data.items.0.details.billing_amounts.total_declined', '1');
        $this->getJson('/api/wallet/data')->assertJsonPath('data.balance.raw', 20);
        DB::table('virtual_card_transactions')->where('id', 'live:paypal-aud')->update([
            'issue' => 'unsupported_billing', 'receipt_details' => null,
        ]);
        $card->update(['issue' => 'settlement_wallet_review', 'freeze_requested' => true]);
        Http::fake([
            self::ISSUER.'authentication/login' => Http::response(['token' => 'test-access-token']),
            self::ISSUER.'issuing/card_transactions/paypal-aud' => Http::response($event),
        ]);
        $this->artisan('virtual-cards:audit-declines')->assertSuccessful();
        $this->assertDatabaseHas('virtual_card_transactions', ['issue' => 'unsupported_billing']);
        $this->artisan('virtual-cards:audit-declines --refresh')->assertSuccessful();
        $this->assertDatabaseHas('virtual_card_transactions', ['issue' => null]);
        $this->assertTrue((bool) $card->refresh()->freeze_requested);
        $this->assertSame('settlement_wallet_review', $card->issue);
    }

    public function test_wallet_linked_card_uses_cash_to_the_cent_and_posts_only_once(): void
    {
        $this->actingAs($user = $this->user('cash-card', 4));
        $card = $this->activeCard($user);
        $activity = app(CardActivity::class);
        $authorize = fn ($id, $amount) => $activity->authorize([
            'card_id' => $card->provider_id, 'card_transaction_id' => $id,
            'card_transaction_event_id' => 'event-'.$id, 'transaction_type' => 'AUTHORIZATION',
            'transaction_category' => 'PURCHASE', 'transaction_currency' => 'USD', 'transaction_amount' => $amount,
        ], 'nonce-'.$id, 'live');
        $this->assertTrue($authorize('four', 4));
        $this->assertTrue($authorize('four', 4));
        $this->getJson('/api/wallet/data')->assertOk()->assertJsonPath('data.pending_card_cents', 400)
            ->assertJsonPath('data.balance.raw', 0);
        $this->getJson(self::ENDPOINT.'/'.$card->id.'/activity')->assertOk()
            ->assertJsonPath('data.items.0.status', 'AUTHORIZED')->assertJsonPath('data.items.0.pending_cents', 400);
        $this->assertFalse($authorize('again', 0.01));
        $cleared = ['id' => 'four', 'card_id' => $card->provider_id, 'status' => 'CLEARED',
            'billing_amounts' => ['currency' => 'USD', 'total_debited' => 4]];
        $activity->apply($cleared, 'live');
        $activity->apply($cleared, 'live');
        $this->getJson('/api/wallet/data')->assertJsonPath('data.pending_card_cents', 0)->assertJsonPath('data.balance.raw', 0);
        $this->assertSame(1, WalletTransaction::count());
        $this->assertDatabaseCount('virtual_card_transactions', 1);
        $user->wallet()->update(['balance' => 0.97]);
        $this->assertFalse($authorize('low', 1));
        $user->wallet()->update(['balance' => 1.27]);
        $this->assertTrue($authorize('retry', 1));
        $this->assertSame(27, app(WalletPostingService::class)->availableCents($user->wallet()->first()));
    }

    public function test_admin_adjustments_change_remote_card_spendable_cash_and_protect_pending_holds(): void
    {
        $admin = $this->user('adjustment-admin', 0);
        $admin->update(['role' => UserRole::ADMIN]);
        $owner = $this->user('adjustment-user', 4);
        $card = $this->activeCard($owner);
        Http::fake([
            self::ISSUER.'authentication/login' => Http::response(['token' => 'test-token']),
            self::ISSUER.'issuing/cards/provider-card/limits' => Http::response(['currency' => 'USD',
                'limits' => [['interval' => 'MONTHLY', 'remaining' => 100]]]),
        ]);
        $adjust = fn ($action, $amount) => \Livewire\Livewire::actingAs($admin)
            ->test(\App\Livewire\Admin\User\Wallet::class, ['userData' => $owner])
            ->set('operation', $action)->set('walletBalance', $amount)->call('submitForm');
        $check = function (int $cents) use ($owner, $card) {
            $this->actingAs($owner)->getJson(self::ENDPOINT.'/'.$card->id)->assertOk()
                ->assertJsonPath('data.available_cents', $cents)->assertJsonPath('data.spendable_cents', $cents);
        };
        $add = $adjust('add', '5.00')->assertHasNoErrors();
        $add->call('submitForm')->assertHasNoErrors();
        $adjust('subtract', '-1')->assertHasErrors('walletBalance');
        $adjust('add', '0.001')->assertHasErrors('walletBalance');
        $check(900);
        $this->assertTrue(app(CardActivity::class)->authorize([
            'card_id' => $card->provider_id, 'card_transaction_id' => 'adjust-hold',
            'card_transaction_event_id' => 'adjust-event', 'transaction_type' => 'AUTHORIZATION',
            'transaction_category' => 'PURCHASE', 'transaction_currency' => 'USD', 'transaction_amount' => 4,
        ], 'adjust-nonce', 'live'));
        $check(500);
        $adjust('subtract', '5.01')->assertHasErrors('walletBalance');
        $adjust('subtract', '4.03')->assertHasNoErrors();
        $check(97);
        $adjust('add', '0.30')->assertHasNoErrors();
        $check(127);
        $this->assertSame(3, WalletTransaction::count());
        $this->assertSame(400, (int) $owner->wallet()->first()->virtual_card_reserved_cents);
    }

    public function test_remote_one_thousand_authorizations_clear_once_and_reject_a_stale_hold(): void
    {
        $user = $this->user('remote-replay', 10);
        $card = $this->activeCard($user);
        $activity = app(CardActivity::class);
        \Illuminate\Support\Facades\Event::fake([\App\Events\Wallet\CardChanged::class]);
        for ($i = 0; $i < 1000; ++$i) {
            $id = 'small-'.$i;
            $event = ['card_id' => $card->provider_id, 'card_transaction_id' => $id,
                'card_transaction_event_id' => 'event-'.$id, 'transaction_type' => 'AUTHORIZATION',
                'transaction_category' => 'PURCHASE', 'transaction_currency' => 'USD', 'transaction_amount' => '0.01'];
            $this->assertTrue($activity->authorize($event, 'nonce-'.$id, 'live'));
            $snapshot = ['id' => $id, 'card_id' => $card->provider_id, 'status' => 'CLEARED',
                'billing_amounts' => ['currency' => 'USD', 'total_debited' => '0.01']];
            $activity->apply($snapshot, 'live');
            $activity->apply($snapshot, 'live');
        }
        $activity->apply([...$snapshot, 'status' => 'AUTHORIZED',
            'billing_amounts' => ['currency' => 'USD', 'total_pending' => 0.01]], 'live');
        $this->assertDatabaseCount('virtual_card_transactions', 1000);
        $this->assertSame(1000, WalletTransaction::count());
        $this->assertSame(0, (int) $user->wallet()->first()->virtual_card_reserved_cents);
        $this->assertSame(0.0, (float) $user->wallet()->first()->balance->getAmount());
    }

    public function test_remote_card_releases_only_the_unpaid_portion_and_ignores_stale_holds(): void
    {
        $this->actingAs($owner = $this->user('partial-remote', 9));
        $card = $this->activeCard($owner);
        $activity = app(CardActivity::class);
        $event = ['card_id' => $card->provider_id, 'card_transaction_id' => 'split',
            'card_transaction_event_id' => 'split-hold', 'transaction_type' => 'AUTHORIZATION',
            'transaction_category' => 'PURCHASE', 'transaction_currency' => 'USD', 'transaction_amount' => 4];
        $this->assertTrue($activity->authorize($event, 'split-nonce', 'live'));
        $this->getJson('/api/wallet/data')->assertJsonPath('data.balance.raw', 5)->assertJsonPath('data.pending_card_cents', 400);
        $snapshot = ['id' => 'split', 'card_id' => $card->provider_id, 'status' => 'AUTHORIZED',
            'updated_at' => '2026-12-20T12:01:00Z',
            'billing_amounts' => ['currency' => 'USD', 'total_debited' => 1, 'total_pending' => 3]];
        $activity->apply($snapshot, 'live');
        $activity->apply([...$snapshot, 'updated_at' => '2026-12-20T12:00:00Z',
            'billing_amounts' => ['currency' => 'USD', 'total_pending' => 4]], 'live');
        $this->getJson('/api/wallet/data')->assertJsonPath('data.balance.raw', 5)->assertJsonPath('data.pending_card_cents', 300);
        $final = [...$snapshot, 'status' => 'CLEARED', 'updated_at' => '2026-12-20T12:02:00Z',
            'billing_amounts' => ['currency' => 'USD', 'total_debited' => 2]];
        $activity->apply($final, 'live');
        $activity->apply($final, 'live');
        $this->getJson('/api/wallet/data')->assertJsonPath('data.balance.raw', 7)->assertJsonPath('data.pending_card_cents', 0);
        $this->assertSame(2, WalletTransaction::count());
        $this->assertDatabaseCount('virtual_card_transactions', 1);
    }

    public function test_checkout_uses_the_account_name_and_invalidates_a_stale_draft(): void
    {
        $this->actingAs($user = $this->user('billing-profile', 10));
        $user->update(['first_name' => 'Sam', 'country' => 'BD', 'city' => 'Dhaka']);
        $user->businessAccount()->updateOrCreate([], ['name' => 'Office', 'billing_address' => [],
            'address_line1' => '1 Test Road', 'postal_code' => '1205']);
        $this->getJson(self::ENDPOINT)->assertOk()->assertJsonPath('data.billing_defaults.name', 'Sam User')
            ->assertJsonPath('data.billing_defaults.country', 'BD')->assertJsonPath('data.billing_defaults.city', 'Dhaka')
            ->assertJsonPath('data.billing_defaults.line1', '1 Test Road')->assertJsonPath('data.billing_defaults.postcode', '1205');
        $order = $this->order(null, 'Other Name');
        $this->getJson(self::ENDPOINT)->assertJsonPath('data.draft.nickname', 'Sam User')
            ->assertJsonPath('data.draft.billing.name', 'Sam User');
        $user->update(['first_name' => 'New']);
        $this->getJson(self::ENDPOINT)->assertJsonPath('data.draft', null)->assertJsonPath('data.billing_defaults.name', 'New User');
        $this->postJson(self::ENDPOINT, $order)->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_checkout_rejects_insufficient_funds_and_supports_a_zero_fee(): void
    {
        $user = $this->user('card-free', 0);
        $this->actingAs($user)->postJson(self::ENDPOINT, $this->order())->assertUnprocessable()->assertJsonValidationErrors('fee_cents');
        Http::assertNothingSent();
        $settings = app(VirtualCardSettings::class);
        $settings->airwallex_live = array_replace($settings->profile('live'), ['company_fee_cents' => 0]);
        $settings->save();
        Http::fake([
            self::ISSUER.'authentication/login' => Http::response(['token' => 'test-access-token']),
            self::ISSUER.'issuing/config' => Http::response($this->remoteConfig('live')),
            self::ISSUER.'issuing/cardholders/create' => Http::response(['cardholder_id' => 'holder-01', 'status' => 'READY', 'type' => 'DELEGATE', 'email' => $user->email], 202),
            self::ISSUER.'issuing/cards/create' => Http::response($this->issuerCard('ACTIVE'), 202),
        ]);
        cache()->put($settings->probeKey('live'), 'ready', 180);
        $this->postJson(self::ENDPOINT, $this->order())->assertAccepted()->assertJsonPath('data.status', 'active');
        $this->assertSame(0, WalletTransaction::count());
    }

    public function test_signed_authorization_partial_capture_reversal_and_refund_share_the_wallet_ledger(): void
    {
        $user = $this->user('card-spend', 10);
        $card = $this->activeCard($user);
        $event = [
            'version' => 2, 'account_id' => 'acct_sandbox', 'card_id' => $card->provider_id,
            'card_transaction_event_id' => 'event-1', 'card_transaction_id' => 'purchase-1',
            'transaction_type' => 'AUTHORIZATION', 'transaction_category' => 'PURCHASE',
            'transaction_currency' => 'USD', 'transaction_amount' => 8,
        ];
        $url = route('airwallex.live.remote-authorization');
        $this->postJson($url, $event)->assertForbidden();
        $nonce = now()->getTimestampMs().'.test';
        $headers = ['x-nonce' => $nonce, 'x-signature' => base64_encode(hash_hmac('sha256', $nonce, 'test-remote', true))];
        $this->postJson($url, $event, $headers)->assertOk()->assertJsonPath('response_status', 'AUTHORIZED');
        $this->postJson($url, $event, $headers)->assertOk()->assertJsonPath('response_status', 'AUTHORIZED');
        $this->postJson($url, [...$event, 'card_transaction_event_id' => 'event-other'], $headers)
            ->assertOk()->assertJsonPath('response_status', 'DECLINED');
        $this->assertSame(800, (int) $user->wallet()->first()->virtual_card_reserved_cents);

        try {
            app(WalletPostingService::class)->post($user, 201, TransactionDirection::OUTGOING, TransactionType::TRANSFER);
            $this->fail('The Wallet spent reserved card funds.');
        } catch (ValidationException) {
            $this->assertSame(0, WalletTransaction::count());
        }

        $activity = app(CardActivity::class);
        $purchase = [
            'id' => 'purchase-1', 'card_id' => $card->provider_id, 'status' => 'AUTHORIZED',
            'billing_amounts' => ['currency' => 'USD', 'total_authorized' => 8, 'total_debited' => 3, 'total_pending' => 5],
        ];
        $activity->apply($purchase, 'live');
        $activity->apply($purchase, 'live');
        $this->assertSame(500, (int) $user->wallet()->first()->virtual_card_reserved_cents);
        $this->assertSame(7.0, (float) $user->wallet()->first()->balance->getAmount());
        $activity->apply([...$purchase, 'status' => 'REVERSED',
            'billing_amounts' => [...$purchase['billing_amounts'], 'total_pending' => 0]], 'live');
        $activity->apply($purchase, 'live');
        $this->assertSame(0, (int) $user->wallet()->first()->virtual_card_reserved_cents);
        $refund = [
            'id' => 'refund-1', 'card_id' => $card->provider_id, 'status' => 'CLEARED',
            'billing_amounts' => ['currency' => 'USD', 'total_credited' => 3],
        ];
        $activity->apply($refund, 'live');
        $activity->apply($refund, 'live');
        $this->assertSame(10.0, (float) $user->wallet()->first()->balance->getAmount());
        $this->assertSame(2, WalletTransaction::count());
    }

    public function test_webhook_is_signed_deduplicated_and_exposes_unreserved_settlement_to_admin(): void
    {
        $card = $this->activeCard($this->user('card-exception', 20));
        Http::fake([
            self::ISSUER.'authentication/login' => Http::response(['token' => 'test-access-token']),
            self::ISSUER.'issuing/card_transactions/tx-1' => Http::response([
                'id' => 'tx-1', 'card_id' => $card->provider_id, 'status' => 'CLEARED',
                'billing_amounts' => ['currency' => 'USD', 'total_debited' => 11],
            ]),
        ]);
        $payload = json_encode([
            'account_id' => '19621303213', 'name' => 'issuing.card_transaction.cleared',
            'id' => 'receipt-1', 'data' => ['object' => ['id' => 'tx-1']],
        ]);
        $timestamp = (string) now()->getTimestampMs();
        $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_X_TIMESTAMP' => $timestamp,
            'HTTP_X_SIGNATURE' => hash_hmac('sha256', $timestamp.$payload, 'test-webhook')];
        $this->call('POST', route('airwallex.live.webhook'), [], [], [], $headers, $payload.' ')->assertForbidden();
        $numeric = str_replace('19621303213', '19621303214', $payload);
        $this->call('POST', route('airwallex.live.webhook'), [], [], [], [
            ...$headers, 'HTTP_X_SIGNATURE' => hash_hmac('sha256', $timestamp.$numeric, 'test-webhook'),
        ], $numeric)->assertForbidden();
        $wrongAccount = str_replace('19621303213', 'acct_other', $payload);
        $this->call('POST', route('airwallex.live.webhook'), [], [], [], [
            ...$headers, 'HTTP_X_SIGNATURE' => hash_hmac('sha256', $timestamp.$wrongAccount, 'test-webhook'),
        ], $wrongAccount)->assertForbidden();
        $this->call('POST', route('airwallex.live.webhook'), [], [], [], $headers, $payload)->assertOk();
        $this->call('POST', route('airwallex.live.webhook'), [], [], [], $headers, $payload)->assertOk();
        $this->assertDatabaseCount('virtual_card_receipts', 1);
        $this->assertDatabaseHas('virtual_card_transactions', ['id' => 'live:tx-1', 'issue' => 'unreserved_settlement']);
        $this->assertSame(0, WalletTransaction::count());
        $admin = $this->user('card-admin', 0);
        $admin->update(['role' => UserRole::ADMIN]);
        $this->actingAs($admin)->withoutVite()->get(route('admin.acquiring.virtual-cards.show'))
            ->assertOk()->assertDontSee('Airwallex amount exceeds the Wallet reservation.')
            ->assertDontSee('test-webhook')->assertDontSee('test-key');
        $this->get(route('admin.acquiring.virtual-cards.exceptions'))
            ->assertOk()->assertSee('Settlement exceptions')->assertSee('Airwallex amount exceeds the Wallet reservation.');
    }

    public function test_actions_are_owner_scoped_and_reveal_returns_only_a_hosted_view(): void
    {
        $owner = $this->user('reveal-owner', 10);
        $card = $this->activeCard($owner);
        $url = self::ENDPOINT.'/'.$card->id;
        $this->actingAs($this->user('reveal-other', 10))->getJson($url)->assertNotFound();
        $this->getJson($url.'/activity')->assertNotFound();
        foreach (['reveal', 'status', 'move', 'limits'] as $action) {
            $this->postJson($url.'/'.$action)->assertNotFound();
        }
        $card->update(['issuer_account' => 'acct_other']);
        $this->actingAs($owner)->getJson(self::ENDPOINT)->assertConflict();
        $this->getJson($url)->assertConflict();
        foreach (['reveal', 'status', 'move', 'limits'] as $action) {
            $this->postJson($url.'/'.$action)->assertConflict();
        }
        $card->update(['issuer_account' => null]);
        $this->actingAs($owner);
        Http::fake([
            self::ISSUER.'authentication/login' => Http::response(['token' => 'test-access-token']),
            self::ISSUER.'issuing/pantokens/create' => Http::response(['token' => 'iframe-token']),
            self::ISSUER.'issuing/cards/provider-card' => Http::response($this->issuerCard('ACTIVE')),
            self::ISSUER.'issuing/cards/provider-card/update' => Http::response($this->issuerCard('INACTIVE')),
        ]);
        $reveal = $this->postJson($url.'/reveal')->assertOk();
        $this->assertStringStartsWith('https://airwallex.com/issuing/pci/v2/provider-card/details#', $reveal->json('data.url'));
        $this->assertStringContainsString('no-store', $reveal->headers->get('Cache-Control'));
        $this->postJson($url.'/status', ['action' => 'freeze'])->assertOk()->assertJsonPath('data.status', 'inactive');
        $this->postJson($url.'/status', ['action' => 'cancel'])->assertUnprocessable();
        $this->postJson($url.'/status', ['action' => 'cancel', 'confirm' => true])->assertUnprocessable();
        $this->postJson($url.'/status', ['action' => 'unfreeze'])->assertUnprocessable();
        $this->assertDatabaseCount('virtual_card_audit', 2);
    }

    public function test_reveal_identifies_airwallex_pan_denial_without_a_password_prompt(): void
    {
        $owner = $this->user('pan-denied-owner', 10);
        $card = $this->activeCard($owner);
        Http::fake([
            self::ISSUER.'authentication/login' => Http::response(['token' => 'test-access-token']),
            self::ISSUER.'issuing/pantokens/create' => Http::response(['code' => 'access_denied'], 403),
        ]);

        $this->actingAs($owner)->postJson(self::ENDPOINT.'/'.$card->id.'/reveal')
            ->assertStatus(502)->assertJsonPath('message', __('virtual_cards.pan_access_denied'));
    }

    public function test_non_personalized_company_card_reveals_direct_details_only_to_its_owner(): void
    {
        $owner = $this->user('direct-detail-owner', 10);
        $card = $this->activeCard($owner);
        $card->update(['issuer_account' => 'acct_sandbox', 'last_four' => '1234']);
        Http::fake([
            self::ISSUER.'authentication/login' => Http::response(['token' => 'test-access-token']),
            self::ISSUER.'issuing/cards/provider-card' => Http::response(['is_personalized' => false, 'card_status' => 'ACTIVE']),
            self::ISSUER.'issuing/cards/provider-card/details' => Http::response([
                'card_number' => '4000000000001234', 'cvv' => '123', 'expiry_month' => 12, 'expiry_year' => 2035,
            ]),
        ]);

        $url = self::ENDPOINT.'/'.$card->id.'/reveal';
        $this->actingAs($this->user('direct-detail-stranger', 10))->postJson($url)->assertNotFound();
        $warm = $this->actingAs($owner)->postJson($url, ['prefetch' => true])->assertOk()
            ->assertJsonPath('data.kind', 'direct');
        $this->assertStringContainsString('no-store', $warm->headers->get('Cache-Control'));
        $this->assertDatabaseHas('virtual_card_audit', ['card_id' => $card->id, 'action' => 'prefetch']);
        $response = $this->actingAs($owner)->postJson($url)->assertOk()
            ->assertJsonPath('data.kind', 'direct')
            ->assertJsonPath('data.number', '4000000000001234')
            ->assertJsonPath('data.cvv', '123')
            ->assertJsonPath('data.expiry_month', 12);
        // Background warming must not exhaust the user's explicit reveal allowance.
        for ($i = 0; $i < 3; $i++) {
            $this->postJson($url, ['prefetch' => true])->assertOk();
        }
        $this->postJson($url, ['prefetch' => true])->assertTooManyRequests();
        for ($i = 0; $i < 5; $i++) {
            $this->postJson($url)->assertOk()->assertJsonPath('data.kind', 'direct');
        }
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('4000000000001234', json_encode(DB::table('virtual_cards')->first()));
        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/pantokens/create'));
    }

    public function test_personalized_card_never_uses_direct_details_even_if_company_owned(): void
    {
        $owner = $this->user('personalized-detail-owner', 10);
        $card = $this->activeCard($owner);
        $card->update(['issuer_account' => 'acct_sandbox']);
        Http::fake([
            self::ISSUER.'authentication/login' => Http::response(['token' => 'test-access-token']),
            self::ISSUER.'issuing/cards/provider-card' => Http::response(['is_personalized' => true, 'card_status' => 'ACTIVE']),
            self::ISSUER.'issuing/pantokens/create' => Http::response(['token' => 'iframe-token']),
        ]);

        $this->actingAs($owner)->postJson(self::ENDPOINT.'/'.$card->id.'/reveal', ['prefetch' => true])->assertOk()
            ->assertJsonPath('data.kind', 'unavailable')->assertJsonMissingPath('data.url');
        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/pantokens/create'));
        $this->actingAs($owner)->postJson(self::ENDPOINT.'/'.$card->id.'/reveal')->assertOk()
            ->assertJsonMissingPath('data.number')->assertJsonMissingPath('data.kind');
        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/details'));
    }

    public function test_admin_saves_each_mode_and_checks_issuing_with_login_as(): void
    {
        $admin = $this->user('settings-admin', 0);
        $admin->update(['role' => UserRole::ADMIN]);
        $this->actingAs($admin)->withoutVite();
        $url = route('admin.acquiring.virtual-cards.update');
        $configuration = [
            'mode' => 'test', 'client_id' => 'sandbox-client', 'login_as' => 'acct_demo',
            'api_key' => 'sandbox-scoped-key', 'webhook_secret' => 'sandbox-signing-secret',
            'created_by' => 'Demo Requester', 'limit_currency' => 'USD',
        ];

        $this->post($url, [...$configuration, 'api_key' => 'acct_demo', 'action' => 'save'])->assertSessionHasErrors('api_key');
        $this->post($url, [...$configuration, 'action' => 'save'])->assertSessionHasNoErrors();
        Http::assertNothingSent();
        $this->assertSame('live', app(VirtualCardSettings::class)->refresh()->airwallex_mode);
        $this->get(route('admin.acquiring.virtual-cards.show', ['mode' => 'test']))
            ->assertOk()->assertSee('Demo Requester')->assertDontSee('sandbox-scoped-key')->assertDontSee('sandbox-signing-secret');

        Http::fake([
            self::SANDBOX.'authentication/login' => Http::response(['token' => 'sandbox-token']),
            self::SANDBOX.'issuing/config' => Http::response($this->remoteConfig('test')),
            self::SANDBOX.'issuing/cards?*' => Http::response(['items' => []]),
            self::SANDBOX.'issuing/cardholders?*' => Http::response(['items' => []]),
            self::SANDBOX.'issuing/card_transactions?*' => Http::response(['items' => []]),
            self::SANDBOX.'balances/current' => Http::response(['message' => 'private permission failure'], 401),
        ]);
        $this->post($url, ['mode' => 'test', 'action' => 'check'])->assertSessionHasNoErrors()
            ->assertSessionHas('virtual_cards_saved')->assertSessionHas('virtual_cards_access.access.cards', 'verified');
        $this->get(route('admin.acquiring.virtual-cards.show', ['mode' => 'test']))
            ->assertSee(__('virtual_cards.access_unauthorized'))->assertDontSee('private permission failure');
        $this->post($url, ['mode' => 'test', 'action' => 'activate'])->assertSessionHasNoErrors();
        $settings = app(VirtualCardSettings::class)->refresh();
        $this->assertSame('test', $settings->airwallex_mode);
        $this->assertSame('test-key', $settings->profile('live')['api_key']);
        $this->assertSame('sandbox-scoped-key', $settings->profile('test')['api_key']);

        Http::assertSent(fn (Request $request) => $request->url() === self::SANDBOX.'authentication/login'
            && $request->hasHeader('x-login-as', 'acct_demo'));
        Http::assertSent(fn (Request $request) => $request->url() === self::SANDBOX.'issuing/config'
            && $request->hasHeader('Authorization', 'Bearer sandbox-token') && ! $request->hasHeader('x-on-behalf-of'));
    }

    public function test_issuing_denial_is_separate_from_login_and_optional_balance_access(): void
    {
        $admin = $this->user('access-admin', 0);
        $admin->update(['role' => UserRole::ADMIN]);
        $this->actingAs($admin)->withoutVite();
        Http::fake([
            self::ISSUER.'authentication/login' => Http::response(['token' => 'fake-access-token']),
            self::ISSUER.'issuing/config' => Http::response($this->remoteConfig('live')),
            self::ISSUER.'issuing/cards?*' => Http::response(['message' => 'private denial'], 403),
            self::ISSUER.'issuing/*' => Http::response(['items' => []]),
            self::ISSUER.'balances/current' => Http::response([]),
        ]);

        $this->post(route('admin.acquiring.virtual-cards.update'), ['mode' => 'live', 'action' => 'check'])
            ->assertSessionHasErrors(['connection' => __('virtual_cards.access_forbidden')])
            ->assertSessionHas('virtual_cards_access.access.cardholders', 'verified')
            ->assertSessionMissing('virtual_cards_saved');
        $this->get(route('admin.acquiring.virtual-cards.show', ['mode' => 'live']))
            ->assertSee('GET /issuing/cards')->assertDontSee('private denial');
    }

    public function test_live_setup_reports_issuer_mismatches_without_disclosing_secrets_or_writing_settings(): void
    {
        $admin = $this->user('setup-admin', 0);
        $admin->update(['role' => UserRole::ADMIN]);
        $this->actingAs($admin)->withoutVite();
        $settings = app(VirtualCardSettings::class);
        $settings->setProfile('live', array_replace($settings->profile('live'), ['enabled' => false, 'remote_secret' => '']));
        $settings->save();
        $expected = $this->remoteConfig('live');
        Http::fake([
            self::ISSUER.'authentication/login' => Http::response(['token' => 'fake-access-token']),
            self::ISSUER.'balances/current' => Http::response([['currency' => 'USD', 'available_amount' => '123456.78']]),
            self::ISSUER.'issuing/config' => Http::sequence()
                ->push(['remote_auth_settings' => array_replace($expected['remote_auth_settings'], [
                    'enabled' => false, 'version' => 1, 'default_action' => 'AUTHORIZED',
                    'url' => 'https://other.example/authorize?token=private', 'shared_secret' => 'private-provider-secret',
                ])])
                ->push([])
                ->push($expected),
            self::ISSUER.'issuing/*' => Http::response(['items' => []]),
        ]);

        $url = route('admin.acquiring.virtual-cards.update');
        $input = ['mode' => 'live', 'return_to' => 'ordering', 'action' => 'check'];
        $ordering = route('admin.acquiring.virtual-cards.ordering', ['mode' => 'live']);
        $this->post($url, $input)->assertRedirect($ordering)->assertSessionHas('virtual_cards_saved', __('virtual_cards.connection_verified'));
        $this->get($ordering)->assertOk()->assertSee(__('virtual_cards.check_setup', ['mode' => 'Live']))
            ->assertSee(__('virtual_cards.remote_setup_disabled'))->assertSee(__('virtual_cards.remote_setup_version'))
            ->assertSee(__('virtual_cards.remote_setup_callback'))->assertSee(__('virtual_cards.remote_setup_fallback'))
            ->assertDontSee('private-provider-secret')->assertDontSee('other.example')->assertDontSee('123456.78');
        $this->post($url, $input)->assertSessionHasErrors(['enabled' => __('virtual_cards.remote_setup_missing')]);
        $this->post($url, $input)->assertSessionHas('virtual_cards_saved', __('virtual_cards.connection_ready'))
            ->assertSessionHas('virtual_cards_setup_hint', __('virtual_cards.missing_remote_secret'));
        $this->assertFalse($settings->refresh()->profile('live')['enabled']);
        $this->assertEmpty($settings->profile('live')['remote_secret']);
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST' && str_contains($request->url(), '/issuing/'));
    }

    public function test_admin_can_verify_and_enable_linked_orders_without_remote_configuration(): void
    {
        $admin = $this->user('linked-setup-admin', 10);
        $admin->update(['role' => UserRole::ADMIN]);
        $this->actingAs($admin)->withoutVite();
        $settings = app(VirtualCardSettings::class);
        $settings->setProfile('live', [...$settings->profile('live'), 'enabled' => false, 'remote_secret' => '']);
        $settings->save();
        config(['issuing.live.allow_legacy_linked_orders' => false, 'issuing.live.members' => []]);
        Http::fake([
            self::ISSUER.'authentication/login' => Http::response(['token' => 'fake-access-token']),
            self::ISSUER.'issuing/config' => Http::response(['spending_limit_settings' => []]),
            self::ISSUER.'issuing/*' => Http::response(['items' => []]),
            self::ISSUER.'balances/current' => Http::response([], 403),
        ]);

        $update = route('admin.acquiring.virtual-cards.update');
        $ordering = route('admin.acquiring.virtual-cards.ordering', ['mode' => 'live']);
        $input = ['mode' => 'live', 'return_to' => 'ordering'];
        $this->post($update, $input + ['action' => 'save', 'funding' => 'linked', 'enabled' => false])
            ->assertRedirect($ordering)->assertSessionHasNoErrors();
        $this->post($update, $input + ['action' => 'check'])->assertRedirect($ordering)->assertSessionHasNoErrors();
        $this->get($ordering)->assertOk()->assertSee(__('virtual_cards.issuer_limits_verified'))
            ->assertSee(__('virtual_cards.linked_access'))->assertDontSee(__('virtual_cards.members'))
            ->assertSee(__('virtual_cards.linked_policy_disabled'))->assertDontSee(__('virtual_cards.remote_setup_missing'));
        $this->post($update, $input + ['action' => 'save', 'enabled' => true])
            ->assertSessionHasErrors(['funding' => __('virtual_cards.linked_policy_disabled')]);

        config(['issuing.live.allow_legacy_linked_orders' => true]);
        $this->post($update, $input + ['action' => 'save', 'enabled' => true])->assertSessionHasNoErrors();
        $this->getJson($ordering)->assertOk()->assertJsonPath('data.ordering', true);
        $this->getJson(self::ENDPOINT)->assertOk()->assertJsonPath('data.can_apply', true);
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST' && str_contains($request->url(), '/issuing/'));
    }

    public function test_admin_card_pages_separate_settings_orders_and_history(): void
    {
        $owner = $this->user('history-owner', 0);
        $card = $this->activeCard($owner);
        $card->update(['funded_limit_cents' => 0]);
        DB::table('linked_wallet_debits')->insert([
            'id' => (string) Str::uuid(), 'card_id' => $card->id, 'wallet_id' => $card->wallet_id,
            'request_key' => 'history-linked-withdrawal', 'operation' => 'cashout', 'amount_cents' => 300,
            'payload' => 'private-withdrawal-payload', 'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('virtual_card_transactions')->insert([
            'id' => 'live:history-tx', 'card_id' => $card->id, 'status' => 'CLEARED',
            'merchant' => 'Example shop', 'currency' => 'USD', 'amount_cents' => 250,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('virtual_card_receipts')->insert([
            'id' => 'live:webhook:history-event', 'resource_id' => 'provider-card', 'kind' => 'card',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('virtual_card_receipts')->insert([
            'id' => 'live:webhook:history-transaction-event', 'resource_id' => 'history-tx', 'kind' => 'transaction',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $admin = $this->user('history-admin', 0);
        $admin->update(['role' => UserRole::ADMIN]);
        $this->actingAs($admin)->withoutVite();

        $this->get(route('admin.acquiring.virtual-cards.show'))
            ->assertOk()->assertSee('Virtual Card settings')->assertDontSee('Example shop');
        $this->get(route('admin.acquiring.virtual-cards.ordering'))
            ->assertOk()->assertSee('Order fee (USD)')->assertDontSee('Example shop');
        $this->get(route('admin.acquiring.virtual-cards.cards'))
            ->assertOk()->assertSee('Total card orders')->assertSee('Online card')->assertSee('1 transactions');
        $this->get(route('admin.acquiring.virtual-cards.card', $card))
            ->assertOk()->assertSee('Example shop')->assertSee('Card webhook history (2)')
            ->assertSee(__('virtual_cards.funding_linked'))->assertSee('Withdrawal · 3.00 USD · Waiting for issuer confirmation')
            ->assertDontSee('private-withdrawal-payload');
        $this->get(route('admin.acquiring.virtual-cards.webhooks'))
            ->assertOk()->assertSee('Webhook sync history')->assertSee('provider-card');
        $this->get(route('admin.acquiring.virtual-cards.cards', ['mode' => 'test']))
            ->assertOk()->assertDontSee('Online card');
        $this->post(route('admin.acquiring.virtual-cards.update'), [
            'mode' => 'live', 'return_to' => 'ordering', 'action' => 'save', 'enabled' => '0',
            'fee' => '3.50', 'replacement_fee' => '0', 'limit' => '100', 'max_cards' => '2',
            'program' => 'COMMERCIAL',
        ])->assertRedirect(route('admin.acquiring.virtual-cards.ordering', ['mode' => 'live']))
            ->assertSessionHasNoErrors();
        $profile = app(VirtualCardSettings::class)->refresh()->profile('live');
        $this->assertSame(1, $profile['max_cards']);
        $this->assertSame(350, $profile['company_fee_cents']);
        $this->assertSame('test-key', $profile['api_key']);
    }

    public function test_admin_explains_missing_live_ordering_requirements_without_contacting_airwallex(): void
    {
        $settings = app(VirtualCardSettings::class);
        $settings->setProfile('live', array_replace($settings->profile('live'), [
            'enabled' => false, 'program' => '', 'webhook_secret' => '', 'remote_secret' => '',
        ]));
        $settings->save();
        $admin = $this->user('ordering-admin', 0);
        config(['issuing.live.members' => ['']]);
        $admin->update(['role' => UserRole::ADMIN]);
        $this->actingAs($admin)->withoutVite();

        $this->get(route('admin.acquiring.virtual-cards.ordering', ['mode' => 'live']))
            ->assertOk()->assertSee('New card orders are currently paused.')->assertSee('Approved issuing program: Missing')
            ->assertSee('Company member list: Missing')
            ->assertSee('Webhook Secret: Missing')
            ->assertSee('Remote Authorization shared secret: Missing');

        $this->post(route('admin.acquiring.virtual-cards.update'), [
            'mode' => 'live', 'return_to' => 'ordering', 'action' => 'save', 'enabled' => '1',
        ])->assertSessionHasErrors(['program', 'webhook_secret', 'remote_secret']);
        Http::assertNothingSent();
        $this->assertFalse(app(VirtualCardSettings::class)->refresh()->profile('live')['enabled']);

        $this->post(route('admin.acquiring.virtual-cards.update'), [
            'mode' => 'live', 'return_to' => 'ordering', 'action' => 'save', 'enabled' => '0',
            'program' => 'COMMERCIAL', 'remote_secret' => 'new-remote-secret',
        ])->assertSessionHasNoErrors();
        $profile = app(VirtualCardSettings::class)->refresh()->profile('live');
        $this->assertFalse($profile['enabled']);
        $this->assertSame('COMMERCIAL', $profile['program']);
        $this->assertSame('new-remote-secret', $profile['remote_secret']);
    }

    public function test_test_card_uses_its_original_mode_after_switch_and_cannot_credit_the_wallet(): void
    {
        $settings = app(VirtualCardSettings::class);
        $settings->airwallex = array_replace($settings->profile('test'), [
            'enabled' => true, 'company_fee_cents' => 500, 'program' => 'COMMERCIAL', 'client_id' => 'sandbox-client',
            'api_key' => 'sandbox-key', 'webhook_secret' => 'sandbox-hook', 'remote_secret' => 'sandbox-remote',
            'created_by' => 'Sandbox Requester', 'account_id' => 'acct_demo',
        ]);
        $settings->airwallex_mode = 'test';
        $settings->save();
        cache()->put($settings->probeKey('test'), 'ready', 180);
        $user = $this->user('mode-test-user', 0);
        Http::fake([
            self::SANDBOX.'authentication/login' => Http::response(['token' => 'sandbox-token']),
            self::SANDBOX.'issuing/config' => Http::response($this->remoteConfig('test')),
            self::SANDBOX.'issuing/cardholders/create' => Http::response(['cardholder_id' => 'holder-01', 'status' => 'READY', 'type' => 'DELEGATE', 'email' => $user->email]),
            self::SANDBOX.'issuing/cards/create' => Http::response($this->issuerCard('ACTIVE')),
            self::SANDBOX.'issuing/cards/provider-card/limits' => Http::response(['currency' => 'USD', 'limits' => []]),
        ]);
        $this->actingAs($user);
        $input = $this->order();
        $id = $this->actingAs($user)->postJson(self::ENDPOINT, $input)->assertAccepted()
            ->assertJsonPath('data.provider_mode', 'test')->assertJsonPath('data.status', 'active')->json('data.id');
        $settings->airwallex_mode = 'live';
        $settings->save();
        $this->postJson(self::ENDPOINT, $input)->assertAccepted()->assertJsonPath('data.id', $id);
        $this->postJson(self::ENDPOINT, [...$input, 'request_id' => (string) Str::uuid()])->assertUnprocessable()->assertJsonValidationErrors('request_id');
        $this->getJson(self::ENDPOINT.'/'.$id)->assertOk()->assertJsonPath('data.available_cents', 500)
            ->assertJsonPath('data.spendable_cents', null);
        Http::assertSent(fn (Request $request) => $request->url() === self::SANDBOX.'issuing/cards/create'
            && $request['created_by'] === 'Sandbox Requester');
        Http::assertSent(fn (Request $request) => $request->url() === self::SANDBOX.'issuing/cards/provider-card/limits');

        $this->activeCard($user);
        $activity = app(CardActivity::class);
        $refund = ['id' => 'same-tx', 'card_id' => 'provider-card', 'status' => 'CLEARED',
            'billing_amounts' => ['currency' => 'USD', 'total_credited' => 3]];
        $activity->apply($refund, 'test');
        $this->assertSame(0, WalletTransaction::count());
        $this->assertSame(-200, (int) DB::table('virtual_card_test_postings')->sum('delta_cents'));
        $activity->apply($refund, 'live');
        $this->assertSame(1, WalletTransaction::count());
        $this->assertDatabaseHas('virtual_card_transactions', ['id' => 'same-tx', 'card_id' => $id]);
        $this->assertDatabaseHas('virtual_card_transactions', ['id' => 'live:same-tx']);
    }

    private function reservedIssuer(object $state): void
    {
        config(['issuing.live.allow_reserved_orders' => true]);
        $settings = app(VirtualCardSettings::class);
        $settings->setProfile('live', array_replace($settings->profile('live'), [
            'funding' => 'reserved', 'remote_secret' => '', 'max_cards' => 2, 'company_fee_cents' => 100,
        ]));
        $settings->save();
        cache()->put($settings->probeKey('live'), 'ready', 180);
        $state->updates = 0;
        $state->cards = [];
        Http::fake(function (Request $request) use ($state) {
            $path = str_replace(self::ISSUER, '', $request->url());
            if ($path === 'authentication/login') return Http::response(['token' => 'fake']);
            if ($path === 'issuing/config') return Http::response(['spending_limit_settings' => []]);
            if ($path === 'issuing/pantokens/create') return Http::response(['token' => 'isolated-test-token']);
            if (str_starts_with($path, 'issuing/card_transactions/')) return Http::response($state->transaction);
            if ($path === 'issuing/cardholders/create') {
                return Http::response(['cardholder_id' => 'holder', 'type' => 'DELEGATE', 'email' => $request['email'], 'status' => 'READY']);
            }
            if ($path === 'issuing/cards/create') {
                if ($state->reject ?? false) return Http::response(['code' => 'card_rejected'], 422);
                $key = 'card-'.count($state->cards);
                return Http::response($state->cards[$key] = array_replace($this->issuerCard('ACTIVE'), [
                    'card_id' => $key, 'authorization_controls' => $request['authorization_controls'],
                ]));
            }
            if (!preg_match('~^issuing/cards/(card-[0-9]+)(/limits|/update)?$~', $path, $match)) {
                throw new \LogicException('Unexpected issuer request');
            }
            $key = $match[1];
            if (($match[2] ?? '') === '/update') {
                $state->updates++;
                if (isset($request['card_status'])) {
                    $state->cards[$key]['card_status'] = $request['card_status'];
                } else {
                    if (($state->rejectUpdate ?? '') === $key) return Http::response(['code' => 'invalid_amount'], 422);
                    $state->cards[$key]['authorization_controls'] = $request['authorization_controls'];
                }
                if ($state->timeout ?? false) return Http::response([], 504);
            }
            if (($match[2] ?? '') === '/limits') {
                $limits = $state->cards[$key]['authorization_controls']['transaction_limits']['limits'];
                return Http::response(['currency' => 'USD', 'limits' => array_map(fn ($item) => [
                    'remaining' => $item['amount'] - ($state->spent ?? 0), 'interval' => $item['interval'],
                ], $limits)]);
            }
            return Http::response($state->cards[$key]);
        });
    }

    public function test_reserved_checkout_locks_budget_and_handles_payment_reversal_and_refund(): void
    {
        $this->reservedIssuer($state = new \stdClass());
        $this->actingAs($owner = $this->user('budget-holder', 403));
        $owner->wallet()->update(['balance' => 403.20]);
        $this->postJson(self::ENDPOINT, $this->order(40221))->assertUnprocessable();
        $input = $this->order(40220);
        $this->postJson(self::ENDPOINT, $input + ['budget_cents' => 100])->assertUnprocessable();
        $id = $this->postJson(self::ENDPOINT, $input)->assertAccepted()->assertJsonPath('data.status', 'active')->json('data.id');
        $this->postJson(self::ENDPOINT, $input)->assertJsonPath('data.id', $id);
        $this->assertCount(1, $state->cards);
        $this->assertSame([5000, 402.2], array_column($state->cards['card-0']['authorization_controls']['transaction_limits']['limits'], 'amount'));
        $this->getJson(self::ENDPOINT.'/'.$id)->assertJsonPath('data.available_cents', 0)->assertJsonPath('data.spendable_cents', 40220);
        $ledger = app(WalletPostingService::class);
        try {
            $ledger->post($owner, 1, TransactionDirection::OUTGOING, TransactionType::PAYMENT);
            $this->fail('Reserved funds must not be used for wallet payments');
        } catch (ValidationException) {
            $this->assertSame(0, $ledger->availableCents($owner->wallet()->first()));
        }
        $apply = fn ($status, $pending, $debit, $credit = 0, $ref = 'purchase') => app(CardActivity::class)->apply([
            'id' => $ref, 'card_id' => 'card-0', 'status' => $status,
            'billing_amounts' => ['currency' => 'USD', 'total_pending' => $pending, 'total_debited' => $debit, 'total_credited' => $credit],
        ], 'live');
        $apply('AUTHORIZED', 100, 0);
        $apply('AUTHORIZED', 100, 0);
        $this->getJson(self::ENDPOINT.'/'.$id)->assertJsonPath('data.budget_cents', 30220);
        $apply('CLEARED', 0, 100);
        $apply('CLEARED', 0, 100);
        $apply('CLEARED', 0, 100, 25);
        $apply('CLEARED', 0, 100, 25);
        $apply('AUTHORIZED', 50, 0, 0, 'other');
        $apply('REVERSED', 0, 0, 0, 'other');
        $this->getJson(self::ENDPOINT.'/'.$id)->assertJsonPath('data.available_cents', 0)->assertJsonPath('data.budget_cents', 32720);
        $this->assertSame(3, WalletTransaction::count());
        $apply('CLEARED', 0, 328, 0, 'excess');
        $this->assertDatabaseHas('virtual_card_transactions', ['id' => 'live:excess', 'issue' => 'unreserved_settlement']);
        $this->assertSame(3, WalletTransaction::count());
    }

    public function test_reserved_company_card_fee_reveal_freeze_reorder_and_close(): void
    {
        $this->reservedIssuer($state = new \stdClass());
        $this->actingAs($user = $this->user('card-'.Str::lower(Str::random(8)), 11));
        $order = $this->order(1000, 'hridoy');
        $id = $this->postJson(self::ENDPOINT, $order)->assertAccepted()
            ->assertJsonPath('data.nickname', 'Test User')->assertJsonPath('data.replace_available', true)->json('data.id');
        $this->postJson(self::ENDPOINT, $order)->assertJsonPath('data.id', $id);
        Http::assertSent(fn (Request $req) => str_ends_with($req->url(), 'cards/create') && $req['nick_name'] === 'Test User');
        $path = self::ENDPOINT.'/'.$id;
        $this->getJson($path)->assertJsonPath('data.billing.name', 'Test User')
            ->assertJsonPath('data.available_cents', 0)->assertJsonPath('data.spendable_cents', 1000);
        $this->assertSame(10.0, (float) $user->wallet()->first()->balance->getAmount());
        $this->getJson('/api/wallet/transactions')->assertOk()->assertSee('Virtual card order fee')
            ->assertJsonFragment(['card_last_four' => '1234']);
        $this->assertSame(1, WalletTransaction::count());
        $auth = ['current_password' => 'password'];
        $this->postJson($path.'/reveal')->assertOk()->assertSee('isolated-test-token');
        $this->postJson($path.'/status', ['action' => 'freeze'])->assertJsonPath('data.status', 'inactive');
        $this->postJson($path.'/reveal')->assertConflict();
        $this->postJson($path.'/status', ['action' => 'unfreeze'] + $auth)->assertJsonPath('data.status', 'active');
        $replace = ['action' => 'reorder', 'quoted_fee' => 100];
        $this->postJson($path.'/status', $replace + $auth)->assertUnprocessable();
        $replace['confirm'] = true;
        $this->postJson($path.'/status', $replace)->assertUnprocessable();
        $this->postJson($path.'/status', $replace + $auth)->assertUnprocessable();
        $this->assertSame('ACTIVE', $state->cards['card-0']['card_status']);
        $replace['replacement_acknowledged'] = true;
        $this->postJson($path.'/status', ['quoted_fee' => 50] + $replace + $auth)->assertConflict();
        $this->assertSame('ACTIVE', $state->cards['card-0']['card_status']);
        $this->postJson($path.'/status', $replace + $auth)->assertJsonPath('data.status', 'closed');
        $this->getJson(self::ENDPOINT)->assertJsonPath('data.available_cents', 1000);
        $this->assertSame(1, WalletTransaction::count());
        $new = $this->postJson(self::ENDPOINT, $this->order(500, 'hridoy'))->assertAccepted()
            ->assertJsonPath('data.status', 'active')->json('data.id');
        $this->assertNotSame($id, $new);
        $this->assertCount(2, $state->cards);
        $this->getJson(self::ENDPOINT)->assertJsonPath('data.available_cents', 400);
        $this->postJson(self::ENDPOINT.'/'.$new.'/status', ['action' => 'cancel', 'confirm' => true] + $auth)
            ->assertJsonPath('data.status', 'closed');
        $this->getJson(self::ENDPOINT)->assertJsonPath('data.available_cents', 900);
        $this->assertSame(2, WalletTransaction::count());
    }

    public function test_reserved_signed_events_and_one_thousand_small_settlements_reconcile_without_double_charging(): void
    {
        $this->reservedIssuer($state = new \stdClass());
        $this->actingAs($user = $this->user('card-'.Str::lower(Str::random(8)), 11));
        $id = $this->postJson(self::ENDPOINT, $this->order(1000, 'hridoy'))->assertAccepted()->json('data.id');
        \Illuminate\Support\Facades\Event::fake([\App\Events\Wallet\CardChanged::class]);
        $send = function ($status, $tx, $amounts) use ($state) {
            $state->transaction = ['id' => $tx, 'card_id' => 'card-0', 'status' => $status,
                'billing_amounts' => ['currency' => 'USD'] + $amounts];
            $payload = json_encode(['account_id' => 'acct_sandbox', 'name' => 'issuing.card_transaction.'.strtolower($status),
                'id' => (string) Str::uuid(), 'data' => $state->transaction]);
            $stamp = (string) now()->getTimestampMs();
            for ($i = 0; $i < 2; $i++) {
                $this->call('POST', route('airwallex.live.webhook'), [], [], [], [
                    'CONTENT_TYPE' => 'application/json', 'HTTP_X_TIMESTAMP' => $stamp,
                    'HTTP_X_SIGNATURE' => hash_hmac('sha256', $stamp.$payload, 'test-webhook'),
                ], $payload)->assertOk();
            }
        };
        $send('VERIFIED', 'verification', []);
        $send('DECLINED', 'decline', ['total_declined' => 3]);
        $send('AUTHORIZED', 'one', ['total_pending' => 0.01]);
        $this->assertSame(1, WalletTransaction::count());
        $this->getJson(self::ENDPOINT.'/'.$id)->assertJsonPath('data.budget_cents', 999);
        $send('CLEARED', 'one', ['total_debited' => 0.01]);
        $this->assertSame(2, WalletTransaction::count());
        $this->getJson('/api/wallet/transactions')->assertSee('Virtual card purchase');
        $activity = app(CardActivity::class);
        for ($i = 2; $i <= 1000; $i++) {
            $entry = ['id' => (string) Str::uuid(), 'card_id' => 'card-0', 'status' => 'CLEARED',
                'billing_amounts' => ['currency' => 'USD', 'total_debited' => 0.01]];
            $activity->apply($entry, 'live');
            $activity->apply($entry, 'live');
        }
        $this->assertDatabaseCount('virtual_card_transactions', 1002);
        $this->assertSame(1001, WalletTransaction::count());
        $this->getJson('/api/wallet/transactions')->assertOk()->assertJsonCount(1001, 'data.today')
            ->assertSee('Virtual card order fee')->assertSee('Virtual card purchase');
        $this->assertSame(0, (int) $user->wallet()->first()->virtual_card_reserved_cents);
        $this->assertSame(0.0, (float) $user->wallet()->first()->balance->getAmount());
        $this->getJson(self::ENDPOINT.'/'.$id.'/activity')->assertJsonCount(20, 'data.items')->assertJsonPath('data.has_more', true);
        \Illuminate\Support\Facades\Event::assertDispatchedTimes(\App\Events\Wallet\CardChanged::class, 1003);
    }

    public function test_two_three_and_five_dollar_purchases_use_only_the_reserved_ten_dollars(): void
    {
        $this->reservedIssuer($state = new \stdClass());
        $this->actingAs($owner = $this->user('purchases-'.Str::lower(Str::random(6)), 16));
        $id = $this->postJson(self::ENDPOINT, $this->order(1000, 'hridoy'))->assertAccepted()->json('data.id');
        $state->spent = 0;
        foreach ([2, 3, 5] as $amount) {
            $tx = ['id' => (string) Str::uuid(), 'card_id' => 'card-0'];
            $state->spent += $amount;
            foreach (['AUTHORIZED', 'CLEARED'] as $status) {
                $field = $status === 'AUTHORIZED' ? 'total_pending' : 'total_debited';
                $data = $tx + ['status' => $status, 'billing_amounts' => ['currency' => 'USD', $field => $amount]];
                app(CardActivity::class)->apply($data, 'live');
                app(CardActivity::class)->apply($data, 'live');
                $this->getJson(self::ENDPOINT.'/'.$id)->assertJsonPath('data.available_cents', 500)
                    ->assertJsonPath('data.spendable_cents', 1000 - $state->spent * 100);
            }
        }
        $this->assertSame(4, WalletTransaction::count());
        $this->assertSame(5.0, (float) $owner->wallet()->first()->balance->getAmount());
        $this->assertSame(0, (int) $owner->wallet()->first()->virtual_card_reserved_cents);
    }

    public function test_reserved_rejected_issue_releases_fee_and_budget(): void
    {
        $this->reservedIssuer((object) ['reject' => true]);
        $this->actingAs($this->user('reject-reserve', 10));
        $this->postJson(self::ENDPOINT, $this->order(900))->assertJsonPath('data.status', 'failed');
        $this->getJson(self::ENDPOINT)->assertJsonPath('data.available_cents', 1000);
        $this->assertDatabaseCount('virtual_card_reservations', 0);
        $this->assertSame(0, WalletTransaction::count());
    }

    public function test_reserved_moves_scope_replays_ambiguous_updates_and_second_leg_failure(): void
    {
        $this->reservedIssuer($state = new \stdClass());
        $this->actingAs($owner = $this->user('move-holder', 100));
        $one = $this->postJson(self::ENDPOINT, $this->order(1000))->assertAccepted()->json('data.id');
        // Two previously issued cards must still support transfers after the order limit changes.
        $existing = VirtualCard::findOrFail($one);
        $existing->update(['status' => 'closed']);
        $two = $this->postJson(self::ENDPOINT, $this->order(500))->assertAccepted()->json('data.id');
        $existing->update(['status' => 'active']);
        $path = self::ENDPOINT.'/'.$one;
        $move = fn ($direction, $amount) => ['request_id' => (string) Str::uuid(), 'direction' => $direction,
            'amount_cents' => $amount, 'current_password' => 'password'];
        $add = $move('add', 200);
        $this->actingAs($this->user('outsider', 10))->postJson($path.'/move', $add)->assertNotFound();
        $this->actingAs($owner)->postJson($path.'/move', ['current_password' => 'bad'] + $add)->assertUnprocessable();
        $this->postJson($path.'/move', $move('return', 1001))->assertUnprocessable();
        $this->postJson($path.'/move', $add)->assertOk()->assertJsonPath('data.phase', 'done');
        $this->postJson($path.'/move', $add)->assertOk();
        $this->postJson($path.'/move', ['amount_cents' => 201] + $add)->assertConflict();
        $this->assertSame(1, $state->updates);
        $this->postJson($path.'/move', $move('transfer', 300) + ['destination' => $two])->assertOk()->assertJsonPath('data.phase', 'done');
        $this->getJson($path)->assertJsonPath('data.budget_cents', 900)->assertJsonPath('data.available_cents', 8100);
        $this->getJson(self::ENDPOINT.'/'.$two)->assertJsonPath('data.budget_cents', 800);
        $this->travel(65)->seconds();
        $state->timeout = true;
        $return = $move('return', 400);
        $this->postJson($path.'/move', $return)->assertAccepted()->assertJsonPath('data.phase', 'pending');
        $this->getJson($path)->assertJsonPath('data.available_cents', 8100)->assertJsonPath('data.budget_pending', true);
        $state->timeout = false;
        $this->postJson($path.'/move', $return)->assertOk()->assertJsonPath('data.phase', 'done');
        $this->assertSame(4, $state->updates);
        $this->getJson($path)->assertJsonPath('data.available_cents', 8500);
        $state->rejectUpdate = 'card-1';
        $this->postJson($path.'/move', $move('transfer', 200) + ['destination' => $two])->assertOk()->assertJsonPath('data.phase', 'returned');
        $this->getJson($path)->assertJsonPath('data.budget_cents', 300)->assertJsonPath('data.available_cents', 8700);
        $this->getJson(self::ENDPOINT.'/'.$two)->assertJsonPath('data.budget_cents', 800);
    }

    public function test_reserved_close_only_returns_confirmed_unused_funds(): void
    {
        $this->reservedIssuer($state = new \stdClass());
        $this->actingAs($this->user('close-budget', 10));
        $id = $this->postJson(self::ENDPOINT, $this->order(900))->assertAccepted()->json('data.id');
        $state->spent = 2;
        $this->postJson(self::ENDPOINT.'/'.$id.'/status', [
            'action' => 'cancel', 'confirm' => true, 'current_password' => 'password',
        ])->assertOk()->assertJsonPath('data.status', 'closed');
        $this->getJson(self::ENDPOINT)->assertJsonPath('data.available_cents', 0);
        $payment = ['id' => 'late', 'card_id' => 'card-0', 'status' => 'AUTHORIZED',
            'billing_amounts' => ['currency' => 'USD', 'total_pending' => 2]];
        app(CardActivity::class)->apply($payment, 'live');
        $budgets = app(\App\Services\Issuing\CardBudgets::class);
        $budgets->releaseClosed(VirtualCard::findOrFail($id));
        $budgets->releaseClosed(VirtualCard::findOrFail($id));
        $this->getJson(self::ENDPOINT)->assertJsonPath('data.available_cents', 700);
        $payment['status'] = 'REVERSED';
        $payment['billing_amounts']['total_pending'] = 0;
        app(CardActivity::class)->apply($payment, 'live');
        $this->getJson(self::ENDPOINT)->assertJsonPath('data.available_cents', 900);
    }

    public function test_reserved_admin_requires_account_members_and_issuer_limits_without_changing_shared_config(): void
    {
        $admin = $this->user('funding-admin', 0);
        $admin->update(['role' => UserRole::ADMIN]);
        $this->actingAs($admin)->withoutVite();
        $url = route('admin.acquiring.virtual-cards.update');
        $input = ['mode' => 'live', 'action' => 'save', 'return_to' => 'ordering', 'funding' => 'reserved', 'enabled' => '1'];
        $settings = app(VirtualCardSettings::class);
        $settings->setProfile('live', array_replace($settings->profile('live'), [
            'funding' => 'reserved', 'remote_secret' => '', 'enabled' => true,
        ]));
        $settings->save();
        $this->assertFalse($settings->ordering('live'));
        $this->get(route('admin.acquiring.virtual-cards.ordering', ['mode' => 'live']))->assertOk()
            ->assertSee('New card orders are currently paused.')
            ->assertSee(__('virtual_cards.remote_required'));
        config(['issuing.live.members' => [], 'issuing.live.account' => 'other']);
        $this->post($url, $input)->assertSessionHasErrors(['members', 'company', 'funding']);
        $settings->refresh()->setProfile('live', array_replace($settings->profile('live'), ['enabled' => false]));
        $settings->save();
        config(['issuing.live.allow_reserved_orders' => true]);
        Http::assertNothingSent();
        config(['issuing.live.members' => [(string) $admin->id], 'issuing.live.account' => 'acct_sandbox']);
        Http::fake([
            self::ISSUER.'authentication/login' => Http::response(['token' => 'fake']),
            self::ISSUER.'issuing/config' => Http::sequence()->push($this->remoteConfig('live'))->push(['spending_limit_settings' => []]),
            self::ISSUER.'issuing/*' => Http::response(['items' => []]),
        ]);
        $this->post($url, $input)->assertSessionHasErrors('enabled');
        $this->assertFalse($settings->refresh()->ordering('live'));
        $this->post($url, $input)->assertSessionHasNoErrors();
        cache()->put($settings->probeKey('live'), 'ready', 180);
        $this->assertTrue($settings->refresh()->ordering('live'));
        $this->get(route('admin.acquiring.virtual-cards.ordering', ['mode' => 'live']))
            ->assertOk()->assertDontSee('Remote Authorization shared secret: Missing')->assertSee('Reserved wallet funds');
        Http::assertNotSent(fn (Request $req) => $req->method() === 'POST' && str_contains($req->url(), '/issuing/'));
    }

    private function remoteConfig(string $mode): array
    {
        return ['remote_auth_settings' => ['enabled' => true, 'version' => 2, 'default_action' => 'DECLINED',
            'url' => route(VirtualCardSettings::callbackRoute('remote-authorization', $mode))]];
    }

    public function test_linked_orders_are_limited_per_owner_and_reserve_each_wallet_separately(): void
    {
        Queue::fake();
        $settings = app(VirtualCardSettings::class);
        $settings->setProfile('live', array_replace($settings->profile('live'), [
            'funding' => 'linked', 'remote_secret' => '', 'company_fee_cents' => 100, 'max_cards' => 3,
        ]));
        $settings->save();
        config(['issuing.live.allow_legacy_linked_orders' => true]);
        cache()->put($settings->probeKey('live'), 'ready', 180);
        Http::fake([
            self::ISSUER.'authentication/login' => Http::response(['token' => 'fake']),
            self::ISSUER.'issuing/cardholders/create' => fn (Request $request) => Http::response([
                'cardholder_id' => 'holder-'.md5($request['email']), 'status' => 'READY', 'type' => 'DELEGATE', 'email' => $request['email'],
            ]),
            self::ISSUER.'issuing/config' => Http::response([], 503),
        ]);
        foreach (['linked-owner-a', 'linked-owner-b'] as $name) {
            $this->actingAs($user = $this->user($name, 20));
            $this->getJson(self::ENDPOINT)->assertJsonPath('data.max_cards', 1)->assertJsonPath('data.used_slots', 0);
            $order = $this->order();
            $id = $this->postJson(self::ENDPOINT, $order)->assertAccepted()->json('data.id');
            $this->postJson(self::ENDPOINT, $order)->assertJsonPath('data.id', $id);
            $wallet = $user->wallet()->firstOrFail();
            $this->assertDatabaseHas('virtual_cards', ['id' => $id, 'user_id' => $user->id,
                'wallet_id' => $wallet->id, 'funded_limit_cents' => 0]);
            $this->assertSame(100, (int) $wallet->virtual_card_reserved_cents);
            foreach (['active', 'inactive', 'blocked'] as $status) {
                VirtualCard::findOrFail($id)->update(['status' => $status]);
                $this->getJson(self::ENDPOINT)->assertJsonPath('data.used_slots', 1)->assertJsonPath('data.can_apply', false);
                $this->postJson(self::ENDPOINT, $this->order())->assertUnprocessable();
            }
            VirtualCard::findOrFail($id)->update(['status' => 'closed']);
            $this->getJson(self::ENDPOINT)->assertJsonPath('data.used_slots', 0)->assertJsonPath('data.can_apply', true);
            $next = $this->order();
            $nextId = $this->postJson(self::ENDPOINT, $next)->assertAccepted()->json('data.id');
            $this->assertNotSame($id, $nextId);
            $this->postJson(self::ENDPOINT, $next)->assertJsonPath('data.id', $nextId);
            $this->assertSame(200, (int) $wallet->refresh()->virtual_card_reserved_cents);
        }
        $this->assertDatabaseCount('virtual_cards', 4);
    }

    public function test_two_remote_cards_share_a_single_wallet_hold(): void
    {
        $this->actingAs($user = $this->user('shared-cards', 20));
        $first = $this->activeCard($user);
        $second = $first->replicate();
        $second->id = (string) Str::uuid();
        $second->client_request_id = (string) Str::uuid();
        $second->provider_id = 'second-card';
        $second->save();
        $activity = app(CardActivity::class);
        foreach ([$first, $second] as $card) {
            $this->assertSame($card->is($first), $activity->authorize([
                'card_id' => $card->provider_id, 'card_transaction_id' => $card->provider_id,
                'card_transaction_event_id' => 'event-'.$card->provider_id, 'transaction_type' => 'AUTHORIZATION',
                'transaction_category' => 'PURCHASE', 'transaction_currency' => 'USD', 'transaction_amount' => 15,
            ], 'nonce-'.$card->provider_id, 'live'));
        }
        $this->getJson('/api/wallet/data')->assertJsonPath('data.pending_card_cents', 1500)->assertJsonPath('data.balance.raw', 5);
    }

    public function test_linked_debit_waits_for_confirmed_remaining_and_replays_once(): void
    {
        Queue::fake();
        $owner = $this->user('linked-hold', 100);
        $card = $this->activeCard($owner);
        $card->update(['issuer_account' => 'acct_sandbox', 'wallet_posting' => true, 'funded_limit_cents' => 0]);
        $ledger = app(WalletPostingService::class);
        $debit = fn () => $ledger->post($owner, 3000, TransactionDirection::OUTGOING, TransactionType::ADJUSTMENT, [], 'admin:retry');
        for ($attempt = 0; $attempt < 1000; $attempt++) {
            $this->assertInstanceOf(\App\Services\Wallet\PendingWalletDebit::class, $debit());
        }
        $this->assertDatabaseCount('linked_wallet_debits', 1);
        $this->assertSame(7000, $ledger->availableCents($owner->wallet()->first()));
        $this->actingAs($owner)->getJson('/api/wallet/transactions')->assertOk()->assertSee('pending');
        $this->assertDatabaseCount('wallet_transactions', 0);
        $remaining = 10000;
        $target = 10000;
        Http::fake(function (Request $request) use (&$remaining, &$target) {
            $url = $request->url();
            if (str_ends_with($url, '/authentication/login')) return Http::response(['token' => 'fake']);
            if (str_ends_with($url, '/limits')) return Http::response(['currency' => 'USD',
                'limits' => [['interval' => 'ALL_TIME', 'remaining' => $remaining / 100]]]);
            if (str_ends_with($url, '/update')) {
                $target = (int) round(100 * collect($request['authorization_controls']['transaction_limits']['limits'])
                    ->firstWhere('interval', 'ALL_TIME')['amount']);
            }

            return Http::response($this->issuerCard('ACTIVE') + ['authorization_controls' =>
                \App\Services\Issuing\CardOrders::controls(10000, 'MONTHLY', 'USD', $target)]);
        });
        $orders = app(\App\Services\Issuing\CardOrders::class);
        $orders->sync($card);
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->assertSame(7000, $target);
        $remaining = $target;
        $orders->sync($card);
        $orders->sync($card);
        $this->assertInstanceOf(WalletTransaction::class, $debit());
        $this->assertDatabaseCount('wallet_transactions', 1);
        $this->assertDatabaseHas('linked_wallet_debits', ['status' => 'completed', 'confirmed_cents' => 7000]);
        $this->assertSame(7000, $ledger->availableCents($owner->wallet()->first()));
    }

    public function test_linked_spendable_follows_authorizations_reversal_zero_and_redeposit(): void
    {
        Queue::fake();
        $this->actingAs($user = $this->user('linked-spending', 10));
        $ledger = app(WalletPostingService::class);
        $ledger->post($user, 100, TransactionDirection::OUTGOING, TransactionType::ADJUSTMENT, [], 'issue-fee');
        $card = $this->activeCard($user);
        $card->update(['issuer_account' => 'acct_sandbox', 'wallet_posting' => true, 'funded_limit_cents' => 0]);
        $activity = app(CardActivity::class);
        $event = fn ($id, $status, $pending, $spent) => [
            'id' => $id, 'card_id' => 'provider-card', 'status' => $status,
            'billing_amounts' => ['currency' => 'USD', 'total_pending' => $pending, 'total_debited' => $spent, 'total_credited' => 0],
        ];
        $balance = fn () => $ledger->availableCents($user->wallet()->first());
        $this->assertSame(900, $balance());
        $payment = $event('domain', 'AUTHORIZED', 5, 0);
        $activity->apply($payment, 'live');
        $activity->apply($payment, 'live');
        $this->assertSame(400, $balance());
        $this->getJson('/api/wallet/data')->assertOk()->assertJsonPath('data.balance.raw', 4);
        $this->getJson(self::ENDPOINT.'/'.$card->id.'/activity')->assertJsonPath('data.items.0.status', 'AUTHORIZED');
        $activity->apply($event('domain', 'REVERSED', 0, 0), 'live');
        $activity->apply($payment, 'live');
        $this->assertSame(900, $balance());
        $activity->apply($event('retry', 'AUTHORIZED', 5, 0), 'live');
        $activity->apply($event('retry', 'CLEARED', 0, 5), 'live');
        $activity->apply($event('retry', 'CLEARED', 0, 5), 'live');
        $this->assertSame(400, $balance());
        $activity->apply($event('decline', 'DECLINED', 0, 0), 'live');
        $this->assertSame(400, $balance());
        $activity->apply($event('last', 'AUTHORIZED', 4, 0), 'live');
        $this->assertSame(0, $balance());
        $spent = 900;
        $total = 900;
        Http::fake(function (Request $request) use (&$spent, &$total) {
            $url = $request->url();
            if (str_ends_with($url, '/authentication/login')) return Http::response(['token' => 'fake']);
            if (str_ends_with($url, '/limits')) return Http::response(['currency' => 'USD',
                'limits' => [['interval' => 'ALL_TIME', 'remaining' => ($total - $spent) / 100]]]);
            if (str_ends_with($url, '/update')) {
                $total = (int) round(100 * collect($request['authorization_controls']['transaction_limits']['limits'])
                    ->firstWhere('interval', 'ALL_TIME')['amount']);
            }

            return Http::response($this->issuerCard('ACTIVE') + ['authorization_controls' =>
                \App\Services\Issuing\CardOrders::controls(10000, 'MONTHLY', 'USD', $total)]);
        });
        $orders = app(\App\Services\Issuing\CardOrders::class);
        $orders->sync($card);
        $this->assertSame('active', $card->refresh()->status);
        $this->assertFalse($card->freeze_requested);
        $this->assertSame(0, $total - $spent);
        $activity->apply($event('last', 'CLEARED', 0, 4), 'live');
        $ledger->post($user, 10000, TransactionDirection::INCOMING, TransactionType::DEPOSIT, [], 'new-funds');
        $orders->sync($card);
        $this->assertSame(10000, $balance());
        $this->assertSame(10000, $total - $spent);
    }

    public function test_linked_transfer_replay_and_close_never_credit_the_recipient_twice(): void
    {
        Queue::fake();
        $owner = $this->user('linked-send', 10);
        $other = $this->user('linked-receive', 0);
        $card = $this->activeCard($owner);
        $card->update(['issuer_account' => 'acct_sandbox', 'wallet_posting' => true, 'funded_limit_cents' => 0]);
        $ledger = app(WalletPostingService::class);
        $send = fn () => $ledger->transfer($owner, $other->wallet()->first(), 800, 0, 'same-op');
        $this->assertInstanceOf(\App\Services\Wallet\PendingWalletDebit::class, $send());
        $this->assertSame(200, $ledger->availableCents($owner->wallet()->first()));
        $this->assertSame(0, $ledger->availableCents($other->wallet()->first()));
        $intent = \App\Services\Wallet\LinkedWalletDebits::pending($card->id);
        \App\Services\Wallet\LinkedWalletDebits::confirm($card, $intent->id, 200, 0);
        \App\Services\Wallet\LinkedWalletDebits::confirm($card, $intent->id, 200, 0);
        $this->assertNull($send());
        $this->assertSame(800, $ledger->availableCents($other->wallet()->first()));
        $this->assertDatabaseCount('wallet_transactions', 2);
        $ledger->transfer($owner, $other->wallet()->first(), 100, 0, 'second-op');
        $card->update(['status' => 'closed']);
        \App\Services\Wallet\LinkedWalletDebits::cancelClosed($card);
        $this->assertSame(200, $ledger->availableCents($owner->wallet()->first()));
        $this->assertSame(800, $ledger->availableCents($other->wallet()->first()));
    }

    public function test_linked_withdrawal_is_not_payable_while_a_provider_spend_is_missing(): void
    {
        Queue::fake();
        config(['wallet.withdraw.min_amount' => 1, 'wallet.withdraw.max_amount' => 100,
            'wallet.cashout.methods' => ['wire'], 'wallet.commission.withdraw' => 0]);
        $user = $this->user('linked-withdraw', 10);
        $this->actingAs($user);
        $card = $this->activeCard($user);
        $card->update(['issuer_account' => 'acct_sandbox', 'wallet_posting' => true, 'funded_limit_cents' => 0]);
        $service = new \App\Services\Wallet\CashoutService($user);
        $data = ['request_key' => (string) Str::uuid(), 'amount' => 8, 'payment_method' => 'wire', 'credentials' => 'example account'];
        $this->assertInstanceOf(\App\Services\Wallet\PendingWalletDebit::class, $service->createCashout($data));
        $this->assertInstanceOf(\App\Services\Wallet\PendingWalletDebit::class, $service->createCashout($data));
        $id = \App\Services\Wallet\LinkedWalletDebits::pending($card->id)->id;
        \App\Services\Wallet\LinkedWalletDebits::confirm($card, $id, 0, 800);
        $this->assertDatabaseCount('cashouts', 0);
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->assertSame(200, app(WalletPostingService::class)->availableCents($user->wallet()->first()));
        \App\Services\Wallet\LinkedWalletDebits::confirm($card, $id, 200, 0);
        \App\Services\Wallet\LinkedWalletDebits::confirm($card, $id, 200, 0);
        $this->assertDatabaseCount('cashouts', 1);
        $this->assertDatabaseCount('wallet_transactions', 1);
        $this->assertSame(200, app(WalletPostingService::class)->availableCents($user->wallet()->first()));
    }

    public function test_linked_issuer_settlement_can_overdraw_and_refund_same_wallet_once(): void
    {
        Queue::fake();
        $user = $this->user('linked-settlement', 1);
        $card = $this->activeCard($user);
        $card->update(['issuer_account' => 'acct_sandbox', 'wallet_posting' => true, 'funded_limit_cents' => 0]);
        $activity = app(CardActivity::class);
        $payment = ['id' => 'linked-payment', 'card_id' => 'provider-card', 'status' => 'CLEARED',
            'billing_amounts' => ['currency' => 'USD', 'total_pending' => 0, 'total_debited' => 1.5, 'total_credited' => 0]];
        $activity->apply($payment, 'live');
        $activity->apply($payment, 'live');
        $this->assertSame(0.0, (float) $user->wallet()->first()->balance->getAmount());
        $this->assertSame(50, (int) $user->wallet()->first()->virtual_card_debt_cents);
        $this->assertSame(2, WalletTransaction::count());
        $activity->apply([...$payment, 'billing_amounts' => [...$payment['billing_amounts'], 'total_credited' => 0.5]], 'live');
        $this->assertSame(0.0, (float) $user->wallet()->first()->balance->getAmount());
        $this->assertSame(0, (int) $user->wallet()->first()->virtual_card_debt_cents);
        $this->assertSame(4, WalletTransaction::count());
    }

    private function linkedOrders(int $fee): void
    {
        Queue::fake();
        $settings = app(VirtualCardSettings::class);
        $settings->setProfile('live', [...$settings->profile('live'),
            'funding' => 'linked', 'remote_secret' => '', 'company_fee_cents' => $fee,
        ]);
        $settings->save();
        config(['issuing.live.allow_legacy_linked_orders' => true]);
        cache()->put($settings->probeKey('live'), 'ready', 180);
    }

    public function test_linked_order_rejects_insufficient_funds_even_after_review(): void
    {
        $this->linkedOrders(100);
        $this->actingAs($user = $this->user('linked-short', 1));
        $order = $this->order();
        $user->wallet()->update(['balance' => 0.99]);
        $this->getJson(self::ENDPOINT)->assertJsonPath('data.can_apply', false)->assertJsonPath('data.order_blocker', 'balance_low');
        $this->postJson(self::ENDPOINT, $order)->assertUnprocessable()->assertJsonValidationErrors('fee_cents');
        $this->assertDatabaseCount('virtual_cards', 0);
        Http::assertNothingSent();
    }

    private function mockLinkedIssuer(array &$controls, string &$status): void
    {
        Http::fake(function (Request $request) use (&$controls, &$status) {
            $url = $request->url();
            if (str_ends_with($url, '/authentication/login')) return Http::response(['token' => 'fake']);
            if (str_ends_with($url, '/issuing/config')) return Http::response(['spending_limit_settings' => []]);
            if (str_ends_with($url, '/cardholders/create')) return Http::response([
                'cardholder_id' => 'holder-01', 'status' => 'READY', 'type' => 'DELEGATE', 'email' => $request['email'],
            ]);
            if (isset($request->data()['authorization_controls'])) {
                $controls = $request['authorization_controls'];
                $controls['transaction_limits']['limits'][] = ['amount' => 10000, 'interval' => 'PER_TRANSACTION'];
            }
            if (isset($request->data()['card_status'])) $status = $request['card_status'];
            if (str_ends_with($url, '/limits')) {
                $limits = array_map(fn ($row) => $row + ['remaining' => $row['amount']], $controls['transaction_limits']['limits']);
                return Http::response(['currency' => 'USD', 'limits' => $limits]);
            }
            return Http::response($this->issuerCard($status) + ['authorization_controls' => $controls]);
        });
    }

    public function test_missing_create_controls_are_read_from_the_same_card_before_freezing(): void
    {
        $this->linkedOrders(100);
        $this->actingAs($user = $this->user('linked-readback', 20));
        Http::fake([
            self::ISSUER.'authentication/login' => Http::response(['token' => 'fake']),
            self::ISSUER.'issuing/config' => Http::response(['spending_limit_settings' => []]),
            self::ISSUER.'issuing/cardholders/create' => Http::response([
                'cardholder_id' => 'holder-01', 'status' => 'READY', 'type' => 'DELEGATE', 'email' => $user->email,
            ]),
            self::ISSUER.'issuing/cards/create' => Http::response($this->issuerCard('ACTIVE')),
            self::ISSUER.'issuing/cards/provider-card' => Http::response($this->issuerCard('ACTIVE') + [
                'authorization_controls' => CardOrders::controls(500000, 'MONTHLY', 'USD', 1900),
            ]),
        ]);
        $this->postJson(self::ENDPOINT, $this->order())->assertJsonPath('data.status', 'active');
        $this->assertSame(1, WalletTransaction::count());
        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/update'));
    }

    public function test_an_unblocked_minimum_cap_is_not_accepted_for_an_empty_wallet(): void
    {
        $this->linkedOrders(0);
        $this->actingAs($user = $this->user('linked-unblocked', 0));
        $card = $this->issuerCard('ACTIVE') + ['authorization_controls' => CardOrders::controls(500000, 'MONTHLY', 'USD', 1)];
        Http::fake([
            self::ISSUER.'authentication/login' => Http::response(['token' => 'fake']),
            self::ISSUER.'issuing/config' => Http::response(['spending_limit_settings' => []]),
            self::ISSUER.'issuing/cardholders/create' => Http::response([
                'cardholder_id' => 'holder-01', 'status' => 'READY', 'type' => 'DELEGATE', 'email' => $user->email,
            ]),
            self::ISSUER.'issuing/cards/create' => Http::response($card),
            self::ISSUER.'issuing/cards/provider-card/limits' => Http::response([], 503),
            self::ISSUER.'issuing/cards/provider-card/update' => Http::response([...$card, 'card_status' => 'INACTIVE']),
        ]);
        $this->postJson(self::ENDPOINT, $this->order())->assertJsonPath('data.status', 'processing')
            ->assertJsonPath('data.issue', 'issuer_limit_unconfirmed');
        Http::assertSent(fn ($r) => ($r->data()['card_status'] ?? null) === 'INACTIVE');
        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    public static function linkedPrices(): array
    {
        return [[0, 0], [100, 1], [100, 20], [0, 20]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('linkedPrices')]
    public function test_linked_card_is_returned_immediately_and_only_charges_the_fee_once(int $fee, int $balance): void
    {
        $this->linkedOrders($fee);
        $this->actingAs($user = $this->user('linked-price', $balance));
        config(['issuing.live.members' => []]);
        $status = 'ACTIVE';
        $controls = [];
        $this->mockLinkedIssuer($controls, $status);
        $this->getJson(self::ENDPOINT)->assertJsonPath('data.can_apply', true);
        $order = $this->order();
        $id = $this->postJson(self::ENDPOINT, $order)->assertAccepted()->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.last_four', '1234')->json('data.id');
        $this->postJson(self::ENDPOINT, $order)->assertJsonPath('data.id', $id);
        $this->assertCount(1, Http::recorded(fn ($r) => str_ends_with($r->url(), '/cards/create')));
        $this->assertSame($fee ? 1 : 0, WalletTransaction::count());
        $this->assertDatabaseCount('virtual_card_memberships', 0);
        $this->getJson(self::ENDPOINT)->assertJsonPath('data.order_blocker', 'quota');
        $this->assertDatabaseCount('virtual_card_reservations', 0);
        $available = $balance * 100 - $fee;
        $this->getJson(self::ENDPOINT.'/'.$id)->assertJsonPath('data.available_cents', $available)
            ->assertJsonPath('data.spendable_cents', $available);
        if (!$available) {
            $this->assertContains(['transaction_scope' => 'ALL_TRANSACTIONS', 'usage_scope' => 'ALL'], $controls['blocked_transaction_usages']);
            app(WalletPostingService::class)->post($user, 1, TransactionDirection::INCOMING, TransactionType::DEPOSIT);
            app(CardOrders::class)->sync(VirtualCard::sole());
            $this->assertNotContains('ALL_TRANSACTIONS', array_column($controls['blocked_transaction_usages'], 'transaction_scope'));
            $this->getJson(self::ENDPOINT.'/'.$id)->assertJsonPath('data.spendable_cents', 1);
        }
        Http::assertNotSent(fn ($r) => isset($r->data()['card_status']));
        $this->postJson(self::ENDPOINT.'/'.$id.'/status', ['action' => 'freeze'])->assertOk()->assertJsonPath('data.status', 'inactive');
        app(WalletPostingService::class)->post($user, 100, TransactionDirection::INCOMING, TransactionType::DEPOSIT);
        app(CardOrders::class)->sync(VirtualCard::sole());
        $this->assertSame('INACTIVE', $status);
        $this->assertTrue(VirtualCard::sole()->freeze_requested);
    }

    public function test_reconcile_existing_auto_frozen_order_with_issuer_default_without_creating_or_charging_twice(): void
    {
        $this->linkedOrders(100);
        $this->actingAs($user = $this->user('existing-linked', 298));
        $user->wallet()->update(['balance' => 298.20]);
        $order = $this->order();
        $request = request();
        $request->setUserResolver(fn () => $user);
        $card = app(CardOrders::class)->create($request, $order['request_id']);
        $card->update(['provider_id' => 'provider-card', 'issue' => 'issuer_limit_unconfirmed',
            'wallet_auto_frozen' => true, 'freeze_requested' => true, 'limit_request_id' => (string) Str::uuid(),
            'limit_target_cents' => 29720]);
        $controls = CardOrders::controls(500000, 'MONTHLY', 'USD', 29720);
        $controls['transaction_limits']['limits'][] = ['interval' => 'PER_TRANSACTION', 'amount' => 10000];
        $status = 'INACTIVE';
        $this->mockLinkedIssuer($controls, $status);
        app(CardOrders::class)->sync($card);
        app(CardOrders::class)->sync($card);
        $this->assertSame('ACTIVE', $status);
        $this->assertFalse($card->refresh()->freeze_requested);
        $this->assertNull($card->issue);
        $this->assertNull($card->limit_request_id);
        $this->assertSame(1, WalletTransaction::count());
        $this->assertDatabaseCount('virtual_card_reservations', 0);
        $this->getJson(self::ENDPOINT.'/'.$card->id)->assertJsonPath('data.spendable_cents', 29720);
        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/cards/create'));
        $data = ['card_id' => 'provider-card', 'authorization_controls' => $controls];
        $this->assertTrue(CardBudgets::matches($data, $card, 29720));
        $this->assertFalse(CardBudgets::matches($data, $card, 29719));
        $data['authorization_controls']['transaction_limits']['limits'][] = ['amount' => 1, 'interval' => 'ALL_TIME'];
        $this->assertFalse(CardBudgets::matches($data, $card, 29720));
    }

    public function test_linked_users_can_apply_after_verification_and_deposit_without_a_roster(): void
    {
        $this->linkedOrders(100);
        $user = $this->user('linked-new', 0);
        config(['issuing.live.members' => []]);
        $this->actingAs($user);
        $user->update(['email_verified_at' => null]);
        $this->getJson(self::ENDPOINT)->assertJsonPath('data.order_blocker', 'verify_email');
        $user->update(['email_verified_at' => now()]);
        $this->getJson(self::ENDPOINT)->assertJsonPath('data.order_blocker', 'balance_low')
            ->assertJsonPath('data.eligible_member', true)->assertJsonPath('data.can_apply', false);
        app(WalletPostingService::class)->post($user, 100, TransactionDirection::INCOMING, TransactionType::DEPOSIT);
        $this->getJson(self::ENDPOINT)->assertJsonPath('data.can_apply', true);
        $user->wallet()->update(['payment_review_required' => true]);
        $this->getJson(self::ENDPOINT)->assertJsonPath('data.order_blocker', 'wallet_ineligible');
        $this->assertDatabaseCount('virtual_card_memberships', 0);
        $this->assertDatabaseCount('virtual_cards', 0);
        Http::assertNothingSent();
    }

    public function test_linked_restriction_blocks_an_existing_draft_and_restore_does_not_grant_roster_membership(): void
    {
        $this->linkedOrders(100);
        $admin = $this->user('linked-admin', 0);
        $admin->update(['role' => UserRole::ADMIN]);
        $user = $this->user('linked-restricted', 20);
        config(['issuing.live.members' => []]);
        $this->actingAs($user);
        $order = $this->order();
        $path = route('admin.acquiring.virtual-cards.membership');
        $input = ['mode' => 'live', 'user_id' => $user->id, 'account' => 'acct_sandbox'];
        $this->actingAs($admin)->withoutVite();
        $this->post($path, $input + ['decision' => 'approve', 'confirmed' => 1])->assertConflict();
        $this->post($path, $input + ['decision' => 'revoke'])->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($user)->getJson(self::ENDPOINT)->assertJsonPath('data.order_blocker', 'access_restricted');
        $this->postJson(self::ENDPOINT, $order)->assertForbidden();
        $this->assertDatabaseCount('virtual_cards', 0);
        $this->actingAs($admin)->get(route('admin.acquiring.virtual-cards.ordering', ['mode' => 'live', 'member' => $user->id]))
            ->assertOk()->assertSee(__('virtual_cards.restore_access'))->assertDontSee(__('virtual_cards.member_approve'));
        $this->post($path, $input + ['decision' => 'restore'])->assertSessionHasErrors('confirmed');
        $this->post($path, $input + ['decision' => 'restore', 'confirmed' => 1])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('virtual_card_memberships', 0);
        $this->actingAs($user)->getJson(self::ENDPOINT)->assertJsonPath('data.can_apply', true);
        Http::assertNothingSent();
    }

    public function test_admin_can_grant_verified_program_access_to_a_specific_user_and_revoke_it(): void
    {
        $admin = $this->user('card-program-admin', 0);
        $admin->update(['role' => UserRole::ADMIN]);
        $member = $this->user('new-member', 20);
        config(['issuing.live.members' => [(string) $admin->id]]);
        $path = route('admin.acquiring.virtual-cards.membership');
        $input = ['mode' => 'live', 'user_id' => $member->id, 'account' => 'acct_sandbox', 'decision' => 'approve'];
        $this->actingAs($member)->getJson(self::ENDPOINT)->assertJsonPath('data.order_blocker', 'approval_required');
        $this->post($path, $input + ['confirmed' => 1])->assertRedirect(route('admin.auth.login'));
        $this->assertDatabaseCount('virtual_card_memberships', 0);
        $this->actingAs($admin)->withoutVite();
        $this->get(route('admin.acquiring.virtual-cards.ordering', ['mode' => 'live', 'member' => $member->id]))
            ->assertOk()->assertSee(__('virtual_cards.member_approve'))->assertSee($member->email);
        $this->post($path, $input)->assertSessionHasErrors('confirmed');
        $this->post($path, [...$input, 'account' => 'other', 'confirmed' => 1])->assertConflict();
        $this->post($path, $input + ['confirmed' => 1])->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($member)->getJson(self::ENDPOINT)->assertJsonPath('data.can_apply', true);
        $this->actingAs($admin)->post($path, [...$input, 'decision' => 'revoke'])->assertRedirect();
        $this->actingAs($member)->getJson(self::ENDPOINT)->assertJsonPath('data.can_apply', false);
        Http::assertNothingSent();
    }

    public function test_linked_order_waits_for_verified_limits_and_card_status_follows_a_later_deposit(): void
    {
        Queue::fake();
        $settings = app(VirtualCardSettings::class);
        $settings->setProfile('live', array_replace($settings->profile('live'), [
            'funding' => 'linked', 'remote_secret' => '', 'company_fee_cents' => 100,
        ]));
        $settings->save();
        config(['issuing.live.allow_legacy_linked_orders' => true]);
        cache()->put($settings->probeKey('live'), 'ready', 180);
        $user = $this->user('linked-deposit', 2);
        $this->actingAs($user);
        $status = 'ACTIVE';
        $allTime = 900;
        $limitsAvailable = false;
        $controls = CardOrders::controls(500000, 'MONTHLY', 'USD', $allTime);
        Http::fake(function (Request $request) use (&$status, &$allTime, &$limitsAvailable, &$controls) {
            $url = $request->url();
            if (str_ends_with($url, '/authentication/login')) return Http::response(['token' => 'test-access-token']);
            if (str_ends_with($url, '/issuing/config')) return Http::response(['spending_limit_settings' => []]);
            if (str_ends_with($url, '/cardholders/create')) return Http::response([
                'cardholder_id' => 'holder-01', 'status' => 'READY', 'type' => 'DELEGATE', 'email' => $request['email'],
            ]);
            if (str_ends_with($url, '/cards/provider-card/limits')) {
                return $limitsAvailable ? Http::response(['currency' => 'USD',
                    'limits' => [['interval' => 'ALL_TIME', 'remaining' => $allTime / 100]]]) : Http::response([], 503);
            }
            if (str_ends_with($url, '/cards/provider-card/update')) {
                if ($request->data()['card_status'] ?? null) $status = $request['card_status'];
                if ($request->data()['authorization_controls'] ?? null) {
                    $controls = $request['authorization_controls'];
                    $allTime = (int) round(100 * collect($controls['transaction_limits']['limits'])
                        ->firstWhere('interval', 'ALL_TIME')['amount']);
                }
            }
            if (str_ends_with($url, '/cards/create') || str_ends_with($url, '/cards/provider-card')
                || str_ends_with($url, '/cards/provider-card/update')) {
                return Http::response($this->issuerCard($status) + ['authorization_controls' => $controls]);
            }
            return Http::response([], 404);
        });
        $this->postJson(self::ENDPOINT, $this->order())->assertAccepted();
        $orders = app(\App\Services\Issuing\CardOrders::class);
        $orders->sync(VirtualCard::firstOrFail());
        $this->assertSame('processing', VirtualCard::firstOrFail()->status);
        $this->assertSame('issuer_limit_unconfirmed', VirtualCard::firstOrFail()->issue);
        $this->assertSame('INACTIVE', $status);
        $this->assertSame(100, (int) $user->wallet()->first()->virtual_card_reserved_cents);
        $this->assertSame(0, WalletTransaction::count());
        $limitsAvailable = true;
        $orders->sync(VirtualCard::firstOrFail());
        $orders->sync(VirtualCard::firstOrFail());
        $this->assertSame(100, $allTime);
        $this->assertSame('active', VirtualCard::firstOrFail()->status);
        $this->assertSame(1, WalletTransaction::count());
        $user->wallet()->update(['balance' => 0]);
        $orders->sync(VirtualCard::firstOrFail());
        $this->assertSame('active', VirtualCard::firstOrFail()->status);
        $this->assertTrue(VirtualCard::firstOrFail()->wallet_spending_paused);
        app(WalletPostingService::class)->post($user, 100, TransactionDirection::INCOMING, TransactionType::ADJUSTMENT);
        $orders->sync(VirtualCard::firstOrFail());
        $this->assertSame(100, $allTime);
        $this->assertSame('active', VirtualCard::firstOrFail()->status);
        $this->assertFalse(VirtualCard::firstOrFail()->wallet_spending_paused);
        $this->assertFalse(VirtualCard::firstOrFail()->freeze_requested);
    }

    private function issuerCard(string $status): array
    {
        return ['card_id' => 'provider-card', 'card_status' => $status, 'form_factor' => 'VIRTUAL',
            'card_number' => '************1234', 'name_on_card' => 'Test User', 'brand' => 'VISA'];
    }

    private function order(?int $budget = null, ?string $nickname = null): array
    {
        $draft = $this->postJson(self::ENDPOINT.'/draft', [
            'budget_cents' => $budget, 'nickname' => $nickname,
            'billing' => ['name' => 'Test User', 'country' => 'US', 'city' => 'New York', 'state' => 'NY',
                'line1' => '1 Sandbox Lane', 'postcode' => '10001'],
        ])->assertOk();

        return ['request_id' => $draft->json('data.request_id')];
    }

    public function test_invalid_postcode_explains_the_format_and_does_not_create_a_draft(): void
    {
        $this->actingAs($this->user('invalid-postcode', 10));
        foreach (['BD' => 'postcode_bd', 'IN' => 'postcode_in', 'US' => 'postcode_us', 'CA' => 'postcode_format'] as $country => $hint) {
            $this->postJson(self::ENDPOINT.'/draft', [
                'billing' => ['name' => 'Test User', 'country' => $country, 'city' => 'Test City', 'state' => 'Test',
                    'line1' => '1 Sandbox Lane', 'postcode' => '12!'],
            ])->assertUnprocessable()->assertJsonValidationErrors(['billing.postcode' => __('virtual_cards.'.$hint)]);
        }
        $this->assertDatabaseCount('virtual_card_drafts', 0);
        $this->assertDatabaseCount('virtual_cards', 0);
        Http::assertNothingSent();
    }

    public function test_checkout_is_bound_to_owner_price_and_expiry(): void
    {
        $owner = $this->user('checkout-owner', 10);
        $other = $this->user('other-user', 10);
        $this->actingAs($owner);
        $draft = $this->order();
        $this->actingAs($other)->postJson(self::ENDPOINT, $draft)->assertUnprocessable();
        $this->actingAs($owner)->postJson(self::ENDPOINT, $draft + ['fee_cents' => 1])->assertUnprocessable();
        $settings = app(VirtualCardSettings::class);
        $settings->airwallex_live = array_replace($settings->profile('live'), ['company_fee_cents' => 700]);
        $settings->save();
        cache()->put($settings->probeKey('live'), 'ready', 180);
        $this->getJson(self::ENDPOINT)->assertJsonPath('data.draft', null)->assertJsonPath('data.fee_cents', 700);
        $this->postJson(self::ENDPOINT, $draft)->assertUnprocessable();
        $draft = $this->order();
        $this->travel(31)->minutes();
        $this->postJson(self::ENDPOINT, $draft)->assertUnprocessable();
        config(['issuing.live.members' => []]);
        $this->getJson(self::ENDPOINT)->assertJsonPath('data.eligible_member', false);
        $this->assertDatabaseCount('virtual_cards', 0);
        Http::assertNothingSent();
    }

    public function test_early_card_webhook_is_deferred_until_issuer_id_is_linked(): void
    {
        $activity = app(CardActivity::class);
        $activity->record('live:webhook:early', 'pending-card', 'card');
        $job = new \App\Jobs\ProcessAirwallexReceipt('live:webhook:early');
        app()->call([$job, 'handle']);
        $this->assertDatabaseHas('virtual_card_receipts', [
            'id' => 'live:webhook:early', 'result' => 'awaiting_mapping', 'processed_at' => null,
        ]);
        Queue::fake();
        Http::fake([
            self::ISSUER.'authentication/login' => Http::response(['token' => 'test-access-token']),
            self::ISSUER.'issuing/card_transactions*' => Http::response(['items' => []]),
        ]);
        $this->artisan('virtual-cards:reconcile')->assertSuccessful();
        Queue::assertPushed(\App\Jobs\ProcessAirwallexReceipt::class, fn ($retry) => $retry->receiptId === 'live:webhook:early');
    }

    public function test_monthly_limit_replay_freeze_and_concurrent_spending(): void
    {
        $user = $this->user('monthly', 10);
        $card = $this->activeCard($user);
        $card->update(['issuer_account' => 'acct_sandbox', 'limit_cents' => 900]);
        $activity = app(CardActivity::class);
        $event = ['card_id' => $card->provider_id, 'account_id' => 'acct_sandbox', 'card_transaction_id' => 'buy',
            'card_transaction_event_id' => 'a', 'transaction_type' => 'AUTHORIZATION', 'transaction_category' => 'PURCHASE',
            'transaction_currency' => 'USD', 'transaction_amount' => 8];
        $this->assertTrue($activity->authorize($event, 'one', 'live'));
        $this->assertFalse($activity->authorize([...$event, 'transaction_amount' => 1], 'one', 'live'));
        $next = [...$event, 'card_transaction_id' => 'two', 'card_transaction_event_id' => 'b'];
        $this->assertFalse($activity->authorize($next, 'two', 'live'));
        $this->assertFalse($activity->authorize([...$next, 'transaction_amount' => 2, 'card_transaction_event_id' => 'c'], 'three', 'live'));
        $this->assertTrue($activity->authorize([...$event, 'transaction_type' => 'CLEARING', 'card_transaction_event_id' => 'd'], 'four', 'live'));
        $this->assertSame(800, (int) $user->wallet()->first()->virtual_card_reserved_cents);
        $this->travelTo(now('UTC')->startOfMonth()->addMonth());
        $this->assertSame(900, app(\App\Services\Issuing\CompanyCards::class)->monthlyRemaining($card));
        $this->assertSame(200, app(WalletPostingService::class)->availableCents($user->wallet()->first()));
        $card->update(['freeze_requested' => true]);
        $this->assertFalse($activity->authorize([...$next, 'transaction_amount' => 1, 'card_transaction_event_id' => 'e'], 'five', 'live'));
    }

    public function test_roster_revocation_and_specific_order_blockers_follow_the_active_account(): void
    {
        $owner = $this->user('member-lookup', 20);
        $this->actingAs($owner)->getJson(self::ENDPOINT)->assertJsonPath('data.order_blocker', null);
        $this->artisan('virtual-cards:member', ['mode' => 'live', 'user' => (string) $owner->id, 'decision' => 'revoke'])->assertSuccessful();
        $this->getJson(self::ENDPOINT)->assertJsonPath('data.ordering', true)
            ->assertJsonPath('data.order_blocker', 'approval_required')->assertJsonPath('data.eligible_member', false);
        $this->artisan('virtual-cards:member', ['mode' => 'live', 'user' => (string) $owner->id, 'decision' => 'approve'])->assertSuccessful();
        config(['issuing.live.members' => []]);
        $this->getJson(self::ENDPOINT)->assertJsonPath('data.eligible_member', true);
        $owner->wallet()->update(['balance' => 0]);
        $this->getJson(self::ENDPOINT)->assertJsonPath('data.order_blocker', 'balance_low');
        $owner->update(['email_verified_at' => null]);
        $this->getJson(self::ENDPOINT)->assertJsonPath('data.order_blocker', 'verify_email');
        $this->travel(181)->seconds();
        $this->getJson(self::ENDPOINT)->assertJsonPath('data.order_blocker', 'issuer_check_pending');
        Http::assertNothingSent();
    }

    public function test_admin_and_wallet_report_the_same_funding_gate_even_for_a_funded_member(): void
    {
        $admin = $this->user('policy-admin', 20);
        $admin->update(['role' => UserRole::ADMIN]);
        $settings = app(VirtualCardSettings::class);
        $settings->setProfile('live', [...$settings->profile('live'), 'funding' => 'linked']);
        $settings->save();
        config(['issuing.live.allow_legacy_linked_orders' => false]);
        cache()->put($settings->probeKey('live'), 'ready', 180);
        $this->actingAs($admin)->getJson(route('admin.acquiring.virtual-cards.ordering', ['mode' => 'live']))
            ->assertOk()->assertJsonPath('data.funding_allowed', false)->assertJsonPath('data.provider', 'ready')
            ->assertJsonPath('data.ordering', false)->assertJsonPath('data.viewer_eligible', true);
        $this->getJson(self::ENDPOINT)->assertJsonPath('data.ordering', false)->assertJsonPath('data.order_blocker', 'linked_paused');
        config(['issuing.live.allow_legacy_linked_orders' => true]);
        $this->getJson(self::ENDPOINT)->assertJsonPath('data.order_blocker', null);
        cache()->put($settings->probeKey('live'), 'remote_setup_missing', 180);
        $this->getJson(self::ENDPOINT)->assertJsonPath('data.ordering', false);
    }

    public function test_fee_pending_purchase_and_withdrawal_compete_for_the_same_twenty_dollars(): void
    {
        $user = $this->user('shared-twenty', 20);
        $other = $this->user('second-twenty', 20);
        $ledger = app(WalletPostingService::class);
        $ledger->post($user, 100, TransactionDirection::OUTGOING, TransactionType::PAYMENT, [], 'test-card-fee');
        $card = $this->activeCard($user);
        $card->update(['issuer_account' => 'acct_sandbox', 'wallet_posting' => true]);
        $event = ['card_id' => $card->provider_id, 'account_id' => 'acct_sandbox', 'card_transaction_id' => 'purchase',
            'card_transaction_event_id' => 'purchase-event', 'transaction_type' => 'AUTHORIZATION', 'transaction_category' => 'PURCHASE',
            'transaction_currency' => 'USD', 'transaction_amount' => 19];
        $activity = app(CardActivity::class);
        $this->assertTrue($activity->authorize($event, 'first', 'live'));
        $this->assertSame(0, $ledger->availableCents($user->wallet()->first()));
        try {
            $ledger->post($user, 1, TransactionDirection::OUTGOING, TransactionType::WITHDRAW);
            $this->fail('Withdrawal used a card hold');
        } catch (ValidationException $error) {
            $this->assertNotEmpty($error->errors());
        }
        $this->assertFalse($activity->authorize([...$event, 'card_transaction_id' => 'next',
            'card_transaction_event_id' => 'next-event', 'transaction_amount' => 0.01], 'next', 'live'));
        $this->assertSame(2000, $ledger->availableCents($other->wallet()->first()));
        $cleared = ['id' => 'purchase', 'card_id' => $card->provider_id, 'status' => 'CLEARED',
            'updated_at' => now()->toIso8601String(), 'billing_amounts' => ['currency' => 'USD', 'total_debited' => 19, 'total_pending' => 0]];
        $activity->apply($cleared, 'live');
        $activity->apply($cleared, 'live');
        $activity->apply([...$cleared, 'status' => 'AUTHORIZED', 'updated_at' => now()->subMinute()->toIso8601String(),
            'billing_amounts' => ['currency' => 'USD', 'total_pending' => 19]], 'live');
        $this->assertSame(0, (int) $user->wallet()->first()->virtual_card_reserved_cents);
        $this->assertSame(0, $ledger->availableCents($user->wallet()->first()));
        $this->assertSame(2, WalletTransaction::count());
    }

    public function test_committed_order_survives_missing_dispatch_and_a_temporary_readiness_outage(): void
    {
        Queue::fake();
        $owner = $this->user('missed-job', 20);
        $this->actingAs($owner);
        $input = $this->order();
        $id = $this->postJson(self::ENDPOINT, $input)->assertAccepted()->json('data.id');
        Queue::fake();
        $settings = app(VirtualCardSettings::class);
        cache()->forget($settings->probeKey('live'));
        $orders = app(\App\Services\Issuing\CardOrders::class);
        $orders->sync(VirtualCard::findOrFail($id));
        $this->assertSame(500, (int) $owner->wallet()->first()->virtual_card_reserved_cents);
        $this->assertSame('processing', VirtualCard::findOrFail($id)->status);
        Http::assertNothingSent();
        app(CardActivity::class)->record('live:webhook:lost', 'late-card', 'card');
        Http::fake([
            self::ISSUER.'authentication/login' => Http::response(['token' => 'test-access-token']),
            self::ISSUER.'issuing/card_transactions?*' => Http::response(['items' => []]),
        ]);
        $this->artisan('virtual-cards:reconcile')->assertSuccessful();
        Queue::assertPushed(\App\Jobs\SyncVirtualCard::class, fn ($job) => $job->cardId === $id);
        Queue::assertPushed(\App\Jobs\ProcessAirwallexReceipt::class, fn ($job) => $job->receiptId === 'live:webhook:lost');
        $this->assertSame(0, WalletTransaction::count());
    }

    public function test_two_approved_owners_get_different_delegate_profiles_and_only_pay_their_own_fee(): void
    {
        $settings = app(VirtualCardSettings::class);
        $settings->setProfile('live', [...$settings->profile('live'), 'company_fee_cents' => 100]);
        $settings->save();
        cache()->put($settings->probeKey('live'), 'ready', 180);
        $users = [$this->user('owner-one', 20), $this->user('owner-two', 7)];
        $mailboxes = [];
        Http::fake(function (Request $request) use (&$mailboxes) {
            $path = str_replace(self::ISSUER, '', $request->url());
            if ($path === 'authentication/login') return Http::response(['token' => 'test-access-token']);
            if ($path === 'issuing/config') return Http::response($this->remoteConfig('live'));
            if ($path === 'issuing/cardholders/create') {
                $holder = 'holder-'.(count($mailboxes) + 1);
                $mailboxes[$holder] = $request['email'];
                return Http::response(['cardholder_id' => $holder, 'status' => 'READY', 'type' => 'DELEGATE', 'email' => $request['email']]);
            }
            if ($path === 'issuing/cards/create') {
                return Http::response([...$this->issuerCard('ACTIVE'), 'request_id' => $request['request_id'],
                    'cardholder_id' => $request['cardholder_id'], 'card_id' => 'card-'.$request['cardholder_id']]);
            }
            return Http::response([], 404);
        });
        $cardIds = [];
        foreach ($users as $owner) {
            $this->actingAs($owner);
            $order = $this->order();
            $id = $this->postJson(self::ENDPOINT, $order)->assertAccepted()->assertJsonPath('data.status', 'active')->json('data.id');
            $this->postJson(self::ENDPOINT, $order)->assertJsonPath('data.id', $id);
            $cardIds[] = $id;
        }
        $this->assertSame(['holder-1' => $users[0]->email, 'holder-2' => $users[1]->email], $mailboxes);
        foreach ($users as $index => $owner) {
            $this->actingAs($owner)->getJson(self::ENDPOINT)->assertJsonCount(1, 'data.cards')
                ->assertJsonPath('data.cards.0.id', $cardIds[$index])->assertJsonPath('data.order_blocker', 'quota');
            $this->getJson(self::ENDPOINT.'/'.$cardIds[1 - $index])->assertNotFound();
            $wallet = $owner->wallet()->firstOrFail();
            $this->assertSame([1900, 600][$index], app(WalletPostingService::class)->availableCents($wallet));
            $this->assertSame(1, WalletTransaction::where('wallet_id', $wallet->id)->count());
            $this->assertDatabaseHas('virtual_cards', ['id' => $cardIds[$index], 'wallet_id' => $wallet->id,
                'user_id' => $owner->id, 'provider_id' => 'card-holder-'.($index + 1)]);
        }
        $this->assertDatabaseCount('virtual_card_profiles', 2);
        $this->assertDatabaseCount('virtual_cards', 2);
    }

    private function activeCard($user): VirtualCard
    {
        return VirtualCard::create([
            'id' => (string) Str::uuid(), 'client_request_id' => (string) Str::uuid(),
            'user_id' => $user->id, 'wallet_id' => $user->wallet()->firstOrFail()->id,
            'nickname' => 'Online card', 'purpose' => 'shopping', 'interval' => 'MONTHLY',
            'provider_id' => 'provider-card', 'provider_mode' => 'live', 'status' => 'active', 'fee_cents' => 0,
            'limit_cents' => 10000, 'program' => ['purpose' => 'COMMERCIAL'],
        ]);
    }

    private function user(string $name, int $balance)
    {
        $user = AdBuilderFixtures::createUser($name);
        Wallet::updateOrCreate(['user_id' => $user->id], [
            'currency' => 'USD', 'balance' => $balance, 'wallet_number' => strtoupper($name),
        ]);

        foreach (['live', 'test'] as $mode) {
            config(["issuing.$mode.members" => [...config("issuing.$mode.members", []), (string) $user->id]]);
        }
        return $user;
    }
}
