<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class VirtualCard extends Model
{
    public $incrementing = false;
    protected $keyType = 'string';
    protected $guarded = [];
    protected $casts = ['program' => 'array', 'last_synced_at' => 'datetime', 'wallet_posting' => 'boolean'];

    public const TERMINAL = ['closed', 'failed', 'expired'];
    public const INTERVALS = ['DAILY', 'WEEKLY', 'MONTHLY', 'ALL_TIME'];
}
