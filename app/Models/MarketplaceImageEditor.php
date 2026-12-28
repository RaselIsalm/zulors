<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MarketplaceImageEditor extends Model
{
    protected $guarded = [];
    protected $casts = ['baseline' => 'array'];

    public function items(): HasMany
    {
        return $this->hasMany(MarketplaceImageItem::class, 'editor_id');
    }
}
