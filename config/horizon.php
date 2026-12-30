<?php

use Illuminate\Support\Str;

$horizon = [

    /*
    |--------------------------------------------------------------------------
    | Horizon Domain
    |--------------------------------------------------------------------------
    |
    | This is the subdomain where Horizon will be accessible from. If this
    | setting is null, Horizon will reside under the same domain as the
    | application. Otherwise, this value will serve as the subdomain.
    |
    */

    'domain' => env('HORIZON_DOMAIN'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Path
    |--------------------------------------------------------------------------
    |
    | This is the URI path where Horizon will be accessible from. Feel free
    | to change this path to anything you like. Note that the URI will not
    | affect the paths of its internal API that aren't exposed to users.
    |
    */

    'path' => env('HORIZON_PATH', 'zulorslab/horizon'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Redis Connection
    |--------------------------------------------------------------------------
    |
    | This is the name of the Redis connection where Horizon will store the
    | meta information required for it to function. It includes the list
    | of supervisors, failed jobs, job metrics, and other information.
    |
    */

    'use' => 'default',

    /*
    |--------------------------------------------------------------------------
    | Horizon Redis Prefix
    |--------------------------------------------------------------------------
    |
    | This prefix will be used when storing all Horizon data in Redis. You
    | may modify the prefix when you are running multiple installations
    | of Horizon on the same server so that they don't have problems.
    |
    */

    'prefix' => env(
        'HORIZON_PREFIX',
        Str::slug(env('APP_NAME', 'zulors'), '_').'_horizon:'
    ),

    /*
    |--------------------------------------------------------------------------
    | Horizon Route Middleware
    |--------------------------------------------------------------------------
    |
    | These middleware will get attached onto each Horizon route, giving you
    | the chance to add your own middleware to this list or change any of
    | the existing middleware. Or, you can simply stick with this list.
    |
    */

    'middleware' => ['web'],

    /*
    |--------------------------------------------------------------------------
    | Queue Wait Time Thresholds
    |--------------------------------------------------------------------------
    |
    | This option allows you to configure when the LongWaitDetected event
    | will be fired. Every connection / queue combination may have its
    | own, unique threshold (in seconds) before this event is fired.
    |
    */

    'waits' => [
        'redis:default' => 60,
        'redis:'.env('MEDIA_VIDEO_HIGH_QUEUE', 'media-video-high') => 180,
        'redis:'.env('MEDIA_CAMPAIGN_CREATIVE_QUEUE', 'media-campaign-creative') => 60,
        'redis:'.env('MEDIA_VIDEO_QUEUE', env('MEDIA_VIDEO_NORMAL_QUEUE', 'media-video-normal')) => 300,
        'redis:media-video' => 300,
        'redis:media-video-normal' => 300,
        'redis:'.env('MEDIA_AUDIO_QUEUE', 'media-audio') => 180,
        'redis:'.env('MEDIA_IMAGE_QUEUE', 'media-image') => 120,
        'redis:'.env('MEDIA_CLEANUP_QUEUE', 'media-cleanup') => 600,
    ],

    /*
    |--------------------------------------------------------------------------
    | Job Trimming Times
    |--------------------------------------------------------------------------
    |
    | Here you can configure for how long (in minutes) you desire Horizon to
    | persist the recent and failed jobs. Typically, recent jobs are kept
    | for one hour while all failed jobs are stored for an entire week.
    |
    */

    'trim' => [
        'recent' => 60,
        'pending' => 60,
        'completed' => 60,
        'recent_failed' => 10080,
        'failed' => 10080,
        'monitored' => 10080,
    ],

    /*
    |--------------------------------------------------------------------------
    | Silenced Jobs
    |--------------------------------------------------------------------------
    |
    | Silencing a job will instruct Horizon to not place the job in the list
    | of completed jobs within the Horizon dashboard. This setting may be
    | used to fully remove any noisy jobs from the completed jobs list.
    |
    */

    'silenced' => [
        // App\Jobs\ExampleJob::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Metrics
    |--------------------------------------------------------------------------
    |
    | Here you can configure how many snapshots should be kept to display in
    | the metrics graph. This will get used in combination with Horizon's
    | `horizon:snapshot` schedule to define how long to retain metrics.
    |
    */

    'metrics' => [
        'trim_snapshots' => [
            'job' => 24,
            'queue' => 24,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Fast Termination
    |--------------------------------------------------------------------------
    |
    | When this option is enabled, Horizon's "terminate" command will not
    | wait on all of the workers to terminate unless the --wait option
    | is provided. Fast termination can shorten deployment delay by
    | allowing a new instance of Horizon to start while the last
    | instance will continue to terminate each of its workers.
    |
    */

    'fast_termination' => false,

    /*
    |--------------------------------------------------------------------------
    | Memory Limit (MB)
    |--------------------------------------------------------------------------
    |
    | This value describes the maximum amount of memory the Horizon master
    | supervisor may consume before it is terminated and restarted. For
    | configuring these limits on your workers, see the next section.
    |
    */

    'memory_limit' => 64,

    /*
    |--------------------------------------------------------------------------
    | Queue Worker Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may define the queue worker settings used by your application
    | in all environments. These supervisors and settings handle all your
    | queued jobs and will be provisioned by Horizon during deployment.
    |
    */

    'defaults' => [
        'supervisor-default' => [
            'connection' => 'redis',
            'queue' => ['default'],
            'balance' => 'simple',
            'maxProcesses' => (int) env('QUEUE_DEFAULT_MAX_PROCESSES', 6),
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 128,
            'tries' => 1,
            'timeout' => 60,
            'nice' => 0,
        ],
        'supervisor-high' => [
            'connection' => 'redis',
            'queue' => ['high'],
            // Interactive journal/call notifications should not wait through
            // the default three-second idle poll interval.
            'sleep' => 1,
            'balance' => 'simple',
            'maxProcesses' => (int) env('QUEUE_HIGH_MAX_PROCESSES', 3),
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 128,
            'tries' => 1,
            'timeout' => 60,
            'nice' => 0,
        ],
        'supervisor-low' => [
            'connection' => 'redis',
            'queue' => ['low'],
            'balance' => 'simple',
            'maxProcesses' => (int) env('QUEUE_LOW_MAX_PROCESSES', 2),
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 128,
            'tries' => 1,
            'timeout' => 60,
            'nice' => 0,
        ],
        'supervisor-media-video' => [
            'connection' => 'redis',
            'queue' => array_values(array_unique([env('MEDIA_VIDEO_QUEUE', env('MEDIA_VIDEO_NORMAL_QUEUE', 'media-video-normal')), 'media-video', 'media-video-normal'])),
            'balance' => 'simple',
            'maxProcesses' => (int) env('MEDIA_VIDEO_MAX_PROCESSES', 1),
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => (int) env('MEDIA_VIDEO_MEMORY', 768),
            'tries' => 1,
            'timeout' => (int) env('MEDIA_VIDEO_TIMEOUT', 3600),
            'nice' => 5,
        ],
        'supervisor-media-video-high' => [
            'connection' => 'redis',
            'queue' => [env('MEDIA_VIDEO_HIGH_QUEUE', 'media-video-high')],
            'balance' => 'simple',
            'maxProcesses' => (int) env('MEDIA_VIDEO_HIGH_MAX_PROCESSES', 1),
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => (int) env('MEDIA_VIDEO_HIGH_MEMORY', env('MEDIA_VIDEO_MEMORY', 768)),
            'tries' => 1,
            'timeout' => (int) env('MEDIA_VIDEO_HIGH_TIMEOUT', env('MEDIA_VIDEO_TIMEOUT', 3600)),
            'nice' => 3,
        ],
        'supervisor-chat-media' => [
            'connection' => 'redis-chat', 'queue' => ['chat-media'], 'balance' => 'simple',
            'maxProcesses' => 1, 'maxTime' => 0, 'maxJobs' => 100, 'memory' => 512,
            'tries' => 3, 'timeout' => 1260, 'nice' => 3,
        ],
        'supervisor-campaign-creative' => [
            'connection' => 'redis',
            'queue' => [env('MEDIA_CAMPAIGN_CREATIVE_QUEUE', 'media-campaign-creative')],
            'balance' => 'simple',
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 768,
            'tries' => 3,
            'timeout' => 1850,
            'nice' => 3,
        ],
        'supervisor-campaign-library' => [
            'connection' => 'redis',
            'queue' => [env('MEDIA_CAMPAIGN_LIBRARY_QUEUE', 'media-campaign-library')],
            'balance' => 'simple',
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 768,
            'tries' => 3,
            'timeout' => 1850,
            'nice' => 10,
        ],
        'supervisor-media-audio' => [
            'connection' => 'redis',
            'queue' => [env('MEDIA_AUDIO_QUEUE', 'media-audio')],
            'balance' => 'simple',
            'maxProcesses' => (int) env('MEDIA_AUDIO_MAX_PROCESSES', 1),
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => (int) env('MEDIA_AUDIO_MEMORY', 256),
            'tries' => 1,
            'timeout' => (int) env('MEDIA_AUDIO_TIMEOUT', 1800),
            'nice' => 5,
        ],
        'supervisor-media-image' => [
            'connection' => 'redis',
            'queue' => [env('MEDIA_IMAGE_QUEUE', 'media-image')],
            'balance' => 'simple',
            'maxProcesses' => (int) env('MEDIA_IMAGE_MAX_PROCESSES', 1),
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => (int) env('MEDIA_IMAGE_MEMORY', 256),
            'tries' => 1,
            'timeout' => (int) env('MEDIA_IMAGE_TIMEOUT', 900),
            'nice' => 5,
        ],
        'supervisor-media-cleanup' => [
            'connection' => 'redis',
            'queue' => [env('MEDIA_CLEANUP_QUEUE', 'media-cleanup')],
            'balance' => 'simple',
            'maxProcesses' => (int) env('MEDIA_CLEANUP_MAX_PROCESSES', 1),
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => (int) env('MEDIA_CLEANUP_MEMORY', 128),
            'tries' => 1,
            'timeout' => (int) env('MEDIA_CLEANUP_TIMEOUT', 900),
            'nice' => 10,
        ],
    ],

    'environments' => [
        'media' => [
            'supervisor-chat-media' => [],
            'supervisor-campaign-creative' => [],
            'supervisor-campaign-library' => [],
            'supervisor-media-video' => [],
            'supervisor-media-video-high' => [],
            'supervisor-media-audio' => [],
            'supervisor-media-image' => [],
            'supervisor-media-cleanup' => [],
        ],
        'web' => [
            'supervisor-default' => [],
            'supervisor-high' => [],
            'supervisor-low' => [],
        ],
        'production' => [
            'supervisor-chat-media' => [],
            'supervisor-campaign-creative' => [],
            'supervisor-default' => [
                'maxProcesses' => (int) env('QUEUE_DEFAULT_MAX_PROCESSES', 6),
            ],
            'supervisor-high' => [
                'maxProcesses' => (int) env('QUEUE_HIGH_MAX_PROCESSES', 3),
            ],
            'supervisor-low' => [
                'maxProcesses' => (int) env('QUEUE_LOW_MAX_PROCESSES', 2),
            ],
            'supervisor-media-video' => [
                'maxProcesses' => (int) env('MEDIA_VIDEO_MAX_PROCESSES', 1),
            ],
            'supervisor-media-video-high' => [
                'maxProcesses' => (int) env('MEDIA_VIDEO_HIGH_MAX_PROCESSES', 1),
            ],
            'supervisor-media-audio' => [
                'maxProcesses' => (int) env('MEDIA_AUDIO_MAX_PROCESSES', 1),
            ],
            'supervisor-media-image' => [
                'maxProcesses' => (int) env('MEDIA_IMAGE_MAX_PROCESSES', 1),
            ],
            'supervisor-media-cleanup' => [
                'maxProcesses' => (int) env('MEDIA_CLEANUP_MAX_PROCESSES', 1),
            ],
        ],

        // The testing site runs with APP_ENV=staging. Give it an explicit
        // Horizon profile so its isolated Redis queues are actually consumed.
        'staging' => [
            'supervisor-chat-media' => [],
            'supervisor-campaign-creative' => [],
            'supervisor-campaign-library' => [],
            // Keep a worker for each interactive queue under one supervisor.
            'supervisor-high' => [
                'queue' => ['high', 'default', 'low'],
                'maxProcesses' => 3,
            ],
            // Simple balance otherwise starts a process for every video alias.
            'supervisor-media-video' => [
                'balance' => 'off',
                'maxProcesses' => 1,
            ],
            'supervisor-media-video-high' => [
                'maxProcesses' => 1,
            ],
            'supervisor-media-audio' => [
                'maxProcesses' => 1,
            ],
            'supervisor-media-image' => [
                'queue' => array_unique([env('MEDIA_IMAGE_QUEUE', 'media-image'), env('MEDIA_CLEANUP_QUEUE', 'media-cleanup')]),
                'balance' => 'off',
                'maxProcesses' => 1,
                'timeout' => max((int) env('MEDIA_IMAGE_TIMEOUT', 900), (int) env('MEDIA_CLEANUP_TIMEOUT', 900)),
                'memory' => max((int) env('MEDIA_IMAGE_MEMORY', 256), (int) env('MEDIA_CLEANUP_MEMORY', 128)),
            ],
        ],

        'local' => [
            'supervisor-chat-media' => [],
            'supervisor-campaign-creative' => [],
            'supervisor-campaign-library' => [],
            'supervisor-default' => [
                'maxProcesses' => 2,
            ],
            'supervisor-high' => [
                'maxProcesses' => 1,
            ],
            'supervisor-low' => [
                'maxProcesses' => 1,
            ],
            'supervisor-media-video' => [
                'maxProcesses' => 1,
            ],
            'supervisor-media-video-high' => [
                'maxProcesses' => 1,
            ],
            'supervisor-media-audio' => [
                'maxProcesses' => 1,
            ],
            'supervisor-media-image' => [
                'maxProcesses' => 1,
            ],
            'supervisor-media-cleanup' => [
                'maxProcesses' => 1,
            ],
        ],
    ],
];

if(env('MEDIA_VIDEO_SHARED_WORKER', false)) {
    $horizon['defaults']['supervisor-media-video']['queue'] = array_values(array_unique([
        env('MEDIA_VIDEO_HIGH_QUEUE', 'media-video-high'),
        ...$horizon['defaults']['supervisor-media-video']['queue'],
    ]));
    foreach($horizon['environments'] as &$environment) {
        unset($environment['supervisor-media-video-high']);
    }
    unset($environment);
}

// Horizon merges every default supervisor into every profile. Resolve each profile
// explicitly so media-only/web-only hosts do not start the other host's workers.
foreach($horizon['environments'] as &$environment) {
    foreach($environment as $name => &$options) {
        $options = array_replace($horizon['defaults'][$name], $options);
    }
    unset($options);
}
unset($environment);
$horizon['defaults'] = [];

return $horizon;
