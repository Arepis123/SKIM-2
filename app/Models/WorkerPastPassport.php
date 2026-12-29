<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A passport the worker had before: its no., place of issue and expiry, kept when a new passport no. replaced it
 * (Worker::booted), with when, by whom, how (Edit Worker, an upload, a renewal…) and why, if staff said. Shown on the Biodata tab.
 */
class WorkerPastPassport extends Model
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
