<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AdLead extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'name' => 'encrypted',
            'email' => 'encrypted',
            'phone' => 'encrypted',
            'consented_at' => 'datetime',
        ];
    }

    public function ad()
    {
        return $this->belongsTo(Ad::class);
    }
}
