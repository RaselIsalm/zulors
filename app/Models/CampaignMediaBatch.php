<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

final class CampaignMediaBatch extends Model
{
    public const MAX_ITEMS = 1000;
    public const REGISTRATION_SIZE = 25;

    protected $guarded = [];

    public function uploads(): HasMany
    {
        return $this->hasMany(MediaPublication::class);
    }

    public function media(): MorphMany
    {
        return $this->morphMany(Media::class, 'mediaable');
    }
}
