<?php

namespace Tests\Feature;

use App\Enums\Payment\PaymentStatus;
use App\Enums\User\UserRole;
use App\Models\BinanceDeposit;
use App\Models\Wallet;
use App\Services\Payment\Binance\BinanceDepositService;
use App\Services\Payment\Drivers\BinanceDriver;
use App\Services\Payment\Handlers\DepositPaymentHandler;
use App\Services\Wallet\WalletService;
use App\Settings\Acquiring\BinanceSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\AdBuilderFixtures;
use Tests\TestCase;

class BinanceDepositsTest extends TestCase
{
    use RefreshDatabase;

    private array $provider;
    private $owner;
    private $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Notification::fake();
        $this->owner = AdBuilderFixtures::createUser('binance-owner');
        $this->admin = AdBuilderFixtures::createUser('binance-reviewer');
        $this->admin->update(['role' => UserRole::ADMIN]);
        Wallet::firstOrCreate(['user_id' => $this->owner->id], ['currency' => 'USD', 'balance' => 0, 'wallet_number' => 'BINANCE-OWNER']);
        $this->provider = ['name' => 'Binance', 'logo' => 'assets/payments/binance.svg', 'driver' => 'binance', 'status' => true,
            'coin' => 'USDT', 'address' => '0x'.str_repeat('1', 40), 'usd_rate' => '1', 'currency' => 'USD',
            'redirect_route' => 'binance.deposits.index', 'cancel_route' => 'binance.deposits.index'];
        config(['payment.providers.binance' => $this->provider, 'features.wallet.enabled' => true,
            'wallet.enabled' => true, 'wallet.deposit.min_amount' => 1, 'wallet.deposit.max_amount' => 1000]);
    }

    private function deposit(string $amount = '10.00'): BinanceDeposit
    {
        app(WalletService::class)->setUserData($this->owner)->initiateDeposit((float) $amount, $this->provider);
        return BinanceDeposit::latest('id')->firstOrFail();
    }

    public function test_checkout_snapshots_decimal_quote_and_never_credits_on_creation_or_submission(): void
    {
        $deposit = $this->deposit();
        $this->assertSame('10', $deposit->crypto_amount);
        config(['payment.providers.binance.address' => '0x'.str_repeat('2', 40), 'payment.providers.binance.usd_rate' => '999']);
        $this->assertSame($this->provider['address'], $deposit->fresh()->address);
        $this->actingAs($this->owner)->get(route('binance.deposits.show', $deposit->payment->payment_uuid))
            ->assertOk()->assertSee('10')->assertSee('BSC (BEP20)');
        $this->post(route('binance.deposits.submit', $deposit->payment->payment_uuid), ['transaction_hash' => '0x'.str_repeat('a', 64)])->assertRedirect();
        $this->assertSame('under_review', $deposit->fresh()->state);
        $this->assertSame(PaymentStatus::PENDING, $deposit->payment->fresh()->status);
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->assertEquals(0, $this->owner->wallet->fresh()->balance->getAmount());
    }

    public function test_owned_checkout_history_and_claims_are_not_accessible_by_another_user(): void
    {
        $deposit = $this->deposit();
        $url = route('binance.deposits.show', $deposit->payment->payment_uuid);
        $this->get($url)->assertRedirect();
        $this->actingAs($this->admin)->get($url)->assertNotFound();
        $this->post($url, ['transaction_hash' => '0x'.str_repeat('a', 64)])->assertNotFound();
        $this->actingAs($this->owner)->get(route('binance.deposits.index'))->assertRedirect('/wallet#transactions');
    }

    public function test_only_independent_admin_review_can_credit_and_replay_is_idempotent(): void
    {
        $deposit = $this->deposit();
        app(BinanceDepositService::class)->submit($deposit, '0x'.str_repeat('a', 64));
        $url = route('admin.binance.review', $deposit->id);
        $form = ['decision' => 'approve', 'review_note' => 'Verified successful receipt and owner in independent records.', 'verified_receipt_and_owner' => '1'];
        $this->actingAs($this->owner)->post($url, $form)->assertRedirect(route('admin.auth.login'));
        $this->actingAs($this->admin)->post($url, array_diff_key($form, ['verified_receipt_and_owner' => true]))->assertSessionHasErrors('verified_receipt_and_owner');
        $this->post($url, $form)->assertRedirect();
        $this->post($url, $form)->assertRedirect();
        $this->assertEquals(10, $this->owner->wallet->fresh()->balance->getAmount());
        $this->assertDatabaseCount('wallet_transactions', 1);
        $this->assertDatabaseCount('binance_deposit_receipts', 1);
        $this->assertSame('credited', $deposit->fresh()->state);
        Notification::assertSentTo($this->owner, \App\Notifications\System\Deposit\DepositSuccessNotification::class);
    }

    public function test_same_transaction_cannot_credit_two_orders_even_with_different_hash_case(): void
    {
        $service = app(BinanceDepositService::class);
        $first = $this->deposit();
        $second = $this->deposit();
        $service->submit($first, '0x'.str_repeat('a', 64));
        $service->submit($second, '0x'.str_repeat('A', 64));
        $service->review($first, $this->admin, true, 'Receipt and sender ownership independently verified.');
        $this->actingAs($this->admin)->post(route('admin.binance.review', $second->id), [
            'decision' => 'approve', 'review_note' => 'Receipt and sender ownership independently verified.', 'verified_receipt_and_owner' => 1,
        ])->assertSessionHasErrors('review_note');
        $this->assertSame('under_review', $second->fresh()->state);
        $this->assertDatabaseCount('wallet_transactions', 1);
    }

    public function test_deleting_a_payment_does_not_allow_its_transaction_to_be_reused(): void
    {
        $first = $this->deposit();
        $service = app(BinanceDepositService::class);
        $service->submit($first, '0x'.str_repeat('f', 64));
        $service->review($first, $this->admin, true, 'Receipt and sender ownership independently verified.');
        $first->payment->delete();
        $this->assertDatabaseMissing('binance_deposits', ['id' => $first->id]);
        $this->assertDatabaseCount('binance_deposit_receipts', 1);
        $second = $this->deposit();
        $service->submit($second, '0x'.str_repeat('f', 64));
        $this->actingAs($this->admin)->post(route('admin.binance.review', $second->id), [
            'decision' => 'approve', 'review_note' => 'Receipt and sender ownership independently verified.', 'verified_receipt_and_owner' => 1,
        ])->assertSessionHasErrors('review_note');
        $this->assertDatabaseCount('wallet_transactions', 1);
    }

    public function test_claim_rate_limit_is_separate_from_other_request_limits(): void
    {
        $deposit = $this->deposit();
        $this->actingAs($this->owner);
        $url = route('binance.deposits.submit', $deposit->payment->payment_uuid);
        $claim = ['transaction_hash' => '0x'.str_repeat('a', 64)];
        $this->get('/api/wallet/payment/providers')->assertOk();
        for ($index = 0; $index < 10; $index++) $this->post($url, $claim)->assertRedirect();
        $this->post($url, $claim)->assertStatus(429);
        $this->assertSame('under_review', $deposit->fresh()->state);
        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    public function test_expired_quote_can_report_late_payment_without_automatic_credit(): void
    {
        $deposit = $this->deposit();
        $deposit->update(['quote_expires_at' => now()->subMinute()]);
        $this->assertSame('quote_expired', $deposit->fresh()->display_state);
        app(BinanceDepositService::class)->submit($deposit, '0x'.str_repeat('b', 64));
        $this->assertSame('under_review', $deposit->fresh()->state);
        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    public function test_invalid_hash_rejection_and_resubmission_cannot_change_a_reviewed_claim(): void
    {
        $deposit = $this->deposit();
        $url = route('binance.deposits.submit', $deposit->payment->payment_uuid);
        $this->actingAs($this->owner)->post($url, ['transaction_hash' => 'not-a-transaction'])->assertSessionHasErrors('transaction_hash');
        $this->post($url, ['transaction_hash' => '0x'.str_repeat('c', 64)])->assertRedirect();
        $this->post($url, ['transaction_hash' => '0x'.str_repeat('d', 64)])->assertConflict();
        app(BinanceDepositService::class)->review($deposit, $this->admin, false, 'Unable to independently confirm the sender owns this deposit.');
        $this->assertSame('rejected', $deposit->fresh()->state);
        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    public function test_legacy_success_handler_and_capture_cannot_bypass_binance_review(): void
    {
        $deposit = $this->deposit();
        $this->assertFalse((new BinanceDriver())->capturePayment($deposit->payment->payment_uuid));
        $this->expectException(\UnexpectedValueException::class);
        (new DepositPaymentHandler($deposit->payment))->handleSuccess();
    }

    public function test_disabled_unconfigured_and_non_usd_wallets_cannot_start_deposits(): void
    {
        config(['payment.providers.binance.status' => false]);
        $this->actingAs($this->owner)->postJson('/api/wallet/deposit', ['amount' => 10, 'provider' => 'binance'])->assertUnprocessable();
        config(['payment.providers.binance' => array_replace($this->provider, ['address' => ''])]);
        $this->postJson('/api/wallet/deposit', ['amount' => 10, 'provider' => 'binance'])->assertUnprocessable();
        config(['payment.providers.binance' => $this->provider]);
        $this->owner->wallet->update(['currency' => 'EUR']);
        $this->postJson('/api/wallet/deposit', ['amount' => 10, 'provider' => 'binance'])->assertUnprocessable();
        $this->assertDatabaseCount('binance_deposits', 0);
    }

    public function test_usdt_ignores_provider_rate_and_fractional_usd_cents_are_rejected(): void
    {
        $this->provider = array_replace($this->provider, ['coin' => 'USDT', 'usd_rate' => '0.99']);
        config(['payment.providers.binance' => $this->provider]);
        $this->actingAs($this->owner)->postJson('/api/wallet/deposit', ['amount' => '10.001', 'provider' => 'binance'])->assertUnprocessable();
        $deposit = $this->deposit('9.90');
        $this->assertSame('USDT', $deposit->coin);
        $this->assertSame('9.9', $deposit->crypto_amount);
        $this->assertSame('1', $deposit->usd_rate);
    }

    public function test_legacy_bnb_configuration_cannot_create_new_orders(): void
    {
        config(['payment.providers.binance.coin' => 'BNB']);
        $this->actingAs($this->owner)->getJson('/api/wallet/payment/providers')->assertOk()->assertJsonMissing(['id' => 'binance']);
        $this->postJson('/api/wallet/deposit', ['provider' => 'binance', 'amount' => 5])->assertUnprocessable();
        $this->assertDatabaseCount('binance_deposits', 0);
    }

    public function test_other_provider_callbacks_cannot_process_binance_orders(): void
    {
        $deposit = $this->deposit();
        $this->expectException(\UnexpectedValueException::class);
        app(\App\Services\Payment\PaymentProcessService::class)->getHandler($deposit->payment->reference_id);
    }

    public function test_self_approval_and_moderator_approval_are_forbidden(): void
    {
        $deposit = $this->deposit();
        app(BinanceDepositService::class)->submit($deposit, '0x'.str_repeat('e', 64));
        $this->owner->update(['role' => UserRole::ADMIN]);
        $form = ['decision' => 'approve', 'review_note' => 'Receipt and sender independently verified.', 'verified_receipt_and_owner' => 1];
        $this->actingAs($this->owner)->post(route('admin.binance.review', $deposit->id), $form)->assertForbidden();
        $this->admin->update(['role' => UserRole::MODERATOR]);
        $this->actingAs($this->admin)->post(route('admin.binance.review', $deposit->id), $form)->assertRedirect(route('admin.auth.login'));
        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    public function test_admin_has_no_rate_or_coin_fields_and_server_ignores_injected_values(): void
    {
        $form = Livewire::actingAs($this->admin)->test(\App\Livewire\Admin\Config\Binance::class)
            ->assertDontSeeHtml('wire:model="formData.usd_rate"')->assertDontSeeHtml('wire:model="formData.coin"')
            ->set('formData.status', true)->set('formData.address', $this->provider['address'])
            ->call('submitForm')->assertHasErrors('formData.address_confirmed')
            ->set('formData.address_confirmed', true)->set('formData.coin', 'BNB')->set('formData.usd_rate', '500')
            ->call('submitForm')->assertHasNoErrors()->assertRedirect();
        $this->assertSame('USDT', app(BinanceSettings::class)->binance_coin);
        $this->assertSame('1', app(BinanceSettings::class)->binance_usd_rate);
    }

    public function test_minimum_and_maximum_and_client_coin_tampering(): void
    {
        $this->actingAs($this->owner);
        $url = '/api/wallet/deposit';
        $this->postJson($url, ['amount' => '4.99', 'provider' => 'binance'])->assertUnprocessable();
        $this->postJson($url, ['amount' => '1000.01', 'provider' => 'binance'])->assertUnprocessable();
        foreach (['5', '10'] as $amount) {
            $this->postJson($url, ['amount' => $amount, 'provider' => 'binance', 'coin' => 'BNB', 'usd_rate' => '500'])
                ->assertOk()->assertJsonPath('data.is_hosted_checkout', true);
            $deposit = BinanceDeposit::latest('id')->firstOrFail();
            $this->assertSame($amount, $deposit->crypto_amount);
            $this->assertSame('USDT', $deposit->coin);
            $this->assertSame('1', $deposit->usd_rate);
        }
        $this->getJson('/api/wallet/payment/providers')->assertOk()->assertJsonFragment(['id' => 'binance', 'min_amount' => 5]);
    }

    public function test_low_maximum_disables_provider_and_admin_cannot_enable_it(): void
    {
        config(['wallet.deposit.max_amount' => 4]);
        $this->actingAs($this->owner)->getJson('/api/wallet/payment/providers')->assertOk()->assertJsonMissing(['id' => 'binance']);
        Livewire::actingAs($this->admin)->test(\App\Livewire\Admin\Config\Binance::class)
            ->set('formData.status', true)->set('formData.address', $this->provider['address'])
            ->set('formData.address_confirmed', true)->call('submitForm')->assertHasErrors('formData.status');
    }

    public function test_legacy_bnb_orders_remain_readable_and_reviewable_when_gateway_disabled(): void
    {
        $deposit = $this->deposit();
        $deposit->update(['coin' => 'BNB', 'crypto_amount' => '0.02', 'usd_rate' => '500']);
        config(['payment.providers.binance.status' => false]);
        $this->actingAs($this->owner)->get(route('binance.deposits.show', $deposit->payment->payment_uuid))
            ->assertOk()->assertSee('BNB')->assertSee('0.02')->assertDontSee('Payment details');
        app(BinanceDepositService::class)->submit($deposit, '0x'.str_repeat('d', 64));
        app(BinanceDepositService::class)->review($deposit, $this->admin, true, 'Legacy BNB receipt and owner independently verified.');
        $this->assertSame('BNB', $deposit->fresh()->coin);
        $this->assertEquals(10, $this->owner->wallet->fresh()->balance->getAmount());
    }

    public function test_migration_disables_legacy_gateway_without_changing_orders_or_address(): void
    {
        $deposit = $this->deposit();
        $deposit->update(['coin' => 'BNB', 'crypto_amount' => '0.02', 'usd_rate' => '500']);
        $settings = app(BinanceSettings::class);
        $settings->binance_coin = 'BNB'; $settings->binance_status = true;
        $settings->binance_usd_rate = '5'; $settings->binance_address = $this->provider['address']; $settings->save();
        $migration = require database_path('settings/2026_12_29_180000_fix_binance_usdt_policy.php');
        $migration->up();
        $settings->refresh();
        $this->assertFalse($settings->binance_status);
        $this->assertSame('USDT', $settings->binance_coin);
        $this->assertSame('1', $settings->binance_usd_rate);
        $this->assertSame($this->provider['address'], $settings->binance_address);
        $this->assertSame('0.02', $deposit->fresh()->crypto_amount);
        $this->assertSame('BNB', $deposit->fresh()->coin);
        $this->assertSame('500', $deposit->fresh()->usd_rate);
    }

    public function test_disabled_gateway_allows_blank_details_and_zero_address_is_rejected(): void
    {
        Livewire::actingAs($this->admin)->test(\App\Livewire\Admin\Config\Binance::class)
            ->set('formData.status', false)->call('submitForm')->assertHasNoErrors();
        Livewire::actingAs($this->admin)->test(\App\Livewire\Admin\Config\Binance::class)
            ->set('formData.status', true)->set('formData.address', '0x'.str_repeat('0', 40))
            ->set('formData.address_confirmed', true)->call('submitForm')->assertHasErrors('formData.address')
            ->assertHasNoErrors('formData.address_confirmed');
    }

    public function test_admin_settings_require_valid_address_rate_and_reject_normal_users(): void
    {
        Livewire::actingAs($this->admin)->test(\App\Livewire\Admin\Config\Binance::class)
            ->set('formData.status', true)->call('submitForm')->assertHasErrors('formData.address')
            ->set('formData.address', $this->provider['address'])->set('formData.address_confirmed', true)
            ->call('submitForm')->assertHasNoErrors()->assertRedirect();
        $settings = app(BinanceSettings::class);
        $this->assertTrue($settings->binance_status);
        $this->assertSame('1', $settings->binance_usd_rate);
        Livewire::actingAs($this->owner)->test(\App\Livewire\Admin\Config\Binance::class)
            ->call('submitForm')->assertForbidden();
    }

    public function test_bound_sender_requires_finalized_exact_transfer_and_replays_once(): void
    {
        $order = $this->deposit();
        $sender = '0x'.str_repeat('2', 40);
        $hash = '0x'.str_repeat('a', 64);
        $service = app(\App\Services\Payment\Binance\BinanceReconciler::class);
        $service->bind($order->payment->payment_uuid, $this->owner->id, $this->admin, $sender, 'Verified personal wallet ownership via signed challenge.');
        $this->travel(20)->seconds();
        app(BinanceDepositService::class)->submit($order, $hash);
        $token = '0x55d398326f99059ff775485246999027b3197955';
        $block = '0x'.str_repeat('b', 64);
        $receipt = ['transactionHash' => $hash, 'blockNumber' => '0x10', 'blockHash' => $block,
            'status' => '0x1', 'from' => $sender, 'to' => $token, 'logs' => [[
                'address' => $token, 'topics' => [
                    '0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef',
                    '0x'.str_repeat('0', 24).str_repeat('2', 40), '0x'.str_repeat('0', 24).str_repeat('1', 40),
                ], 'data' => '0x'.str_pad('8ac7230489e80000', 64, '0', STR_PAD_LEFT),
            ]]];
        $height = '0xf';
        \Illuminate\Support\Facades\Http::fake(function ($request) use (&$receipt, &$height, $block) {
            return \Illuminate\Support\Facades\Http::response(['result' => match ($request['method']) {
                'eth_chainId' => '0x38',
                'eth_getTransactionReceipt' => $receipt,
                'eth_getBlockByNumber' => ['number' => $request['params'][0] === 'finalized' ? $height : '0x10',
                    'hash' => $block, 'timestamp' => '0x'.dechex(now()->timestamp - 5)],
            }]);
        });
        $service->reconcile($order->fresh());
        $height = '0x11';
        $receipt['from'] = '0x'.str_repeat('4', 40);
        $service->reconcile($order->fresh());
        $receipt['from'] = $sender;
        $receipt['status'] = '0x0';
        $service->reconcile($order->fresh());
        $this->assertDatabaseCount('wallet_transactions', 0);
        $receipt['status'] = '0x1';
        $service->reconcile($order->fresh());
        $service->reconcile($order->fresh());
        $this->assertDatabaseCount('wallet_transactions', 1);
        $this->assertEquals(10, $this->owner->wallet->fresh()->balance->getAmount());
    }

    public function test_wallet_history_projects_only_own_submitted_claims_until_ledger_posting(): void
    {
        $order = $this->deposit();
        $this->actingAs($this->owner);
        $history = fn () => app(\App\Http\Controllers\Api\User\Wallet\WalletController::class)
            ->getTransactions(request())->getData(true)['data']['today'];
        $this->assertCount(0, $history());
        $service = app(BinanceDepositService::class);
        $service->submit($order, '0x'.str_repeat('a', 64));
        $this->assertSame('pending', $history()[0]['status']['key']);
        $this->assertDatabaseCount('wallet_transactions', 0);
        $service->review($order, $this->admin, true, 'Independently verified order receipt and owner.');
        $this->assertCount(1, $history());
        $this->assertSame('completed', $history()[0]['status']['key']);
    }

    public function test_rejection_is_visible_only_to_owner_and_does_not_credit(): void
    {
        $order = $this->deposit();
        $service = app(BinanceDepositService::class);
        $service->submit($order, '0x'.str_repeat('b', 64));
        $service->review($order, $this->admin, false, 'Receipt ownership could not be established.');
        $history = fn () => app(\App\Http\Controllers\Api\User\Wallet\WalletController::class)
            ->getTransactions(request())->getData(true)['data']['today'];
        $this->actingAs($this->owner);
        $this->assertSame('failed', $history()[0]['status']['key']);
        Wallet::firstOrCreate(['user_id' => $this->admin->id], ['currency' => 'USD', 'balance' => 0, 'wallet_number' => 'BINANCE-ADMIN']);
        $this->actingAs($this->admin);
        $this->assertCount(0, $history());
        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    public function test_mail_checkout_only_exposes_own_order_and_expires_in_ten_minutes(): void
    {
        config(['binance.mail_checkout' => true]);
        $order = $this->deposit('5.00');
        $this->assertTrue($order->mail_checkout);
        $this->assertEqualsWithDelta(600, $order->created_at->diffInSeconds($order->quote_expires_at), 1);
        $uuid = $order->payment->payment_uuid;
        $status = route('binance.deposits.status', $uuid);
        $this->actingAs($this->admin)->getJson($status)->assertNotFound();
        $this->actingAs($this->owner)->getJson($status)->assertOk()->assertJsonPath('state', 'awaiting_payment');
        $this->get(route('binance.deposits.show', $uuid))->assertSee($uuid)
            ->assertSee('data-deposit-qr', false)->assertDontSee('name="transaction_hash"', false);
        $this->post(route('binance.deposits.submit', $uuid), ['transaction_hash' => '0x'.str_repeat('a', 64)])->assertConflict();
        $this->travel(11)->minutes();
        $this->getJson($status)->assertJsonPath('state', 'quote_expired');
        $this->get(route('binance.deposits.show', $uuid))->assertDontSee('data-deposit-qr', false);
    }

    public function test_ten_same_second_notices_never_claim_an_order_and_only_replays_are_deduplicated(): void
    {
        config(['binance.mail_checkout' => true]);
        $firstOwner = $this->owner;
        for ($i = 0; $i < 10; $i++) {
            if ($i > 0) {
                $this->owner = AdBuilderFixtures::createUser('binance-mail-owner-'.$i);
                $this->owner->wallet()->firstOrCreate([], ['currency' => 'USD', 'balance' => 0, 'wallet_number' => 'BINANCE-MAIL-'.$i]);
            }
            $orders[] = $this->deposit('5.00');
        }
        $this->owner = $firstOwner;
        $this->travel(30)->seconds();
        $utc = now()->utc()->format('Y-m-d H:i:s');
        $inbox = app(\App\Services\Payment\Binance\BinanceMailInbox::class);
        for ($i = 9; $i >= 0; $i--) {
            $content = $this->binanceNotice("test-$i", $utc);
            $this->assertTrue($inbox->record($content));
            $this->assertFalse($inbox->record($content));
        }
        $this->assertFalse($inbox->record($this->binanceNotice('before', '2026-01-32 17:26:40')));
        $this->assertFalse($inbox->record(str_replace('do-not-reply@ses.binance.com', 'outside@example.test', $content)));
        $this->assertDatabaseCount('binance_mail_notices', 10);
        $notice = \App\Models\BinanceMailNotice::firstOrFail();
        $this->assertCount(10, $notice->candidates()->get()->pluck('payment.user_id')->unique());
        $this->assertSame($utc, $notice->reported_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(0, $notice->reported_at->getOffset());
        $this->actingAs($this->owner)->get(route('admin.binance.notices'))->assertRedirect(route('admin.auth.login'));
        $this->actingAs($this->admin)->get(route('admin.binance.notices'))->assertOk()->assertSee('Binance deposit notices');
        $this->get(route('admin.binance.candidates', $notice->id))->assertOk()->assertSee($orders[0]->payment->payment_uuid);
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->assertDatabaseMissing('binance_deposits', ['state' => 'processing']);
    }

    public function test_internal_transfer_is_reserved_once_and_posts_after_processing_even_if_qr_expired(): void
    {
        config(['binance.mail_checkout' => true]);
        $first = $this->deposit('5.00');
        $second = $this->deposit('5.00');
        $this->travel(11)->minutes();
        $paidAt = now()->utc()->format('Y-m-d H:i:s');
        $url = route('admin.binance.verify-internal', $first->id);
        $form = [
            'binance_reference' => 'Off-chain Transfer 448059128576',
            'verified_amount' => '5.00',
            'verified_paid_at' => $paidAt,
            'review_note' => 'Verified recipient Binance record and independently confirmed order ownership.',
            'verified_receipt_and_owner' => '1',
        ];

        $this->actingAs($this->admin)->post($url, array_replace($form, ['verified_amount' => '5.01']))
            ->assertSessionHasErrors('verified_amount');
        $this->post($url, $form)->assertRedirect(route('admin.payments.show', $first->payment_id));
        $this->post($url, $form)->assertRedirect();
        $this->post(route('admin.binance.verify-internal', $second->id),
            array_replace($form, ['binance_reference' => '448059128576']))->assertSessionHasErrors('binance_reference');

        $service = app(BinanceDepositService::class);
        $service->finalizeInternal($first->id);
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->assertSame('processing', $first->fresh()->state);
        $this->assertSame('awaiting_payment', $second->fresh()->state);
        $this->actingAs($this->owner);
        $history = fn () => app(\App\Http\Controllers\Api\User\Wallet\WalletController::class)
            ->getTransactions(request())->getData(true)['data']['today'];
        $this->assertTrue($history()[0]['binance_processing']);
        $this->assertSame($paidAt.' UTC', $history()[0]['date']['formatted']);
        $this->assertSame($first->payment->payment_uuid, $history()[0]['binance_order_id']);

        $this->travel(5)->seconds();
        $service->finalizeInternal($first->id);
        $service->finalizeInternal($first->id);
        $this->assertDatabaseCount('binance_deposit_receipts', 1);
        $this->assertDatabaseCount('wallet_transactions', 1);
        $this->assertCount(1, $history());
        $this->assertSame('completed', $history()[0]['status']['key']);
        $this->assertSame('448059128576', $history()[0]['tnx_id']);
        $this->assertSame($paidAt.' UTC', $history()[0]['date']['formatted']);
        $this->assertEquals(5, $this->owner->wallet->fresh()->balance->getAmount());
    }

    private function binanceNotice(string $id, string $utc): string
    {
        return "From: Binance <do-not-reply@ses.binance.com>\r\n"
            ."Subject: [Binance] USDT Deposit Confirmed - $utc (UTC) -\r\n $utc (UTC)\r\n"
            ."Message-ID: <$id@example.test>\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            .base64_encode('<h1>USDT Deposit Successful</h1><p>Your deposit of 5 USDT is now available in your Binance account.</p>');
    }
}
