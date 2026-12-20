<?php

namespace App\Console\Commands\Creator;

use App\Services\Creator\CreatorMonetizationService;
use Illuminate\Console\Command;

class SettleCreatorEarnings extends Command
{
    protected $signature = 'creator:settle-earnings';
    protected $description = 'Settle due creator earnings into ZulorsPay wallets.';

    public function handle(CreatorMonetizationService $service): int
    {
        $credited = $service->settlePreviousMonth();
        $this->info("Creator earnings settled for {$credited} wallets.");
        return self::SUCCESS;
    }
}
