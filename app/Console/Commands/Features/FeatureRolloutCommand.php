<?php

namespace App\Console\Commands\Features;

use App\Services\Features\FeatureRolloutService;
use Illuminate\Console\Command;

class FeatureRolloutCommand extends Command
{
    protected $signature = 'features:rollout
        {key : Feature key, for example feed_ranking_v2}
        {--percentage=100 : Percentage of users to receive the feature}
        {--disable : Disable and kill-switch the feature}
        {--model= : Optional model version}';

    protected $description = 'Enable, disable, or canary a feature rollout.';

    public function handle(FeatureRolloutService $service): int
    {
        $key = trim((string) $this->argument('key'));

        if ($key === '') {
            $this->error('A feature key is required.');

            return self::FAILURE;
        }

        $disabled = (bool) $this->option('disable');
        $percentage = max(0, min(100, (int) $this->option('percentage')));
        $rollout = $service->update($key, ! $disabled, $disabled ? 0 : $percentage, null, $this->option('model'));

        $this->info(sprintf(
            '%s: %s (%d%%)%s',
            $rollout->feature_key,
            $rollout->enabled ? 'enabled' : 'killed',
            $rollout->rollout_percentage,
            $rollout->model_version ? ' ['.$rollout->model_version.']' : ''
        ));

        return self::SUCCESS;
    }
}
