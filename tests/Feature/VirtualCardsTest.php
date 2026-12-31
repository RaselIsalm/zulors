<?php

namespace Tests\Feature;

use App\Enums\User\UserRole;
use App\Enums\Wallet\TransactionDirection;
use App\Enums\Wallet\TransactionType;
use App\Models\VirtualCard;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\Issuing\CardActivity;
use App\Services\Wallet\WalletPostingService;
use App\Settings\VirtualCardSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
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
        $this->postJson($url.'/reveal', ['current_password' => 'password'])->assertNotFound();
        $this->actingAs($owner)->postJson($url.'/reveal', ['current_password' => 'incorrect'])->assertUnprocessable();
        Http::fake([
            self::ISSUER.'authentication/login' => Http::response(['token' => 'test-access-token']),
            self::ISSUER.'issuing/pantokens/create' => Http::response(['token' => 'iframe-token']),
            self::ISSUER.'issuing/cards/provider-card' => Http::response($this->issuerCard('ACTIVE')),
            self::ISSUER.'issuing/cards/provider-card/update' => Http::response($this->issuerCard('INACTIVE')),
        ]);
        $reveal = $this->postJson($url.'/reveal', ['current_password' => 'password'])->assertOk();
        $this->assertStringStartsWith('https://airwallex.com/issuing/pci/v2/provider-card/details#', $reveal->json('data.url'));
        $this->assertStringContainsString('no-store', $reveal->headers->get('Cache-Control'));
        $this->postJson($url.'/status', ['action' => 'freeze'])->assertOk()->assertJsonPath('data.status', 'inactive');
        $this->postJson($url.'/status', ['action' => 'cancel'])->assertUnprocessable();
        $this->postJson($url.'/status', ['action' => 'cancel', 'confirm' => true])->assertUnprocessable();
        $this->postJson($url.'/status', ['action' => 'unfreeze'])->assertUnprocessable();
        $this->assertDatabaseCount('virtual_card_audit', 2);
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
        ]);
        $this->post($url, ['mode' => 'test', 'action' => 'check'])->assertSessionHasNoErrors()->assertSessionHas('virtual_cards_saved');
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

    public function test_admin_card_pages_separate_settings_orders_and_history(): void
    {
        $owner = $this->user('history-owner', 0);
        $card = $this->activeCard($owner);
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
            ->assertOk()->assertSee('Example shop')->assertSee('Card webhook history (2)');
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
            ->assertOk()->assertSee('Approved issuing program: Missing')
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

    private function remoteConfig(string $mode): array
    {
        return ['remote_auth_settings' => ['enabled' => true, 'version' => 2, 'default_action' => 'DECLINED',
            'url' => route(VirtualCardSettings::callbackRoute('remote-authorization', $mode))]];
    }

    private function issuerCard(string $status): array
    {
        return ['card_id' => 'provider-card', 'card_status' => $status, 'form_factor' => 'VIRTUAL',
            'card_number' => '************1234', 'name_on_card' => 'Test User', 'brand' => 'VISA'];
    }

    private function order(): array
    {
        $draft = $this->postJson(self::ENDPOINT.'/draft', [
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
        Http::assertNothingSent();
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
