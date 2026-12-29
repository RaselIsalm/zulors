<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BinanceDeposit extends Model
{
    protected $guarded = [];
    protected $casts = ['quote_expires_at' => 'datetime', 'submitted_at' => 'datetime', 'reviewed_at' => 'datetime'];

    public function payment() { return $this->belongsTo(Payment::class); }

    public function getDisplayStateAttribute(): string
    {
        return $this->state === 'awaiting_payment' && $this->quote_expires_at->isPast() ? 'quote_expired' : $this->state;
    }
}
