<?php

namespace App\Models;

use App\Database\Configs\Table;
use Illuminate\Database\Eloquent\Model;

class EventIngest extends Model
{
    public $table = Table::EVENT_INGESTS;

    protected $guarded = [];

    protected $casts = [
        'payload' => 'array',
        'next_attempt_at' => 'datetime',
        'processed_at' => 'datetime',
    ];

    public function deadLetters()
    {
        return $this->hasMany(EventDeadLetter::class, 'event_ingest_id');
    }
}
