<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Carbon\CarbonImmutable;

class BinanceDeposit extends Model
{
    protected $guarded = [];
    protected $casts = ['quote_expires_at' => 'datetime', 'submitted_at' => 'datetime', 'reviewed_at' => 'datetime',
        'credit_after' => 'datetime', 'mail_checkout' => 'boolean'];

    public function payment() { return $this->belongsTo(Payment::class); }

    protected function binancePaidAt(): Attribute
    {
        return Attribute::get(fn ($value) => $value === null ? null : CarbonImmutable::createFromTimestampUTC((int) $value));
    }

    public function getDisplayStateAttribute(): string
    {
        return $this->state === 'awaiting_payment' && $this->quote_expires_at->isPast() ? 'quote_expired' : $this->state;
    }
}
