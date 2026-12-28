<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MarketplaceImageItem extends Model
{
    protected $guarded = [];
    protected $casts = ['asset' => 'array'];
}
