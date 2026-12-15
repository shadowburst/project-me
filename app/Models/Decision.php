<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Decision extends Model
{
    protected $guarded = [];

    protected $casts = ['retired_at' => 'datetime'];
}
