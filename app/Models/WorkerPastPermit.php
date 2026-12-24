<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A work permit (PLKS) the worker had before: its no. and expiry, kept when a renewal or a change replaced it
 * (Worker::booted), with when, by whom and how. Shown on the Biodata tab.
 */
class WorkerPastPermit extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['expires_at' => 'date', 'replaced_on' => 'date'];
    }

    public function worker(): BelongsTo
    {
        return $this->belongsTo(Worker::class);
    }
}
