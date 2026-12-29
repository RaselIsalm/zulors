<?php

namespace App\Console\Commands;

use App\Jobs\ProcessAirwallexReceipt;
use App\Jobs\SyncVirtualCard;
use App\Models\VirtualCard;
use App\Services\Issuing\AirwallexUnavailable;
use App\Services\Issuing\CardActivity;
use App\Settings\VirtualCardSettings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class ReconcileVirtualCards extends Command
{
    protected $signature = 'virtual-cards:reconcile';
    protected $description = 'Reconcile pending Airwallex issuing orders and Wallet settlements';

    public function handle(VirtualCardSettings $settings, CardActivity $activity): int
    {
        if (! $settings->configured()) {
            return self::SUCCESS;
        }
        VirtualCard::where('status', 'processing')->orderBy('last_synced_at')->limit(200)->pluck('id')
            ->each(fn ($id) => SyncVirtualCard::dispatch($id));
        VirtualCard::whereNotIn('status', [...VirtualCard::TERMINAL, 'processing'])
            ->where('last_synced_at', '<', now()->subHour())->orderBy('last_synced_at')->limit(100)->pluck('id')
            ->each(fn ($id) => SyncVirtualCard::dispatch($id));
        DB::table('virtual_card_receipts')->whereIn('kind', ['card', 'transaction'])->whereNull('processed_at')
            ->orderBy('updated_at')->limit(200)->pluck('id')->each(fn ($id) => ProcessAirwallexReceipt::dispatch($id));
        DB::table('virtual_card_receipts')->where('kind', 'nonce')->where('created_at', '<', now()->subDay())->delete();
        try {
            $activity->reconcileRecent();
        } catch (AirwallexUnavailable $error) {
            $this->warn($error->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
