<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * VDR tracking log: what happened to a workorder or one of its batches (an event, recorded by SKIM), a plain remark
 * from staff, or a note from staff to follow up (e.g. "2 worker cards not handed over yet"), marked done with the action taken.
 */
class VdrLog extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['logged_at' => 'datetime', 'completed_at' => 'date'];
    }

    public function workorder(): BelongsTo
    {
        return $this->belongsTo(VdrWorkorder::class, 'vdr_workorder_id');
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(VdrBatch::class, 'vdr_batch_id');
    }

    /** Record an event on a workorder or a batch. */
    public static function event(VdrWorkorder|VdrBatch $subject, string $remarks, string $by): self
    {
        return static::create([
            'vdr_workorder_id' => $subject instanceof VdrBatch ? $subject->vdr_workorder_id : $subject->id,
            'vdr_batch_id' => $subject instanceof VdrBatch ? $subject->id : null,
            'kind' => 'event',
            'logged_at' => now(),
            'attend_by' => $by,
            'remarks' => $remarks,
        ]);
    }

    /** A note to follow up (staff's plain remarks are kind "remark"). */
    public function isNote(): bool
    {
        return $this->kind === 'note';
    }

    /** A note still waiting for someone to act on it. */
    public function isOpen(): bool
    {
        return $this->isNote() && ! $this->completed_at;
    }
}
