<?php

namespace App\Models;

use App\Database\Configs\Table;
use Illuminate\Database\Eloquent\Model;

class FeatureRollout extends Model
{
    public $table = Table::FEATURE_ROLLOUTS;

    protected $guarded = [];

    protected $casts = [
        'enabled' => 'boolean',
        'rollout_percentage' => 'integer',
        'options' => 'array',
        'kill_switched_at' => 'datetime',
    ];
}
