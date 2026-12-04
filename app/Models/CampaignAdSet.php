<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CampaignAdSet extends Model
{
    protected $guarded = [];

    protected $casts = [
        'placements' => 'array', 'starts_at' => 'datetime', 'ends_at' => 'datetime',
        'is_default' => 'boolean', 'enabled' => 'boolean',
    ];

    public function variants()
    {
        return $this->hasMany(CampaignCreativeVariant::class, 'campaign_ad_set_id');
    }
}
