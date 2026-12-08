<?php

use App\Enums\Ad\AdApproval;
use App\Enums\Ad\AdStatus;
use App\Models\Ad;
use App\Models\AdDelivery;
use App\Models\AdEvent;
use App\Services\Ad\AdDeliveryService;
use App\Services\Ad\AdRewardService;
use App\Services\Ad\FixedViewCampaignBudget;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Support\AdBuilderFixtures;

if (getenv('APP_ENV') !== 'testing' || getenv('DB_CONNECTION') !== 'mysql'
    || getenv('DB_HOST') !== '127.0.0.1' || ! preg_match('/^zulors_campaign_qa(?:_[a-z0-9]+)?$/', getenv('DB_DATABASE') ?: '')) {
    throw new RuntimeException('A loopback, isolated Zulors campaign MySQL database is required.');
}

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config(['ads.campaign_fixed_view_enabled' => true]);
if (DB::connection()->getDatabaseName() !== getenv('DB_DATABASE') || DB::connection()->getDriverName() !== 'mysql') {
    throw new RuntimeException('Laravel did not select the isolated MySQL database.');
}

function requireOutcome(bool $condition, string $message): void
{
    if (! $condition) throw new RuntimeException($message);
}

function viewabilityRequest(): Request
{
    return Request::create('/?placement=feed', 'POST', ['visible_ratio' => 0.8, 'visible_seconds' => 1],
        server: ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_CLIENT_SESSION' => 'campaign-concurrency-viewer']);
}

[$script, $operation, $id, $barrier, $worker] = array_pad($argv, 5, null);
if ($operation) {
    touch($barrier.'.ready-'.$worker);
    $deadline = microtime(true) + 15;
    while (!is_file($barrier.'.go') && microtime(true) < $deadline) {
        clearstatcache();
        usleep(10_000);
    }
    requireOutcome(is_file($barrier.'.go'), 'The concurrency test did not release both workers.');
    try {
        match ($operation) {
        'approve' => app(AdRewardService::class)->activate(Ad::findOrFail($id), approve: true),
        'view', 'compete' => app(AdDeliveryService::class)->markViewable(AdDelivery::findOrFail($id), viewabilityRequest()),
        'refund' => app(AdRewardService::class)->refundUnusedAdBudget(Ad::findOrFail($id)),
        };
    } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
        if ($operation !== 'compete' || ! in_array($exception->getStatusCode(), [404, 409], true)) throw $exception;
    }
    exit(0);
}

function runConcurrently(string $operation, int|array $id): void
{
    $barrier = tempnam(sys_get_temp_dir(), 'zulors-campaign-race-');
    $workers = [];
    try {
        for ($index = 1; $index <= 2; $index++) {
            $record = is_array($id) ? $id[$index - 1] : $id;
            $process = new Process([PHP_BINARY, __FILE__, $operation, (string) $record, $barrier, (string) $index], timeout: 25);
            $workers[] = $process;
            $process->start();
        }
        $deadline = microtime(true) + 15;
        while ((!is_file($barrier.'.ready-1') || !is_file($barrier.'.ready-2')) && microtime(true) < $deadline) {
            clearstatcache();
            usleep(10_000);
        }
        requireOutcome(is_file($barrier.'.ready-1') && is_file($barrier.'.ready-2'), 'Both workers must be ready.');
        touch($barrier.'.go');
        foreach ($workers as $worker) {
            $worker->wait();
            requireOutcome($worker->isSuccessful(), $worker->getOutput().$worker->getErrorOutput());
        }
    } finally {
        foreach ($workers as $worker) $worker->stop(0);
        foreach (['', '.ready-1', '.ready-2', '.go'] as $suffix) {
            if (is_file($barrier.$suffix)) unlink($barrier.$suffix);
        }
    }
}

$owner = AdBuilderFixtures::createUser('campaign-race-'.bin2hex(random_bytes(6)));
$owner->wallet()->create(['wallet_number' => 'QA-'.$owner->id, 'currency' => 'USD', 'balance' => 100]);
$ad = $owner->advertising()->create([
    'title' => 'Concurrent test campaign', 'content' => 'An isolated test fixture.',
    'status' => AdStatus::PUBLISHED, 'approval' => AdApproval::PENDING, 'type' => 'image',
    'placement_flags' => ['feed'], 'total_budget' => 25, 'price_per_view' => 0.10,
]);

runConcurrently('approve', $ad->id);
$ad->refresh();
requireOutcome($ad->approval === AdApproval::APPROVED
    && (float) $owner->wallet()->firstOrFail()->balance->getAmount() === 75.0, 'Campaign approval must allocate funds exactly once.');
$delivery = app(AdDeliveryService::class)->create($ad, viewabilityRequest());
runConcurrently('view', $delivery->id);
requireOutcome(AdEvent::where('ad_id', $ad->id)->where('event_type', 'billable_impression')->count() === 1
    && (float) $ad->fresh()->spent_budget === 0.10, 'The same delivery must be charged exactly once.');
runConcurrently('refund', $ad->id);
requireOutcome((float) $owner->wallet()->firstOrFail()->balance->getAmount() === 99.90,
    'The unused amount must be refunded exactly once.');
$fixed = $owner->advertising()->create([
    'title' => 'Fixed rate race', 'content' => 'Deliveries compete for one complete billing unit.',
    'status' => AdStatus::PUBLISHED, 'approval' => AdApproval::PENDING, 'type' => 'image',
    'placement_flags' => ['feed'], 'total_budget' => 0.15, 'daily_budget' => 0.15,
    'price_per_view' => 0.10, 'billing_policy_version' => FixedViewCampaignBudget::VERSION,
]);
runConcurrently('approve', $fixed->id);
$fixed->refresh();
$first = app(AdDeliveryService::class)->create($fixed, viewabilityRequest());
$second = app(AdDeliveryService::class)->create($fixed, viewabilityRequest());
AdDelivery::query()->whereKey([$first->id, $second->id])->update(['served_at' => now()->subSeconds(3)]);
runConcurrently('compete', [$first->id, $second->id]);
requireOutcome(AdEvent::where('ad_id', $fixed->id)->where('event_type', 'billable_impression')->count() === 1
    && (float) $fixed->fresh()->spent_budget === 0.10, 'Different deliveries must not overspend the final budget unit.');
runConcurrently('refund', $fixed->id);
requireOutcome((float) $owner->wallet()->firstOrFail()->balance->getAmount() === 99.80,
    'The unusable fixed-rate budget remainder must be refunded exactly once.');
echo "MySQL campaign concurrency passed: allocation, duplicate views, competing views and refunds.\n";
