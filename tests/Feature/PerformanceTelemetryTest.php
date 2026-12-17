<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class PerformanceTelemetryTest extends TestCase
{
    public function test_coarse_device_and_network_context_is_accepted_and_logged(): void
    {
        $logger = \Mockery::mock();
        $logger->shouldReceive('info')
            ->once()
            ->with('client_performance_batch', \Mockery::on(function (array $context): bool {
                $event = $context['events'][0] ?? [];

                return ($event['metric'] ?? null) === 'api_duration'
                    && ($event['android_api'] ?? null) === 31
                    && ($event['low_ram'] ?? null) === true
                    && ($event['device_memory'] ?? null) === '2'
                    && ($event['network'] ?? null) === '3g'
                    && ($event['server_ms'] ?? null) === 286.4;
            }));

        Log::shouldReceive('channel')->once()->with('performance')->andReturn($logger);

        $this->postJson('/api/performance/events', [
            'events' => [[
                'metric' => 'api_duration',
                'value' => 487.25,
                'variant' => 'mobile',
                'route' => 'home_index',
                'category' => 'timeline',
                'android_api' => 31,
                'low_ram' => true,
                'device_memory' => '2',
                'network' => '3g',
                'server_ms' => 286.4,
            ]],
        ])->assertNoContent();
    }

    public function test_unsupported_device_api_is_rejected(): void
    {
        $this->postJson('/api/performance/events', [
            'events' => [[
                'metric' => 'inp',
                'value' => 150,
                'variant' => 'mobile',
                'android_api' => 23,
            ]],
        ])->assertUnprocessable();
    }

    public function test_1080p_playback_rendition_is_accepted_for_quality_telemetry(): void
    {
        $logger = \Mockery::mock();
        $logger->shouldReceive('info')
            ->once()
            ->with('client_performance_batch', \Mockery::on(function (array $context): bool {
                return ($context['events'][0]['rendition'] ?? null) === '1080p';
            }));

        Log::shouldReceive('channel')->once()->with('performance')->andReturn($logger);

        $this->postJson('/api/performance/events', [
            'events' => [[
                'metric' => 'media_rendition',
                'value' => 1080,
                'category' => 'explore',
                'rendition' => '1080p',
            ]],
        ])->assertNoContent();
    }

    public function test_stall_duration_metric_is_accepted_with_coarse_transport_context(): void
    {
        $logger = \Mockery::mock();
        $logger->shouldReceive('info')
            ->once()
            ->with('client_performance_batch', \Mockery::on(function (array $context): bool {
                $event = $context['events'][0] ?? [];
                return ($event['metric'] ?? null) === 'media_stall_duration'
                    && ($event['rendition'] ?? null) === 'hls'
                    && ! array_key_exists('media_id', $event)
                    && ! array_key_exists('url', $event);
            }));

        Log::shouldReceive('channel')->once()->with('performance')->andReturn($logger);

        $this->postJson('/api/performance/events', [
            'events' => [[
                'metric' => 'media_stall_duration',
                'value' => 1350,
                'category' => 'explore',
                'rendition' => 'hls',
            ]],
        ])->assertNoContent();
    }

    public function test_reel_navigation_and_feed_outcomes_can_be_logged_together(): void
    {
        $events = [
            ['metric' => 'reel_swipe_first_frame', 'value' => 289.5],
            ['metric' => 'reel_swipe_playback_ready', 'value' => 1],
            ['metric' => 'reel_feed_page_ms', 'value' => 342],
            ['metric' => 'reel_feed_page_error', 'value' => 0],
            ['metric' => 'reel_entry_first_frame_ms', 'value' => 512, 'reels_compact' => true, 'reels_handoff' => false],
            ['metric' => 'reel_tail_wait', 'value' => 1],
        ];
        $logger = \Mockery::mock();
        $logger->shouldReceive('info')->once()->with('client_performance_batch', \Mockery::on(
            fn (array $context) => array_column($context['events'], 'metric') === array_column($events, 'metric')
                && array_column($context['events'], 'value') === [289.5, 1.0, 342.0, 0.0, 512.0, 1.0]
                && $context['events'][4]['reels_compact'] === true && $context['events'][4]['reels_handoff'] === false
        ));
        Log::shouldReceive('channel')->once()->with('performance')->andReturn($logger);

        $this->postJson('/api/performance/events', ['events' => $events])->assertNoContent();
    }
}
