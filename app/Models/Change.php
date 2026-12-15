<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Change extends Model
{
    protected $guarded = [];

    protected $casts = ['changes' => 'array', 'item_ids' => 'array', 'undo_data' => 'array', 'undoable' => 'boolean', 'undone_at' => 'datetime'];
}
