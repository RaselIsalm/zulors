<?php

namespace App\Console\Commands;

use App\Models\VirtualCard;
use App\Services\Issuing\CardActivity;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class AuditDeclinedCards extends Command
{
    protected $signature = 'virtual-cards:audit-declines {--refresh : Fetch matching receipts from the issuer}';
    protected $description = 'Report unsupported billing declines without moving funds or reactivating cards';

    public function handle(CardActivity $activity): int
    {
        $errors = 0;
        $rows = DB::table('virtual_card_transactions')->where('status', 'DECLINED')
            ->where('issue', 'unsupported_billing')->where('debited_cents', 0)->where('credited_cents', 0)
            ->orderBy('id')->lazyById(100);
        foreach ($rows as $row) {
            if (DB::table('virtual_card_reservations')->where('reference', 'spend:'.$row->id)->where('held_cents', '>', 0)->exists()) {
                continue;
            }
            $card = VirtualCard::findOrFail($row->card_id);
            $this->line("Card {$card->id} · {$row->occurred_at} · {$card->status}");
            if (!$this->option('refresh')) {
                continue;
            }
            $id = $card->provider_mode === 'live' ? substr($row->id, 5) : $row->id;
            if (!$activity->refreshDeclinedReceipt($card, $id)) {
                $errors++;
            }
        }
        return $errors ? self::FAILURE : self::SUCCESS;
    }
}
