<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Item extends Model
{
    protected $guarded = [];

    protected $attributes = ['links' => '[]', 'related_ids' => '[]', 'description' => '', 'status' => 'planned'];

    protected $casts = ['links' => 'array', 'related_ids' => 'array', 'archived_at' => 'datetime'];
}
