<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Issuing\CompanyCards;
use Illuminate\Console\Command;

final class CardMembership extends Command
{
    protected $signature = 'virtual-cards:member {mode} {user} {decision}';
    protected $description = 'Record an issuer-approved company member or revoke membership';

    public function handle(CompanyCards $company): int
    {
        $mode = $this->argument('mode');
        $user = $this->argument('user');
        $decision = $this->argument('decision');
        if (!in_array($mode, ['test', 'live'], true) || !in_array($decision, ['approve', 'revoke'], true)
            || !ctype_digit($user) || !User::whereKey($user)->exists() || blank(config("issuing.$mode.account"))) {
            $this->error('Expected test|live, an existing numeric user ID, approve|revoke and a configured issuer account.');
            return self::FAILURE;
        }

        $company->setMembership($mode, (int) $user, $decision === 'approve');

        return self::SUCCESS;
    }
}
