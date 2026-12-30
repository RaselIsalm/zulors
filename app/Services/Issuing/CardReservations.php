<?php

namespace App\Services\Issuing;

use App\Models\VirtualCard;
use App\Models\Wallet;
use Illuminate\Support\Facades\DB;
use LogicException;

final class CardReservations
{
    public function held(string $reference): int
    {
        return (int) DB::table('virtual_card_reservations')->where('reference', $reference)->value('held_cents');
    }

    // Called within the same transaction that locked the owning wallet.
    public function set(Wallet $wallet, VirtualCard $card, string $reference, int $cents): void
    {
        $record = DB::table('virtual_card_reservations')->where('reference', $reference)->first();
        if ($record && ($record->card_id !== $card->id || (int) $record->wallet_id !== (int) $wallet->id)) {
            throw new LogicException('Virtual card reservation belongs to another wallet.');
        }
        $previous = (int) ($record->held_cents ?? 0);
        $total = (int) $wallet->virtual_card_reserved_cents;
        if ($card->wallet_posting) {
            $total += $cents - $previous;
        }
        if ($total < 0 || $cents < 0) {
            throw new LogicException('Invalid virtual card reservation balance.');
        }
        if ($cents > 0) {
            DB::table('virtual_card_reservations')->updateOrInsert(['reference' => $reference], [
                'card_id' => $card->id,
                'wallet_id' => $wallet->id,
                'held_cents' => $cents,
                'period' => str_starts_with($reference, 'spend:') ? ($record->period ?? now('UTC')->format('Y-m')) : null,
            ]);
        } elseif ($previous > 0) {
            DB::table('virtual_card_reservations')->where('reference', $reference)->delete();
        }
        if ($total !== (int) $wallet->virtual_card_reserved_cents) {
            $wallet->virtual_card_reserved_cents = $total;
            $wallet->save();
        }
    }
}
