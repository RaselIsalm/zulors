<?php

namespace App\Console\Commands;

use App\Services\Issuing\Airwallex;
use App\Settings\VirtualCardSettings;
use Illuminate\Console\Command;

final class CardReadiness extends Command
{
    protected $signature = 'virtual-cards:readiness';
    protected $description = 'Verify the active issuer funding policy before accepting new orders';

    public function handle(Airwallex $api, VirtualCardSettings $settings): int
    {
        $mode = $settings->airwallex_mode;
        if (!$settings->configured($mode)) {
            $this->warn('Issuer credentials missing');
            return self::FAILURE;
        }
        $state = $api->checkReadiness($mode);
        $this->line($mode.' '.$state);

        return $state === 'ready' ? self::SUCCESS : self::FAILURE;
    }
}
