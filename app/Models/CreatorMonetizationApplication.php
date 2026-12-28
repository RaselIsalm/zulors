<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CreatorMonetizationApplication extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'applied_at' => 'datetime',
        'approved_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
