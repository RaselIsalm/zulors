<?php

namespace Tests\Feature;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Laravel\Horizon\ProvisioningPlan;
use PDOException;
use Tests\TestCase;

class WalletAvailabilityTest extends TestCase
{
    public function test_wallet_recovers_from_mysql_outage_without_replaying_a_payment(): void
    {
        $pdo = new PDOException('connection unavailable');
        $pdo->errorInfo = ['HY000', 2002, 'socket unavailable'];
        $error = new QueryException('mysql', 'select 1', [], $pdo);
        $handler = app(ExceptionHandler::class);
        $response = $handler->render(Request::create('/wallet?action=deposit'), $error);
        $this->assertSame(503, $response->getStatusCode());
        $this->assertSame('5', $response->headers->get('Retry-After'));
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->assertStringContainsString("fetch('/up'", $response->getContent());
        $this->assertStringNotContainsString('socket unavailable', $response->getContent());
        $this->assertStringNotContainsString('/api/wallet/deposit', $response->getContent());
        $api = $handler->render(Request::create('/api/wallet/deposit', 'POST'), $error);
        $this->assertSame(503, $api->getStatusCode());
        $this->assertSame('database_unavailable', json_decode($api->getContent(), true)['code']);
    }

    public function test_staging_covers_all_queues_with_bounded_worker_pools(): void
    {
        $plan = ProvisioningPlan::get('test');
        $queues = [];
        $processes = 0;
        foreach (config('horizon.environments.staging') as $name => $settings) {
            $options = $plan->optionsFor('staging', $name);
            $queues = array_merge($queues, explode(',', $options->queue));
            $processes += 1 + $options->maxProcesses;
        }

        $this->assertLessThanOrEqual(18, $processes);
        $this->assertEqualsCanonicalizing(
            array_unique(array_merge(...array_values(array_column(config('horizon.environments.local'), 'queue')))),
            array_unique($queues)
        );
        $this->assertSame('redis-chat', $plan->optionsFor('staging', 'supervisor-chat-media')->connection);
        $this->assertFalse($plan->optionsFor('staging', 'supervisor-media-video')->balancing());
        $this->assertTrue($plan->optionsFor('production', 'supervisor-media-video')->balancing());
    }
}
