<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CampaignCreativeVariant extends Model
{
    protected $guarded = [];

    protected $casts = [
        'experiment_started_at' => 'datetime',
        'experiment_ended_at' => 'datetime',
    ];
}
