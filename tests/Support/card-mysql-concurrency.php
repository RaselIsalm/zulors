<?php

use App\Models\VirtualCard;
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
if (isset($argv[1])) {
    [, $barrier, $id] = $argv;
    touch("$barrier.$id");
    $deadline = microtime(true) + 20;
    while (!is_file("$barrier.go")) {
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('Authorization worker timed out.');
        }
        usleep(10000);
    }
    app(CardActivity::class)->authorize([
        'card_id' => $id, 'card_transaction_id' => $id, 'card_transaction_event_id' => $id,
        'transaction_type' => 'AUTHORIZATION', 'transaction_category' => 'PURCHASE',
        'transaction_currency' => 'USD', 'transaction_amount' => 8,
    ], $id, 'test');
    exit(0);
}

$user = AdBuilderFixtures::createUser('virtual-card-race');
$wallet = Wallet::updateOrCreate(['user_id' => $user->id], [
    'currency' => 'USD', 'balance' => 10, 'wallet_number' => 'VIRTUAL-CARD-RACE',
]);
$barrier = tempnam(sys_get_temp_dir(), 'card-race-');
$workers = [];
$ids = [(string) Str::uuid(), (string) Str::uuid()];
try {
    foreach ($ids as $id) {
        VirtualCard::create([
            'id' => $id, 'client_request_id' => $id, 'provider_id' => $id, 'user_id' => $user->id,
            'wallet_id' => $wallet->id, 'provider_mode' => 'test', 'wallet_posting' => false,
            'status' => 'active', 'fee_cents' => 0, 'nickname' => 'Test', 'purpose' => 'business',
            'limit_cents' => 500000, 'interval' => 'MONTHLY', 'program' => ['purpose' => 'COMMERCIAL'],
        ]);
        $worker = new Process([PHP_BINARY, __FILE__, $barrier, $id]);
        $workers[] = $worker;
        $worker->start();
    }
    $deadline = microtime(true) + 20;
    while (!is_file("$barrier.$ids[0]") || !is_file("$barrier.$ids[1]")) {
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('MySQL workers did not start.');
        }
        usleep(10000);
    }
    touch("$barrier.go");
    foreach ($workers as $worker) {
        if ($worker->wait() !== 0) {
            throw new RuntimeException($worker->getErrorOutput());
        }
    }
    $results = DB::table('virtual_card_receipts')->where('kind', 'authorization')->whereIn('resource_id', $ids)
        ->orderBy('result')->pluck('result')->all();
    $held = DB::table('virtual_card_reservations')->where('wallet_id', $wallet->id)->sum('held_cents');
    if ($results !== ['authorized', 'declined'] || (int) $held !== 800) {
        throw new RuntimeException('Expected exactly one approved $8 hold against a shared $10 test wallet.');
    }
    echo "Concurrent card authorizations passed.\n";
} finally {
    foreach ($workers as $worker) {
        $worker->stop(0);
    }
    foreach ([$barrier, "$barrier.go", "$barrier.$ids[0]", "$barrier.$ids[1]"] as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }
}
