<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AdChargeReceipt extends Model
{
    protected $table = 'ad_charge_receipts';
    protected $guarded = [];
    public $timestamps = false;

    protected function casts(): array
    {
        return ['amount_cents' => 'integer', 'occurred_at' => 'datetime'];
    }
}
