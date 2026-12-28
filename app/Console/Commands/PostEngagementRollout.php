<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PostEngagementRollout extends Command
{
    protected $signature = 'posts:engagement-rollout {stage : off, lifecycle, reliability, shadow, verified, or realtime}';
    protected $description = 'Advance the post engagement flags on the isolated staging site only.';

    public function handle(): int
    {
        if (! app()->environment('staging') || rtrim(config('app.url'), '/') !== 'https://testing.zulors.com') {
            $this->error('This command is restricted to testing.zulors.com in staging.');
            return self::FAILURE;
        }
        $stages = ['off', 'lifecycle', 'reliability', 'shadow', 'verified', 'realtime'];
        $stage = array_search($this->argument('stage'), $stages, true);
        if ($stage === false) { $this->error('Unknown rollout stage.'); return self::FAILURE; }
        if (! Schema::hasColumn('ads', 'engagement_initialized_at') || ! Schema::hasTable('post_view_receipts')) {
            $this->error('Run the additive engagement migrations first.'); return self::FAILURE;
        }
        if ($stage >= 1 && DB::table('ads')->whereNotNull('engagement_initialized_at')->whereNull('engagement_post_id')->where('status', 'published')->exists()) {
            $this->error('An active campaign has lost its initialized post. Pause and review it before rollout.'); return self::FAILURE;
        }
        if ($stage >= 4) $this->call('posts:engagement-cutover');
        $flags = [
            'POST_ENGAGEMENT_LIFECYCLE' => $stage >= 1,
            'POST_ENGAGEMENT_MUTATIONS' => $stage >= 2,
            'POST_ENGAGEMENT_RETIRE_AD_API' => $stage >= 2,
            'POST_ENGAGEMENT_VIEW_SHADOW' => $stage === 3,
            'POST_ENGAGEMENT_QUALIFIED_VIEWS' => $stage >= 4,
            'POST_ENGAGEMENT_INSIGHTS' => $stage >= 4,
            'POST_ENGAGEMENT_SYNC' => $stage >= 5,
        ];
        $path = realpath(app()->environmentFilePath());
        if (! $path || ! is_writable($path)) { $this->error('Staging environment file is not writable.'); return self::FAILURE; }
        $content = file_get_contents($path);
        foreach ($flags as $key => $enabled) {
            $line = $key.'='.($enabled ? 'true' : 'false');
            $pattern = '/^'.preg_quote($key, '/').'=.*$/m';
            $content = preg_match($pattern, $content) ? preg_replace($pattern, $line, $content) : rtrim($content).PHP_EOL.$line.PHP_EOL;
        }
        $temporary = tempnam(dirname($path), '.engagement-env-');
        try {
            chmod($temporary, fileperms($path) & 0777);
            if (file_put_contents($temporary, $content, LOCK_EX) === false || ! rename($temporary, $path)) throw new \RuntimeException('Cannot save rollout flags.');
        } finally { if (is_file($temporary)) unlink($temporary); }
        $this->call('config:cache');
        $this->call('horizon:terminate');
        $this->info('Staging post engagement stage: '.$stages[$stage].'. Restart staging Reverb from the current release.');
        return self::SUCCESS;
    }
}
