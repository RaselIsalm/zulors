<?php

namespace App\Http\Controllers\Api\Performance;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class PerformanceTelemetryController extends Controller
{
    private const METRICS = [
        'lcp',
        'cls',
        'inp',
        'route',
        'api_slow',
        'api_duration',
        'startup_shell',
        'startup_visual',
        'home_interactive_ready',
        'notification_target_ready',
        'home_feed_ready',
        'home_feed_first_post',
        'home_feed_initial_failure',
        'home_feed_initial_abort',
        'story_rail_ready',
        'story_rail_failure',
        'story_viewer_first_frame',
        'story_video_stall',
        'story_media_error',
        'story_suggestions_ready',
        'story_suggestions_failure',
        'recommendations_ready',
        'recommendations_failure',
        'reel_poster_ready',
        'reel_handoff_attempt',
        'reel_handoff_first_frame',
        'reel_handoff_playing',
        'reel_handoff_play_blocked',
        'reel_swipe_first_frame',
        'reel_swipe_playback_ready',
        'reel_feed_page_ms',
        'reel_feed_page_error',
        'reel_entry_ui_ms',
        'reel_entry_first_frame_ms',
        'reel_tail_wait',
        'reel_next_slot_wait_ms',
        'reel_prefetch_hit',
        'first_input',
        'long_task',
        'media_first_frame',
        'upload_start',
        'upload_resume_api',
        'upload_verification',
        'call_answer_media_path_ready',
        'call_transport_recovery',
        'media_play_request',
        'media_stall',
        'media_stall_duration',
        'media_recovery',
        'media_fallback',
        'media_terminal_error',
        'media_rendition',
    ];

    private const CATEGORIES = [
        'bootstrap',
        'timeline',
        'explore',
        'profile',
        'messenger',
        'notifications',
        'stories',
        'media-publications',
        'uploads',
        'downloads',
        'calls',
        'api',
    ];

    public function store(Request $request)
    {
        $validated = $request->validate([
            'events' => ['required', 'array', 'min:1', 'max:20'],
            'events.*' => ['required', 'array'],
            'events.*.metric' => ['required', 'string', 'in:'.implode(',', self::METRICS)],
            'events.*.value' => ['required', 'numeric', 'min:0', 'max:600000'],
            'events.*.variant' => ['nullable', 'string', 'in:mobile,desktop'],
            'events.*.route' => ['nullable', 'string', 'regex:/^[a-z0-9_]{1,60}$/'],
            'events.*.launch_context' => ['nullable', 'string', 'in:cold_home,task_restore,notification,oauth,renderer_restore,browser'],
            'events.*.category' => ['nullable', 'string', 'in:'.implode(',', self::CATEGORIES)],
            'events.*.android_api' => ['nullable', 'integer', 'min:24', 'max:99'],
            'events.*.low_ram' => ['nullable', 'boolean'],
            'events.*.reels_compact' => ['nullable', 'boolean'],
            'events.*.reels_handoff' => ['nullable', 'boolean'],
            'events.*.reels_smooth' => ['nullable', 'boolean'],
            'events.*.browser_family' => ['nullable', 'string', 'in:android_app,samsung_internet,chromium,firefox,safari,other'],
            'events.*.device_memory' => ['nullable', 'string', 'in:1,2,4,8p,unknown'],
            'events.*.network' => ['nullable', 'string', 'in:offline,slow-2g,2g,3g,4g,unknown'],
            'events.*.server_ms' => ['nullable', 'numeric', 'min:0', 'max:600000'],
            'events.*.db_ms' => ['nullable', 'numeric', 'min:0', 'max:600000'],
            'events.*.status' => ['nullable', 'integer', 'min:0', 'max:599'],
            'events.*.response_bytes' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'events.*.build_version' => ['nullable', 'string', 'regex:/^[a-zA-Z0-9._-]{1,32}$/'],
            'events.*.cache_status' => ['nullable', 'string', 'in:hit,miss'],
            'events.*.rendition' => ['nullable', 'string', 'in:hls,mp4,direct,180p,240p,360p,480p,720p,1080p'],
        ]);

        $events = array_map(static function (array $event): array {
            return array_filter([
                'metric' => $event['metric'],
                'value' => round((float) $event['value'], 3),
                'variant' => $event['variant'] ?? null,
                'route' => $event['route'] ?? null,
                'launch_context' => $event['launch_context'] ?? null,
                'category' => $event['category'] ?? null,
                'android_api' => isset($event['android_api']) ? (int) $event['android_api'] : null,
                'low_ram' => isset($event['low_ram']) ? (bool) $event['low_ram'] : null,
                'reels_compact' => isset($event['reels_compact']) ? (bool) $event['reels_compact'] : null,
                'reels_handoff' => isset($event['reels_handoff']) ? (bool) $event['reels_handoff'] : null,
                'reels_smooth' => isset($event['reels_smooth']) ? (bool) $event['reels_smooth'] : null,
                'browser_family' => $event['browser_family'] ?? null,
                'device_memory' => $event['device_memory'] ?? null,
                'network' => $event['network'] ?? null,
                'server_ms' => isset($event['server_ms']) ? round((float) $event['server_ms'], 3) : null,
                'db_ms' => isset($event['db_ms']) ? round((float) $event['db_ms'], 3) : null,
                'status' => isset($event['status']) ? (int) $event['status'] : null,
                'response_bytes' => isset($event['response_bytes']) ? (int) $event['response_bytes'] : null,
                'build_version' => $event['build_version'] ?? null,
                'cache_status' => $event['cache_status'] ?? null,
                'rendition' => $event['rendition'] ?? null,
            ], static fn ($value) => $value !== null);
        }, $validated['events']);

        Log::channel('performance')->info('client_performance_batch', [
            'events' => $events,
        ]);

        return response()->noContent();
    }
}
