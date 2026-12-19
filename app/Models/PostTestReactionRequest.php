<?php

namespace App\Models;

use App\Enums\Post\AutoTestReactionStatus;
use Illuminate\Database\Eloquent\Model;

class PostTestReactionRequest extends Model
{
    protected $primaryKey = 'post_id';

    public $incrementing = false;

    protected $guarded = [];

    protected $hidden = ['attempt', 'requested_by'];

    protected $casts = [
        'status' => AutoTestReactionStatus::class,
        'target' => 'integer',
        'added' => 'integer',
        'total' => 'integer',
    ];
}
