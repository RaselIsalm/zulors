<?php

namespace App\Services\Issuing;

use RuntimeException;

final class AirwallexUnavailable extends RuntimeException
{
    public function __construct(public readonly int $status = 0, public readonly bool $rejected = false, public readonly bool $loginFailed = false)
    {
        parent::__construct(__('virtual_cards.provider_unavailable'));
    }
}
