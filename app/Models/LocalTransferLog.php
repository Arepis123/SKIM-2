<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Local transfer tracking log, as VDR's: a plain remark from staff, a note from staff to follow up (e.g. "Release letter
 * from the sending contractor not received yet"), marked done with the action taken, or an event recorded by SKIM
 * (a document uploaded or deleted). The transfer's own steps join them on its page (LocalTransfer::trackingLog), unsaved.
 */
class LocalTransferLog extends Model
{
    protected $guarded = [];

    /** Shown with its time: false for a step kept by its date alone, such as the handover. */
    public bool $timed = true;

    protected function casts(): array
    {
        return ['logged_at' => 'datetime', 'completed_at' => 'date'];
    }

    public function transfer(): BelongsTo
    {
        return $this->belongsTo(LocalTransfer::class, 'local_transfer_id');
    }

    /** Record an event on a transfer. */
    public static function event(LocalTransfer $transfer, string $remarks, string $by): self
    {
        return static::create([
            'local_transfer_id' => $transfer->id,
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

    /** A note no one has marked done yet. */
    public function isOpen(): bool
    {
        return $this->isNote() && ! $this->completed_at;
    }
}
