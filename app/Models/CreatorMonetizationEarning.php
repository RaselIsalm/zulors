<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CreatorMonetizationEarning extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'qualified_views' => 'integer',
        'amount_cents' => 'integer',
        'credited_at' => 'datetime',
    ];

    public function period()
    {
        return $this->belongsTo(CreatorMonetizationPeriod::class, 'period_id');
    }
}
