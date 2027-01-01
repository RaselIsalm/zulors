<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class CardMembership extends Command
{
    protected $signature = 'virtual-cards:member {mode} {user} {decision}';
    protected $description = 'Record an issuer-approved company member or revoke membership';

    public function handle(): int
    {
        $mode = $this->argument('mode');
        $user = $this->argument('user');
        $decision = $this->argument('decision');
        if (!in_array($mode, ['test', 'live'], true) || !in_array($decision, ['approve', 'revoke'], true)
            || !ctype_digit($user) || !User::whereKey($user)->exists() || blank(config("issuing.$mode.account"))) {
            $this->error('Expected test|live, an existing numeric user ID, approve|revoke and a configured issuer account.');
            return self::FAILURE;
        }

        DB::table('virtual_card_memberships')->upsert([[
            'provider_mode' => $mode, 'issuer_account' => config("issuing.$mode.account"),
            'user_id' => $user, 'approved' => $decision === 'approve', 'created_at' => now(), 'updated_at' => now(),
        ]], ['provider_mode', 'issuer_account', 'user_id'], ['approved', 'updated_at']);

        if ($decision === 'revoke') {
            \App\Models\VirtualCard::where('user_id', $user)->where('provider_mode', $mode)
                ->where('issuer_account', config("issuing.$mode.account"))
                ->whereNotIn('status', \App\Models\VirtualCard::TERMINAL)
                ->eachById(function ($card) {
                    $card->update(['freeze_requested' => true]);
                    \App\Jobs\SyncVirtualCard::dispatch($card->id);
                });
        }

        return self::SUCCESS;
    }
}
