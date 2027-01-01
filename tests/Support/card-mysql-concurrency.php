<?php

use App\Models\VirtualCard;
use App\Models\User;
use App\Services\Issuing\CardOrders;
use App\Services\Issuing\CompanyCards;
use App\Services\Wallet\WalletPostingService;
use App\Settings\VirtualCardSettings;
use App\Enums\Wallet\TransactionDirection;
use App\Enums\Wallet\TransactionType;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use App\Models\Wallet;
use App\Services\Issuing\CardActivity;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\AdBuilderFixtures;

if (getenv('APP_ENV') !== 'testing' || getenv('DB_DATABASE') !== 'zulors_campaign_qa') {
    throw new RuntimeException('Requires the disposable CI database.');
}
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(function (Throwable $error): never {
    fwrite(STDERR, $error->getMessage().PHP_EOL);
    exit(1);
});
if (DB::connection()->getDriverName() !== 'mysql' || DB::connection()->getDatabaseName() !== getenv('DB_DATABASE')) {
    throw new RuntimeException('Unexpected database.');
}
Http::preventStrayRequests();
config(['broadcasting.default' => 'null']);

function checkoutRequest(User $owner): Request
{
    $request = Request::create('/api/wallet/virtual-cards', 'POST');
    $request->setUserResolver(fn () => $owner);

    return $request;
}

function orderConfig(array $ids): void
{
    config(['cache.default' => 'array', 'issuing.live.account' => 'acct_card_race', 'issuing.live.members' => array_map('strval', $ids)]);
    $settings = app(VirtualCardSettings::class);
    app()->instance(VirtualCardSettings::class, $settings);
    $settings->airwallex_mode = 'live';
    $settings->setProfile('live', [
        'enabled' => true, 'company_fee_cents' => 100, 'program' => 'COMMERCIAL',
        'client_id' => 'fake', 'api_key' => 'fake', 'account_id' => 'acct_card_race',
        'remote_secret' => 'fake', 'webhook_secret' => 'fake', 'max_cards' => 1,
        'company_limit_cents' => 500000, 'funding' => 'remote',
    ]);
    cache()->put($settings->probeKey('live'), 'ready', 180);
}

if (isset($argv[1])) {
    [, $barrier, $id] = $argv;
    $action = $argv[3] ?? 'authorize';
    if ($action === 'order') {
        $owner = User::findOrFail($argv[4]);
        orderConfig([$owner->id]);
    }
    touch("$barrier.$id");
    $deadline = microtime(true) + 20;
    while (!is_file("$barrier.go")) {
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('Authorization worker timed out.');
        }
        usleep(10000);
    }
    if ($action === 'order') {
        $card = app(CardOrders::class)->create(checkoutRequest($owner), $argv[5]);
        echo $card->id;
        exit(0);
    }
    if ($action === 'linked-adjustment') {
        orderConfig([$argv[4]]);
        \Illuminate\Support\Facades\Queue::fake();
        try {
            $posted = app(WalletPostingService::class)->post(User::findOrFail($argv[4]), 800,
                TransactionDirection::OUTGOING, TransactionType::ADJUSTMENT, [], $id);
            echo $posted instanceof \App\Services\Wallet\PendingWalletDebit ? 'pending' : 'unexpected';
        } catch (ValidationException) {
            echo 'declined';
        }
        exit(0);
    }
    if ($action === 'withdraw') {
        try {
            app(WalletPostingService::class)->post(User::findOrFail($argv[4]), 800,
                TransactionDirection::OUTGOING, TransactionType::WITHDRAW, [], $id);
            echo 'withdrawn';
        } catch (ValidationException) {
            echo 'declined';
        }
        exit(0);
    }
    if ($action === 'purchase') {
        orderConfig([$argv[4]]);
    }
    $approved = app(CardActivity::class)->authorize([
        'card_id' => $id, 'account_id' => 'acct_card_race', 'card_transaction_id' => $id, 'card_transaction_event_id' => $id,
        'transaction_type' => 'AUTHORIZATION', 'transaction_category' => 'PURCHASE',
        'transaction_currency' => 'USD', 'transaction_amount' => 8,
    ], $id, $action === 'purchase' ? 'live' : 'test');
    echo $approved ? 'authorized' : 'declined';
    exit(0);
}

$user = AdBuilderFixtures::createUser('virtual-card-race');
$wallet = Wallet::updateOrCreate(['user_id' => $user->id], [
    'currency' => 'USD', 'balance' => 10, 'wallet_number' => 'VIRTUAL-CARD-RACE',
]);

function race(array $commands): array
{
    $barrier = tempnam(sys_get_temp_dir(), 'card-race-');
    $workers = [];
    try {
        foreach ($commands as $id => $arguments) {
            $worker = new Process([PHP_BINARY, __FILE__, $barrier, $id, ...$arguments]);
            $workers[] = $worker;
            $worker->start();
        }
        $deadline = microtime(true) + 20;
        foreach (array_keys($commands) as $id) {
            while (!is_file("$barrier.$id")) {
                if (microtime(true) >= $deadline) {
                    throw new RuntimeException('MySQL card workers did not reach the barrier.');
                }
                usleep(10000);
            }
        }
        touch("$barrier.go");
        $results = [];
        foreach ($workers as $worker) {
            if ($worker->wait() !== 0) {
                throw new RuntimeException($worker->getErrorOutput());
            }
            $results[] = trim($worker->getOutput());
        }
        return $results;
    } finally {
        foreach ($workers as $worker) {
            $worker->stop(0);
        }
        foreach ([$barrier, "$barrier.go", ...glob("$barrier.*")] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }
}

$ids = [(string) Str::uuid(), (string) Str::uuid()];
foreach ($ids as $id) {
    VirtualCard::create([
        'id' => $id, 'client_request_id' => $id, 'provider_id' => $id, 'user_id' => $user->id,
        'wallet_id' => $wallet->id, 'provider_mode' => 'test', 'wallet_posting' => false,
        'status' => 'active', 'fee_cents' => 0, 'nickname' => 'Test', 'purpose' => 'business',
        'limit_cents' => 500000, 'interval' => 'MONTHLY', 'program' => ['purpose' => 'COMMERCIAL'],
    ]);
}
race(array_fill_keys($ids, ['authorize']));
$results = DB::table('virtual_card_receipts')->where('kind', 'authorization')->whereIn('resource_id', $ids)
    ->orderBy('result')->pluck('result')->all();
$held = DB::table('virtual_card_reservations')->where('wallet_id', $wallet->id)->sum('held_cents');
if ($results !== ['authorized', 'declined'] || (int) $held !== 800) {
    throw new RuntimeException('Expected exactly one approved $8 hold against a shared $10 test wallet.');
}
echo "Concurrent card authorizations passed.\n";

$users = [$user, AdBuilderFixtures::createUser('virtual-card-second')];
Wallet::updateOrCreate(['user_id' => $users[1]->id], [
    'currency' => 'USD', 'balance' => 10, 'wallet_number' => 'SECOND-CARD-RACE',
]);
orderConfig(array_map(fn ($owner) => $owner->id, $users));
$requests = [];
foreach ($users as $owner) {
    $draft = app(CompanyCards::class)->saveDraft(checkoutRequest($owner), [
        'billing' => ['name' => trim($owner->name)], 'nickname' => trim($owner->name),
    ]);
    $arguments = ['order', (string) $owner->id, $draft['request_id']];
    $requests[(string) Str::uuid()] = $arguments;
    $requests[(string) Str::uuid()] = $arguments;
}
[$one, $oneRetry, $two, $twoRetry] = race($requests);
if ($one !== $oneRetry || $two !== $twoRetry || $one === $two) {
    throw new RuntimeException('Duplicate or mixed-up concurrent orders.');
}
foreach ([$one, $two] as $index => $id) {
    $owner = $users[$index];
    $card = VirtualCard::where('user_id', $owner->id)->where('provider_mode', 'live')->sole();
    if (DB::table('virtual_card_profiles')->where('user_id', $owner->id)->where('provider_mode', 'live')->count() !== 1) {
        throw new RuntimeException('Each owner needs exactly one separate cardholder profile.');
    }
    $cash = $owner->wallet()->firstOrFail();
    if ($card->id !== $id || $card->wallet_id !== $cash->id || (int) $cash->virtual_card_reserved_cents !== 100) {
        throw new RuntimeException('Expected one $1 fee hold per owner.');
    }
}
$providerId = (string) Str::uuid();
$card->update(['provider_id' => $providerId, 'status' => 'active']);
$outcomes = race([$providerId => ['purchase', (string) $owner->id], (string) Str::uuid() => ['withdraw', (string) $owner->id]]);
sort($outcomes);
if (!in_array($outcomes, [['authorized', 'declined'], ['declined', 'withdrawn']], true)
    || app(WalletPostingService::class)->availableCents($cash->refresh()) !== 100) {
    throw new RuntimeException('One $8 purchase or withdrawal must win after the $1 fee hold.');
}
if ((int) $users[0]->wallet()->firstOrFail()->virtual_card_reserved_cents !== 100) {
    throw new RuntimeException('Second owner affected the first live wallet.');
}
echo "Two concurrent owners, duplicate submissions and shared withdrawal/authorization lock passed.\n";

// The linked path has no real-time issuer callback. Competing wallet debits must
// serialize on the same owner and leave the cash untouched until limit read-back.
$first = $users[0]->wallet()->firstOrFail();
$linked = VirtualCard::where('user_id', $users[0]->id)->where('provider_mode', 'live')->sole();
$linked->update(['status' => 'active', 'issue' => null, 'provider_id' => (string) Str::uuid(), 'funded_limit_cents' => 0]);
$attempt = ['linked-adjustment', (string) $users[0]->id];
$results = race([(string) Str::uuid() => $attempt, (string) Str::uuid() => $attempt]);
sort($results);
if ($results !== ['declined', 'pending']
    || DB::table('linked_wallet_debits')->where('wallet_id', $first->id)->where('status', 'pending')->count() !== 1
    || app(WalletPostingService::class)->availableCents($first->refresh()) !== 100
    || (float) $first->balance->getAmount() !== 10.0) {
    throw new RuntimeException('Concurrent issuer-gated debits did not reserve exactly once.');
}
echo "Linked issuer confirmation race passed.\n";
