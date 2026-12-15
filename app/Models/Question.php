<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Question extends Model
{
    protected $guarded = [];

    protected $casts = ['proposal' => 'array', 'closed_at' => 'datetime'];
}
