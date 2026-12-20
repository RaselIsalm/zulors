<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CreatorQualifiedView extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'view_date' => 'date',
        'qualified_at' => 'datetime',
    ];
}
