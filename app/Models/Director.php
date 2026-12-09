<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Director extends Model
{
    protected $guarded = [];

    public function contractor(): BelongsTo
    {
        return $this->belongsTo(Contractor::class);
    }
}
