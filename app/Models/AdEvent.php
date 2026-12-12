<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AdEvent extends Model
{
    protected $guarded = [];

    protected $casts = [
        'watch_time_seconds' => 'float',
        'completion_rate' => 'float',
        'charged_cents' => 'integer',
    ];

    public function ad()
    {
        return $this->belongsTo(Ad::class, 'ad_id');
    }

    public function delivery()
    {
        return $this->belongsTo(AdDelivery::class, 'delivery_id', 'delivery_id');
    }
}
