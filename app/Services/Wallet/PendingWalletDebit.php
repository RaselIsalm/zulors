<?php

namespace App\Services\Wallet;

final class PendingWalletDebit
{
    public function __construct(public readonly string $key) {}
}
