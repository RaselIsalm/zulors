<?php

namespace App\Console\Commands;

use App\Jobs\ProcessAirwallexReceipt;
use App\Jobs\SyncVirtualCard;
use App\Models\VirtualCard;
use App\Services\Issuing\AirwallexUnavailable;
use App\Services\Issuing\CardActivity;
use App\Services\Issuing\CardBudgets;
use App\Settings\VirtualCardSettings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class ReconcileVirtualCards extends Command
{
    protected $signature = 'virtual-cards:reconcile';
    protected $description = 'Reconcile pending Airwallex issuing orders and Wallet settlements';

    public function handle(VirtualCardSettings $settings, CardActivity $activity, CardBudgets $budgets): int
    {
        DB::table('virtual_card_drafts')->where('expires_at', '<=', now())->delete();
        DB::table('virtual_card_audit')->where('created_at', '<', now()->subDays(30))->delete();
        $modes = array_filter(VirtualCardSettings::MODES, fn ($mode) => $settings->configured($mode));
        if (! $modes) {
            return self::SUCCESS;
        }
        VirtualCard::whereIn('provider_mode', $modes)->where('status', 'processing')->orderBy('last_synced_at')->limit(200)->pluck('id')
            ->each(fn ($id) => SyncVirtualCard::dispatch($id));
        VirtualCard::whereIn('provider_mode', $modes)->whereNotIn('status', [...VirtualCard::TERMINAL, 'processing'])
            ->where(fn ($q) => $q->where('last_synced_at', '<', now()->subHour())
                ->orWhere(fn ($funded) => $funded->whereNotNull('funded_limit_cents')
                    ->where('last_synced_at', '<', now()->subMinutes(9))))
            ->orderBy('last_synced_at')->limit(100)->pluck('id')
            ->each(fn ($id) => SyncVirtualCard::dispatch($id));
        DB::table('virtual_card_receipts')->whereIn('kind', ['card', 'transaction'])->whereNull('processed_at')
            ->orderBy('updated_at')->limit(200)->pluck('id')->each(fn ($id) => ProcessAirwallexReceipt::dispatch($id));
        DB::table('virtual_card_receipts')->where('kind', 'nonce')->where('created_at', '<', now()->subDay())->delete();
        $result = self::SUCCESS;
        foreach ($modes as $mode) {
            try {
                $activity->reconcileRecent($mode);
            } catch (AirwallexUnavailable $error) {
                $this->warn($mode.' · '.$error->getMessage());
                $result = self::FAILURE;
            }
        }

        VirtualCard::whereIn('provider_mode', $modes)->whereIn('status', ['closed', 'expired'])
            ->where('funded_limit_cents', '>', 0)->whereNull('budget_released_at')
            ->eachById(fn ($card) => $budgets->releaseClosed($card));
        DB::table('virtual_card_moves')->whereIn('phase', ['reduce', 'increase'])
            ->chunkById(50, function ($rows) use ($budgets) {
                foreach ($rows as $move) $budgets->resume($move->id);
            });
        return $result;
    }
}
