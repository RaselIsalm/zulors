<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class VirtualCard extends Model
{
    public $incrementing = false;
    protected $keyType = 'string';
    protected $guarded = [];
    protected $hidden = ['billing', 'issuer_account', 'limit_request_id', 'limit_target_cents'];
    protected $casts = ['funded_limit_cents' => 'integer', 'wallet_auto_frozen' => 'boolean', 'wallet_spending_paused' => 'boolean', 'billing' => 'encrypted:array', 'freeze_requested' => 'boolean', 'program' => 'array', 'last_synced_at' => 'datetime', 'wallet_posting' => 'boolean'];

    public const MAX_OPEN_PER_USER = 1;
    public const TERMINAL = ['closed', 'failed', 'expired'];
    public const INTERVALS = ['DAILY', 'WEEKLY', 'MONTHLY', 'ALL_TIME'];
}
