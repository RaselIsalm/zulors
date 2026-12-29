<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class VirtualCardProfile extends Model
{
    protected $guarded = [];
    protected $casts = ['submission' => 'encrypted:array'];
    protected $hidden = ['submission'];
}
