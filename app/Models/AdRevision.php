<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AdRevision extends Model
{
    protected $guarded = [];

    public function ad()
    {
        return $this->belongsTo(Ad::class);
    }

    public function draft()
    {
        return $this->belongsTo(Ad::class, 'draft_ad_id');
    }
}
