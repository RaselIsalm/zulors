<?php

namespace App\Models;

use App\Database\Configs\Table;
use Illuminate\Database\Eloquent\Model;

class PlatformEvent extends Model
{
    public $table = Table::PLATFORM_EVENTS;

    protected $guarded = [];

    protected $casts = [
        'occurred_at' => 'datetime',
        'client_event_time' => 'datetime',
        'metadata' => 'array',
    ];
}
