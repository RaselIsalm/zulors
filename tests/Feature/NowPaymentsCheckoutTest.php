<?php

namespace Tests\Feature;

use App\Enums\Payment\PaymentStatus;
use App\Enums\User\UserRole;
use App\Models\Payment;
use App\Models\Wallet;
use App\Services\Payment\Drivers\NowPaymentsDriver;
use App\Services\Payment\NowPayments\NowPaymentsCheckout;
use App\Settings\Acquiring\NowPaymentsSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\AdBuilderFixtures;
use Tests\TestCase;

class NowPaymentsCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private const API_KEY = 'test-api-key';
    private const IPN_SECRET = 'test-ipn-secret';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        Notification::fake();
        $settings = app(NowPaymentsSettings::class);
        $settings->nowpayments_status = true;
        $settings->nowpayments_api_key = self::API_KEY;
        $settings->nowpayments_ipn_secret = self::IPN_SECRET;
        $settings->save();

        config([
            'payment.providers.nowpayments' => [
                'name' => NowPaymentsSettings::NAME, 'logo' => NowPaymentsSettings::LOGO,
                'driver' => 'nowpayments', 'status' => true, 'currency' => 'USD',
            ],
            'features.wallet.enabled' => true, 'wallet.enabled' => true,
            'wallet.deposit.min_amount' => 1, 'wallet.deposit.max_amount' => 1000,
        ]);
    }

    public function test_admin_saves_encrypted_keys_without_putting_saved_values_back_in_the_form(): void
    {
        $admin = AdBuilderFixtures::createUser('nowpayments-admin');
        $admin->update(['role' => UserRole::ADMIN]);
        $settings = app(NowPaymentsSettings::class);
        $settings->nowpayments_status = false;
        $settings->nowpayments_api_key = '';
        $settings->nowpayments_ipn_secret = '';
        $settings->save();

        $route = route('admin.acquiring.nowpayments.update');
        $this->actingAs($admin)->post($route, ['status' => '1'])->assertSessionHasErrors('status');
        $this->post($route, [
            'status' => '1',
            'nowpayments_api_key' => self::API_KEY,
            'nowpayments_ipn_secret' => self::IPN_SECRET,
        ])->assertRedirect(route('admin.acquiring.edit', 'nowpayments'));

        $this->assertTrue($settings->nowpayments_status);
        $this->assertStringNotContainsString(self::API_KEY, DB::table('settings')->where('name', 'nowpayments_api_key')->value('payload'));
        $this->assertStringNotContainsString(self::IPN_SECRET, DB::table('settings')->where('name', 'nowpayments_ipn_secret')->value('payload'));
        $this->withoutVite()->get(route('admin.acquiring.edit', 'nowpayments'))
            ->assertOk()->assertSee('IPN Secret Key')->assertSee('Leave blank')->assertDontSee(self::API_KEY)->assertDontSee(self::IPN_SECRET);

        $this->post($route)->assertRedirect();
        $this->assertFalse($settings->nowpayments_status);
        $this->assertSame(self::API_KEY, $settings->nowpayments_api_key);
    }

    public function test_only_usd_wallets_can_create_a_checkout_and_repeat_requests_reuse_it(): void
    {
        $owner = $this->walletUser('nowpayments-owner');
        $this->actingAs($owner)->getJson('/api/wallet/payment/providers')->assertJsonFragment(['id' => 'nowpayments']);
        $key = (string) Str::uuid();
        Http::fake([NowPaymentsDriver::API.'/invoice' => Http::response([
            'id' => '1234', 'invoice_url' => 'https://sandbox.nowpayments.io/payment/?iid=1234',
        ], 201)]);

        $data = ['provider' => 'nowpayments', 'amount' => '10.00', 'request_id' => $key];
        $this->postJson('/api/wallet/deposit', $data)->assertSuccessful()
            ->assertJsonPath('data.checkout_url', 'https://sandbox.nowpayments.io/payment/?iid=1234');
        $this->postJson('/api/wallet/deposit', $data)->assertSuccessful();
        $this->postJson('/api/wallet/deposit', array_replace($data, ['amount' => '10.01']))->assertUnprocessable();
        $this->postJson('/api/wallet/deposit', array_replace($data, ['amount' => '10.001']))->assertUnprocessable();
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->hasHeader('x-api-key', self::API_KEY)
            && $request['price_amount'] == 10 && $request['price_currency'] === 'usd'
            && $request['order_id'] === Payment::firstOrFail()->payment_uuid
            && $request['ipn_callback_url'] === route('webhook.nowpayments'));

        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->getJson('/api/wallet/transactions')->assertSuccessful()->assertJsonFragment(['key' => 'pending']);

        $this->actingAs($this->walletUser('nowpayments-eur', 'EUR'))->getJson('/api/wallet/payment/providers')
            ->assertJsonMissing(['id' => 'nowpayments']);
        $this->postJson('/api/wallet/deposit', $data)->assertUnprocessable();
    }

    public function test_wallet_tracks_the_selected_network_and_recovers_a_finished_child_without_ipn(): void
    {
        $this->actingAs($owner = $this->walletUser('np-child'));
        $driver = app(NowPaymentsDriver::class);
        $checkout = app(NowPaymentsCheckout::class);
        $api = NowPaymentsDriver::API;
        Http::fake([
            $api.'/merchant/coins' => ['selectedCurrencies' => ['BNBBSC', 'BTC']],
            $api.'/full-currencies' => ['currencies' => [
                ['code' => 'BNBBSC', 'ticker' => 'bnb', 'enable' => true, 'available_for_payment' => true],
                ['code' => 'BTC', 'enable' => true, 'available_for_payment' => true],
                ['code' => 'USDTBSC', 'enable' => true, 'available_for_payment' => true],
                ['code' => 'ETH', 'enable' => true, 'available_for_payment' => true],
            ]],
            $api.'/invoice' => ['id' => 1234, 'invoice_url' => 'https://nowpayments.io/payment/?iid=1234'],
            $api.'/invoice-payment' => function (Request $request) {
                $this->assertSame(['iid' => '1234', 'pay_currency' => 'bnbbsc'], $request->data());
                return Http::response([
                    'order_id' => Payment::sole()->payment_uuid, 'payment_id' => 123,
                    'payment_status' => 'waiting', 'pay_currency' => 'bnbbsc',
                    'price_currency' => 'usd', 'price_amount' => 5,
                    'pay_address' => '0x'.str_repeat('a', 40), 'pay_amount' => '0.010000000000000001',
                    'expiration_estimate_date' => gmdate('c', time() + 900),
                    'valid_until' => gmdate('c', time() + 1800),
                ], 201);
            },
        ]);
        $this->getJson('/api/wallet/nowpayments/currencies')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.code', 'bnbbsc');
        $data = ['provider' => 'nowpayments', 'request_id' => (string) Str::uuid(), 'amount' => '5.00', 'pay_currency' => 'bnbbsc'];
        $this->postJson('/api/wallet/deposit', array_replace($data, ['pay_currency' => 'btc']))->assertJsonStructure(['errors' => ['provider']]);
        $this->assertDatabaseCount('payments', 0);
        $this->postJson('/api/wallet/deposit', $data)->assertSuccessful()
            ->assertJsonPath('data.checkout_url', 'https://nowpayments.io/payment?iid=1234&paymentId=123')
            ->assertJsonPath('data.quote.deposit_usd', '5.00')
            ->assertJsonPath('data.quote.charge_usd', '0.00')
            ->assertJsonPath('data.quote.total_usd', '5.00')
            ->assertJsonPath('data.quote.amount', '0.010000000000000001')
            ->assertJsonPath('data.quote.address', '0x'.str_repeat('a', 40))
            ->assertJsonPath('data.quote.code', 'bnbbsc')
            ->assertJsonPath('data.quote.payment_id', '123');
        $payment = Payment::sole();
        $this->assertSame('123', data_get($payment->metadata, 'nowpayments.payment_id'));
        $this->assertStringNotContainsString('0x'.str_repeat('a', 40), json_encode($payment->metadata));
        $this->postJson('/api/wallet/deposit', $data)->assertSuccessful()->assertJsonPath('data.order_id', $payment->payment_uuid)
            ->assertJsonPath('data.quote.deposit_usd', '5.00')
            ->assertJsonPath('data.quote.charge_usd', '0.00')
            ->assertJsonPath('data.quote.total_usd', '5.00')
            ->assertJsonPath('data.quote.amount', '0.010000000000000001');
        Http::assertSentCount(4);

        $parent = array_replace($this->payload($payment), [
            'payment_id' => 123, 'payment_status' => 'waiting', 'price_amount' => 5, 'actually_paid' => 0,
            'pay_currency' => 'bnbbsc', 'payment_extra_ids' => ['789', 789],
        ]);
        $child = array_replace($this->payload($payment), [
            'parent_payment_id' => 123, 'price_amount' => 5, 'pay_currency' => 'usdtbsc',
            'pay_amount' => '4.99', 'actually_paid' => '4.99',
        ]);
        Http::fake([
            $api.'/payment/123' => Http::response($parent),
            $api.'/payment/789' => Http::sequence()->push(array_replace($child, ['invoice_id' => 999]))->push($child),
        ]);
        $this->assertFalse($checkout->reconcile($payment, $driver));
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->assertTrue($checkout->reconcile($payment->fresh(), $driver));
        $this->sendNotification($child)->assertNoContent();
        $this->assertSame('789', data_get($payment->fresh()->metadata, 'nowpayments.credited_id'));
        $this->assertDatabaseCount('wallet_transactions', 1);
        $this->assertEquals(5, $owner->wallet->fresh()->balance->getAmount());
    }

    public function test_wallet_never_suggests_an_unsafe_or_stale_qr_address(): void
    {
        $api = NowPaymentsDriver::API;
        $driver = app(NowPaymentsDriver::class);
        $intent = new \App\Services\Payment\DTO\PaymentIntent('Deposit', 'Test', '5.20', 'USD', '', '', [
            'payment_uuid' => (string) Str::uuid(), 'pay_currency' => 'usdtbsc',
        ]);
        $payment = [
            'order_id' => $intent->metadata['payment_uuid'], 'payment_id' => '789', 'invoice_id' => '1234',
            'payment_status' => 'waiting', 'price_currency' => 'usd', 'price_amount' => '5.20',
            'pay_currency' => 'usdtbsc', 'pay_amount' => '5.19', 'pay_address' => '0x'.str_repeat('c', 40),
            'expiration_estimate_date' => gmdate('c', time() + 600),
        ];
        $sequence = Http::sequence();
        $cases = [
            ['pay_address' => '0x'.str_repeat('0', 40)], ['network' => []],
            ['pay_address' => 'not-a-wallet'], ['pay_amount' => 0], ['network' => 'eth'],
            ['payin_extra_id' => '123'], ['expiration_estimate_date' => null],
            ['valid_until' => gmdate('c', time() - 5)],
        ];
        foreach ($cases as $case) $sequence->push(array_replace($payment, $case));
        Http::fake([
            $api.'/invoice' => ['id' => 1234, 'invoice_url' => 'https://nowpayments.io/payment/?iid=1234'],
            $api.'/invoice-payment' => $sequence,
        ]);
        foreach ($cases as $case) {
            $result = $driver->createPaymentIntent($intent);
            $this->assertSame('https://nowpayments.io/payment?iid=1234&paymentId=789', $result->url);
            $this->assertNull($result->data['quote']);
        }
    }

    public function test_only_a_matching_finished_notification_credits_the_wallet_once(): void
    {
        $owner = $this->walletUser('nowpayments-finish');
        $this->actingAs($owner);
        $payment = $this->createInvoice();
        $payload = $this->payload($payment);
        $callback = route('callback.nowpayments', ['uuid' => $payment->payment_uuid]);

        $this->get($callback)->assertRedirect('/wallet?payment=pending&np_order='.$payment->payment_uuid.'#transactions');
        $this->get($callback.'?cancelled=1')->assertRedirect('/wallet?payment=pending&np_order='.$payment->payment_uuid.'#transactions');
        $this->assertSame(PaymentStatus::PENDING, $payment->fresh()->status);
        $this->postJson(route('webhook.nowpayments'), $payload, ['x-nowpayments-sig' => 'bad'])->assertUnauthorized();
        $this->sendNotification(array_replace($payload, ['invoice_id' => 9999]))->assertUnprocessable();
        $this->sendNotification(array_replace($payload, ['payment_status' => 'confirmed', 'actually_paid' => 0]))->assertNoContent();
        $this->sendNotification(array_replace($payload, ['actually_paid' => 0.001]))->assertNoContent();
        $this->assertSame('needs_review', data_get($payment->fresh()->metadata, 'nowpayments.state'));
        $this->assertDatabaseCount('wallet_transactions', 0);

        $this->sendNotification($payload)->assertNoContent();
        $this->sendNotification($payload)->assertNoContent();
        $this->sendNotification(array_replace($payload, ['payment_status' => 'failed']))->assertNoContent();
        $this->get($callback)->assertRedirect('/wallet?payment=success&np_order='.$payment->payment_uuid.'#transactions');
        $this->assertSame(PaymentStatus::COMPLETED, $payment->fresh()->status);
        $this->assertDatabaseCount('wallet_transactions', 1);
        $this->assertEquals(10, $owner->wallet->fresh()->balance->getAmount());

        $viewer = $this->walletUser('nowpayments-viewer');
        $this->actingAs($viewer)->get($callback)->assertNotFound();
        $viewer->update(['role' => UserRole::ADMIN]);
        $this->actingAs($viewer)->withoutVite()->get('/admin/payments/show/'.$payment->id)
            ->assertOk()->assertSee('CHECKOUT STATUS')->assertSee('finished');
    }

    public function test_status_reconciliation_and_expiry_use_the_same_wallet_rules(): void
    {
        $this->actingAs($this->walletUser('nowpayments-reconcile'));
        $payment = $this->createInvoice();
        $payload = $this->payload($payment);
        $this->sendNotification(array_replace($payload, ['payment_status' => 'waiting', 'actually_paid' => 0]))->assertNoContent();
        $this->sendNotification(array_replace($payload, ['payment_status' => 'expired', 'actually_paid' => 0]))->assertNoContent();
        $this->assertSame(PaymentStatus::EXPIRED, $payment->fresh()->status);
        $this->assertDatabaseCount('wallet_transactions', 0);

        Http::fake([NowPaymentsDriver::API.'/payment/789' => Http::response($payload)]);
        app(NowPaymentsCheckout::class)->reconcile($payment->fresh(), app(NowPaymentsDriver::class));
        $this->assertSame(PaymentStatus::COMPLETED, $payment->fresh()->status);
        $this->assertDatabaseCount('wallet_transactions', 1);
    }

    public function test_connection_timeout_leaves_a_reviewable_attempt_without_recreating_it(): void
    {
        $this->actingAs($this->walletUser('nowpayments-timeout'));
        Http::fake([NowPaymentsDriver::API.'/invoice' => Http::failedConnection()]);

        $data = ['provider' => 'nowpayments', 'amount' => '10.00', 'request_id' => (string) Str::uuid()];
        $this->postJson('/api/wallet/deposit', $data)->assertUnprocessable();
        $this->postJson('/api/wallet/deposit', $data)->assertUnprocessable();
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('wallet_transactions', 0);
        $payment = Payment::firstOrFail();
        $this->assertSame('needs_review', data_get($payment->metadata, 'nowpayments.state'));
        $this->sendNotification($this->payload($payment))->assertNoContent();
        $this->assertSame('1234', $payment->fresh()->reference_id);
        $this->assertDatabaseCount('wallet_transactions', 1);
    }

    public function test_signature_handles_provider_number_formatting_for_small_crypto_amounts(): void
    {
        $this->actingAs($this->walletUser('nowpayments-small-crypto'));
        $payment = $this->createInvoice();
        $payload = array_replace($this->payload($payment), ['pay_amount' => 0.00000001, 'actually_paid' => 0.00000001]);
        $sorted = $payload;
        ksort($sorted);
        $canonical = str_replace('1.0e-8', '1e-8', json_encode($sorted, JSON_UNESCAPED_SLASHES));
        $this->postJson(route('webhook.nowpayments'), $payload, [
            'x-nowpayments-sig' => hash_hmac('sha512', $canonical, self::IPN_SECRET),
        ])->assertNoContent();
        $this->assertDatabaseCount('wallet_transactions', 1);
    }

    public function test_invoice_reference_cannot_be_processed_by_another_gateway(): void
    {
        $this->actingAs($this->walletUser('nowpayments-isolated'));
        $payment = $this->createInvoice();

        $this->expectException(\UnexpectedValueException::class);
        app(\App\Services\Payment\PaymentProcessService::class)->getHandler($payment->reference_id);
    }

    public function test_saved_credentials_require_admin_reauthentication_and_limits_are_provider_specific(): void
    {
        $admin = AdBuilderFixtures::createUser('np-limits-admin');
        $admin->update(['role' => UserRole::ADMIN, 'password' => 'only-test-password']);
        $reveal = route('admin.acquiring.nowpayments.reveal');
        $update = route('admin.acquiring.nowpayments.update');
        $this->actingAs($admin)->postJson($reveal, ['field' => 'nowpayments_api_key', 'current_password' => 'wrong'])
            ->assertUnprocessable()->assertDontSee(self::API_KEY);
        foreach (['nowpayments_api_key' => self::API_KEY, 'nowpayments_ipn_secret' => self::IPN_SECRET] as $field => $key) {
            $this->postJson($reveal, ['field' => $field, 'current_password' => 'only-test-password'])
                ->assertOk()->assertExactJson(['key' => $key])->assertHeader('Cache-Control', 'no-store, private');
        }
        $this->post($update, ['status' => 1, 'nowpayments_minimum_usd' => '5.25'])->assertSessionHasNoErrors();
        $settings = app(NowPaymentsSettings::class);
        $this->assertSame(5.25, $settings->minimumUsd());
        $this->assertSame(self::IPN_SECRET, $settings->nowpayments_ipn_secret);
        foreach (['0', '1.001', '100000000.01'] as $invalid) {
            $this->post($update, ['nowpayments_minimum_usd' => $invalid])->assertSessionHasErrors('nowpayments_minimum_usd');
        }
        config(['payment.providers.nowpayments.min_amount' => $settings->minimumUsd()]);
        $this->actingAs($this->walletUser('np-limit-owner'))->postJson($reveal, ['field' => 'nowpayments_api_key',
            'current_password' => 'only-test-password'])->assertRedirect()->assertDontSee(self::API_KEY);
        $this->getJson('/api/wallet/payment/providers')->assertJsonFragment(['id' => 'nowpayments', 'min_amount' => 5.25]);
        $this->postJson('/api/wallet/deposit', ['amount' => '5.24', 'provider' => 'nowpayments'])->assertUnprocessable();
        Http::assertNothingSent();
        Http::fake([NowPaymentsDriver::API.'/invoice' => Http::response(['id' => '456', 'invoice_url' => 'https://sandbox.nowpayments.io/payment/?iid=456'])]);
        $this->postJson('/api/wallet/deposit', ['amount' => '5.25', 'provider' => 'nowpayments'])->assertSuccessful();
    }

    public function test_charge_is_added_to_invoice_and_only_principal_credits_wallet(): void
    {
        $settings = app(NowPaymentsSettings::class);
        $settings->nowpayments_fixed_charge = 1;
        $settings->nowpayments_percent_charge = 2;
        $settings->nowpayments_maximum_usd = 20;
        $settings->save();
        $this->actingAs($this->walletUser('np-charge'));
        $payment = $this->createInvoice();
        Http::assertSent(fn (Request $r) => $r['price_amount'] == 11.20);
        $this->sendNotification(array_replace($this->payload($payment), ['price_amount'=>11.20]))->assertNoContent();
        $this->assertEquals(10, $payment->user->wallet->fresh()->balance->getAmount());
        $this->assertSame('1.20', data_get($payment->fresh()->metadata, 'nowpayments.charge_usd'));
    }

    public function test_invoice_lookup_recovers_a_missed_webhook_and_does_not_double_credit(): void
    {
        $this->actingAs($owner = $this->walletUser('np-missed-ipn'));
        $payment = $this->createInvoice();
        Http::fake([NowPaymentsDriver::API.'/payment/*' => Http::response(['data' => [$this->payload($payment)]])]);
        app(NowPaymentsCheckout::class)->reconcile($payment, app(NowPaymentsDriver::class));
        $this->sendNotification($this->payload($payment))->assertNoContent();
        $this->assertSame(PaymentStatus::COMPLETED, $payment->fresh()->status);
        $this->assertDatabaseCount('wallet_transactions', 1);
        $this->getJson('/api/wallet/transactions')->assertOk()->assertJsonFragment(['detail_key' => 'completed'])
            ->assertJsonFragment(['tnx_id' => $payment->payment_uuid]);
        $this->assertEquals(10, $owner->wallet->fresh()->balance->getAmount());
    }

    public function test_unpaid_old_invoice_expires_only_after_a_successful_empty_lookup_and_recovers_late_payment(): void
    {
        config(['services.nowpayments.sandbox_token' => 'test-invoice-lookup-token']);
        $this->actingAs($this->walletUser('np-old-invoice'));
        $payment = $this->createInvoice();
        $this->travel(8)->days();
        Http::fake([NowPaymentsDriver::API.'/payment/*' => Http::response(['data' => []])]);
        app(NowPaymentsCheckout::class)->reconcile($payment, app(NowPaymentsDriver::class));
        $this->assertSame(PaymentStatus::EXPIRED, $payment->fresh()->status);
        $this->getJson('/api/wallet/transactions')->assertOk()->assertJsonFragment(['detail_key' => 'expired']);
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->sendNotification($this->payload($payment))->assertNoContent();
        $this->assertSame(PaymentStatus::COMPLETED, $payment->fresh()->status);
        $this->assertDatabaseCount('wallet_transactions', 1);
    }

    public function test_lookup_failures_never_expire_or_credit_and_set_retry_backoff(): void
    {
        $this->actingAs($this->walletUser('np-lookup-failure'));
        $payment = $this->createInvoice();
        $this->travel(8)->days();
        Http::fake([NowPaymentsDriver::API.'/payment/*' => Http::sequence()->push([], 401)->push([], 403)->push([], 429)->push([], 500)]);
        foreach ([401, 403, 429, 500] as $status) {
            app(NowPaymentsCheckout::class)->reconcile($payment->fresh(), app(NowPaymentsDriver::class));
            $this->assertSame(PaymentStatus::PENDING, $payment->refresh()->status);
            $this->assertSame('http_'.$status, data_get($payment->metadata, 'nowpayments.reconcile_error'));
            $this->assertSame(now()->addHour()->toDateTimeString(), data_get($payment->metadata, 'nowpayments.next_check_at'));
        }
        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    public function test_processing_and_review_labels_and_failed_old_attempt_do_not_close_an_active_payment(): void
    {
        $this->actingAs($this->walletUser('np-attempts'));
        $payment = $this->createInvoice();
        $old = array_replace($this->payload($payment), ['payment_id' => 888, 'payment_status' => 'waiting', 'actually_paid' => 0]);
        $this->sendNotification($old)->assertNoContent();
        $this->getJson('/api/wallet/transactions')->assertOk()->assertJsonFragment(['detail_key' => 'awaiting_payment']);
        $this->sendNotification(array_replace($this->payload($payment), ['payment_status' => 'confirming']))->assertNoContent();
        $this->sendNotification(array_replace($old, ['payment_status' => 'failed']))->assertNoContent();
        $this->assertSame(PaymentStatus::PENDING, $payment->fresh()->status);
        $this->getJson('/api/wallet/transactions')->assertOk()->assertJsonFragment(['detail_key' => 'processing']);
        $this->sendNotification(array_replace($this->payload($payment), ['payment_status' => 'partially_paid', 'actually_paid' => 0.001]))->assertNoContent();
        $this->getJson('/api/wallet/transactions')->assertOk()->assertJsonFragment(['detail_key' => 'needs_review']);
        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    public function test_multiple_funded_attempts_from_a_lookup_are_reviewed_before_any_credit(): void
    {
        $this->actingAs($this->walletUser('np-multiple-funds'));
        $payment = $this->createInvoice();
        Http::fake([NowPaymentsDriver::API.'/payment/*' => Http::response(['data' => [
            $this->payload($payment), array_replace($this->payload($payment), ['payment_id' => 888]),
        ]])]);
        app(NowPaymentsCheckout::class)->reconcile($payment, app(NowPaymentsDriver::class));
        $this->assertSame('needs_review', data_get($payment->fresh()->metadata, 'nowpayments.state'));
        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    public function test_scheduler_includes_old_invoice_only_records_and_honours_backoff(): void
    {
        $this->actingAs($this->walletUser('np-scheduler'));
        $payment = $this->createInvoice();
        $this->travel(8)->days();
        $this->artisan('payments:reconcile-nowpayments --inspect')->assertSuccessful();
        Queue::assertNotPushed(\App\Jobs\Payment\ReconcilePendingNowPaymentsDeposit::class);
        $this->artisan('payments:reconcile-nowpayments')->assertSuccessful();
        Queue::assertPushed(\App\Jobs\Payment\ReconcilePendingNowPaymentsDeposit::class,
            fn ($job) => $job->paymentId === $payment->id);
        $metadata = $payment->metadata;
        $metadata['nowpayments']['next_check_at'] = now()->addHour()->toDateTimeString();
        $payment->update(['metadata' => $metadata]);
        Http::fake();
        (new \App\Jobs\Payment\ReconcilePendingNowPaymentsDeposit($payment->id))
            ->handle(app(NowPaymentsCheckout::class), app(NowPaymentsDriver::class));
        Http::assertNothingSent();
    }

    public function test_invoice_lookup_uses_optional_bearer_token_and_rejects_malformed_results(): void
    {
        $this->actingAs($this->walletUser('np-auth-lookup'));
        $payment = $this->createInvoice();
        $this->travel(8)->days();
        config(['services.nowpayments.sandbox_token' => 'private-test-token']);
        Http::fake([NowPaymentsDriver::API.'/payment/*' => Http::response(['unexpected' => []])]);
        app(NowPaymentsCheckout::class)->reconcile($payment, app(NowPaymentsDriver::class));
        $this->assertSame(PaymentStatus::PENDING, $payment->fresh()->status);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/payment/')
            && $r->hasHeader('Authorization', 'Bearer private-test-token') && $r['invoiceid'] === '1234');
        $this->getJson('/api/wallet/transactions')->assertOk()->assertDontSee('private-test-token');
        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    public function test_expiration_with_no_funds_does_not_require_a_pay_currency(): void
    {
        $this->actingAs($this->walletUser('np-empty-expiry'));
        $payment = $this->createInvoice();
        $payload = array_replace($this->payload($payment), ['payment_status' => 'expired', 'actually_paid' => 0]);
        unset($payload['pay_currency']);
        $this->sendNotification($payload)->assertNoContent();
        $this->assertSame(PaymentStatus::EXPIRED, $payment->fresh()->status);
        $this->getJson('/api/wallet/transactions')->assertOk()->assertJsonFragment(['detail_key' => 'expired']);
        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    public static function cryptoCases(): array
    {
        return [
            'exact' => ['19.97837595','finished',20,null],
            'excess' => ['20','finished',20,'overpaid'],
            'rounded up' => ['19.978376','finished',20,'overpaid'],
            'one unit short' => ['19.97837594','finished',0,'underpaid'],
            'high precision' => ['19.978375949999999999','finished',0,'underpaid'],
            'provider partial' => ['19.97837595','partially_paid',0,'underpaid'],
            'provider confirming' => ['19.97837595','confirmed',0,null],
            'expired with funds' => ['19.97837595','expired',0,'funds_on_closed_attempt'],
            'cancelled' => ['0','cancelled',0,null],
            'wrong asset' => ['19.97837595','wrong_asset_confirmed',0,'wrong_asset'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('cryptoCases')]
    public function test_usdt_credit_and_receipts(string $amount, string $status, int $credit, ?string $reason): void
    {
        $this->actingAs($owner = $this->walletUser('np-receipt'));
        $payment = $this->createInvoice('20.00');
        $payload = array_replace($this->payload($payment), [
            'price_amount'=>20, 'pay_currency'=>'usdtbsc','pay_amount'=>'19.97837595',
            'actually_paid'=>$amount, 'payment_status'=>$status,'payin_hash'=>'0xabc123',
            'outcome_amount'=>'19.2','outcome_currency'=>'usdtbsc',
        ]);
        $this->sendNotification($payload)->assertNoContent();
        $this->sendNotification($payload)->assertNoContent();
        $payment->refresh();
        $this->assertSame($reason, data_get($payment->metadata,'nowpayments.review_reason'));
        $this->assertDatabaseCount('wallet_transactions', $credit ? 1 : 0);
        $this->assertDatabaseCount('payment_webhook_events', 1);
        $this->assertDatabaseCount('nowpayment_attempts', 1);
        $this->assertEquals($credit,$owner->wallet->fresh()->balance->getAmount());
        if ($status === 'cancelled') $this->assertSame(PaymentStatus::CANCELLED,$payment->status);
        $this->getJson('/api/wallet/transactions')->assertOk()
            ->assertJsonFragment(['tnx_id'=>$payment->payment_uuid, 'network'=>'BSC / BEP20', 'txid'=>'0xabc123',
                'actually_paid'=>$amount, 'credited_usd'=>$credit ? '20.00' : '0.00'])
            ->assertDontSee('outcome_amount')->assertDontSee('checkout_url');
        if ($credit) {
            $this->sendNotification(array_replace($payload, ['payment_status'=>'expired']))->assertNoContent();
            $this->assertSame(PaymentStatus::COMPLETED, $payment->fresh()->status);
        }
    }

    public function test_webhook_while_api_check_is_in_flight_posts_once(): void
    {
        $this->actingAs($owner=$this->walletUser('np-interleave'));
        $p=$this->createInvoice();
        $payload=$this->payload($p);
        Http::fake([NowPaymentsDriver::API.'/payment/789'=>function () use ($payload) {
            $this->sendNotification($payload)->assertNoContent();
            return Http::response($payload);
        }]);
        $this->assertTrue(app(NowPaymentsCheckout::class)->reconcile($p,app(NowPaymentsDriver::class),'789'));
        $this->assertDatabaseCount('wallet_transactions',1);
        $this->assertEquals(10,$owner->wallet->fresh()->balance->getAmount());
    }

    public function test_receipt_recovery_retries_a_persisted_notification_without_double_posting(): void
    {
        $this->actingAs($owner=$this->walletUser('np-replay'));
        $p=$this->createInvoice();
        DB::table('payment_webhook_events')->insert([
            'provider'=>'nowpayments', 'provider_event_id'=>'stored-receipt', 'event_type'=>'ipn.finished',
            'object_id'=>$p->payment_uuid, 'payload'=>json_encode($this->payload($p)),
            'status'=>'failed','attempts'=>1,'created_at'=>now(),'updated_at'=>now()->subMinutes(3),
        ]);
        $this->artisan('payments:reconcile-nowpayments --inspect')->assertSuccessful();
        $this->assertDatabaseCount('wallet_transactions',0);
        $this->artisan('payments:reconcile-nowpayments')->assertSuccessful();
        $this->artisan('payments:reconcile-nowpayments')->assertSuccessful();
        $this->assertDatabaseCount('wallet_transactions',1);
        $this->assertEquals(10,$owner->wallet->fresh()->balance->getAmount());
    }

    public function test_multiple_funded_ipns_keep_original_credit_and_flag_review(): void
    {
        $this->actingAs($owner=$this->walletUser('np-dup'));
        $p = $this->createInvoice();
        $payload = $this->payload($p);
        $this->sendNotification(array_replace($payload,['payment_status'=>'waiting','actually_paid'=>0,'payment_id'=>777]))->assertNoContent();
        $this->sendNotification($payload)->assertNoContent();
        $this->sendNotification(array_replace($payload,['payment_id'=>991]))->assertNoContent();
        $this->assertSame('multiple_payments',data_get($p->fresh()->metadata,'nowpayments.review_reason'));
        $this->assertDatabaseCount('wallet_transactions',1);
        $this->assertEquals(10,$owner->wallet->fresh()->balance->getAmount());
        $this->getJson('/api/wallet/transactions')->assertJsonFragment(['detail_key'=>'credited_review']);
    }

    public function test_explicit_payment_recovery_requires_matching_invoice_and_order_and_keeps_audit_history(): void
    {
        $this->actingAs($owner = $this->walletUser('np-review'));
        $p = $this->createInvoice();
        $url = route('admin.nowpayments.review', $p->id);
        $data = ['action'=>'recheck','provider_id'=>'789','reason'=>'Customer provided receipt'];
        $this->post($url, $data)->assertRedirect();
        $this->assertDatabaseCount('nowpayment_reviews',0);
        $admin = $this->walletUser('np-staff');
        $admin->update(['role'=>UserRole::ADMIN]);
        Http::fake([NowPaymentsDriver::API.'/payment/789' => Http::sequence()
            ->push(array_replace($this->payload($p),['invoice_id'=>9999]))
            ->push(array_replace($this->payload($p),['payin_hash'=>'abc1234tx']))]);
        $this->actingAs($admin)->post($url,$data)->assertRedirect();
        $this->assertDatabaseCount('wallet_transactions',0);
        $this->post($url,$data)->assertRedirect();
        $this->assertDatabaseCount('wallet_transactions',1);
        $this->assertDatabaseCount('nowpayment_reviews',2);
        $this->withoutVite()->get(route('admin.payments.show',$p->id))->assertOk()->assertSee('abc1234tx')->assertSee('Customer provided receipt');
        $this->get(route('admin.payments.index',['np_search'=>'abc1234tx']))->assertOk()->assertSee(route('admin.payments.show',$p->id));
    }

    public function test_refund_is_verified_and_recovered_once_and_late_success_does_not_recredit(): void
    {
        $this->actingAs($owner = $this->walletUser('np-refund'));
        $p=$this->createInvoice();
        $this->sendNotification($this->payload($p))->assertNoContent();
        $refund=array_replace($this->payload($p),['payment_status'=>'refunded']);
        $this->sendNotification($refund)->assertNoContent();
        $this->assertEquals(10,$owner->wallet->fresh()->balance->getAmount());
        $admin=$this->walletUser('np-operator');
        $admin->update(['role'=>UserRole::ROOT,'password'=>'operator-test']);
        $url=route('admin.nowpayments.review',$p->id);
        Http::fake([NowPaymentsDriver::API.'/payment/789'=>Http::sequence()->push($this->payload($p))->push($refund)]);
        $this->actingAs($admin)->post($url,['action'=>'refund','reason'=>'Stale refund notification',
            'current_password'=>'operator-test','confirm'=>'1'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(PaymentStatus::COMPLETED,$p->fresh()->status);
        $this->assertDatabaseCount('payment_adjustments',0);
        $this->actingAs($admin)->post($url,['action'=>'refund','reason'=>'Confirmed full refund',
            'current_password'=>'operator-test','confirm'=>'1'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(PaymentStatus::REFUNDED,$p->fresh()->status);
        $this->sendNotification(array_replace($this->payload($p),['updated_at'=>'later']))->assertNoContent();
        $this->assertSame(PaymentStatus::REFUNDED,$p->fresh()->status);
        $this->assertDatabaseCount('payment_adjustments',1);
        $this->assertEquals(0,$owner->wallet->fresh()->balance->getAmount());
    }

    public function test_live_and_sandbox_profiles_do_not_share_keys_or_tokens(): void
    {
        $this->actingAs($owner = $this->walletUser('np-profiles'));
        $p=$this->createInvoice();
        $owner->update(['role'=>UserRole::ADMIN]);
        $url=route('admin.acquiring.nowpayments.update');
        $this->post($url,['status'=>1,'nowpayments_mode'=>'live'])->assertSessionHasErrors('status');
        $this->post($url,['status'=>1,'nowpayments_mode'=>'live','nowpayments_api_key'=>'test-live-api',
            'nowpayments_ipn_secret'=>'test-live-secret','lookup_token'=>'live-test-token','fee_by_user'=>1])->assertSessionHasNoErrors();
        $s=app(NowPaymentsSettings::class);
        $this->assertSame([self::API_KEY,self::IPN_SECRET],$s->credentials('sandbox'));
        $this->assertSame(['test-live-api','test-live-secret'],$s->credentials('live'));
        $this->assertSame('live-test-token',$s->token('live'));
        $this->assertTrue($s->nowpayments_fixed_rate);
        $this->withoutVite()->get(route('admin.acquiring.edit','nowpayments'))->assertDontSee('live-test-token')->assertDontSee('test-live-secret');
        $this->sendNotification($this->payload($p))->assertNoContent();
        $this->assertDatabaseCount('wallet_transactions',1);
    }

    public function test_api_preserves_precise_decimal_tokens_and_never_credits_a_malformed_result(): void
    {
        $this->actingAs($this->walletUser('np-precision'));
        $p=$this->createInvoice();
        $raw=str_replace('0.002','0.0020000000000000001',json_encode($this->payload($p)));
        $raw=str_replace('"actually_paid":0.0020000000000000001','"actually_paid":0.002',$raw);
        Http::fake([NowPaymentsDriver::API.'/payment/789'=>Http::sequence()->push('not json')->push($raw)]);
        $service=app(NowPaymentsCheckout::class);
        $this->assertFalse($service->reconcile($p,app(NowPaymentsDriver::class),'789'));
        $this->assertTrue($service->reconcile($p,app(NowPaymentsDriver::class),'789'));
        $this->assertSame('underpaid',data_get($p->fresh()->metadata,'nowpayments.review_reason'));
        $this->assertDatabaseCount('wallet_transactions',0);
    }

    private function walletUser(string $name, string $currency = 'USD')
    {
        $user = AdBuilderFixtures::createUser($name);
        Wallet::updateOrCreate(['user_id' => $user->id], ['currency' => $currency, 'balance' => 0, 'wallet_number' => strtoupper($name)]);

        return $user;
    }

    private function createInvoice(string $usd = '10.00'): Payment
    {
        Http::fake([NowPaymentsDriver::API.'/invoice' => Http::response([
            'id' => 1234, 'invoice_url' => 'https://sandbox.nowpayments.io/payment/?iid=1234',
        ], 201)]);
        $this->postJson('/api/wallet/deposit', ['provider' => 'nowpayments', 'amount' => $usd])->assertSuccessful();

        return Payment::firstOrFail();
    }

    private function payload(Payment $payment): array
    {
        return [
            'payment_status' => 'finished', 'payment_id' => 789, 'invoice_id' => 1234,
            'order_id' => $payment->payment_uuid, 'price_amount' => 10, 'price_currency' => 'usd',
            'pay_currency' => 'btc', 'pay_amount' => 0.002, 'actually_paid' => 0.002,
        ];
    }

    private function sendNotification(array $payload)
    {
        $sorted = $payload;
        ksort($sorted);

        return $this->postJson(route('webhook.nowpayments'), $payload, [
            'x-nowpayments-sig' => hash_hmac('sha512', json_encode($sorted, JSON_UNESCAPED_SLASHES), self::IPN_SECRET),
        ]);
    }
}
