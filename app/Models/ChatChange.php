<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ChatChange extends Model
{
    protected $guarded = [];
    protected $casts = ['payload' => 'array', 'dispatched_at' => 'datetime'];
    public function chat() { return $this->belongsTo(Chat::class); }
}
