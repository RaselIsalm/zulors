<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CreatorMonetizationPeriod extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'period_start' => 'date',
        'budget_cents' => 'integer',
        'qualified_views' => 'integer',
        'settled_at' => 'datetime',
    ];
}
