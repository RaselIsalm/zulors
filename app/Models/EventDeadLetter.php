<?php

namespace App\Models;

use App\Database\Configs\Table;
use Illuminate\Database\Eloquent\Model;

class EventDeadLetter extends Model
{
    public $table = Table::EVENT_DEAD_LETTERS;

    protected $guarded = [];

    protected $casts = [
        'payload' => 'array',
        'replayed_at' => 'datetime',
    ];

    public function ingest()
    {
        return $this->belongsTo(EventIngest::class, 'event_ingest_id');
    }
}
