<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * PLKS renewal tracking log: what happened to the application (an event, recorded by SKIM), a plain remark from staff,
 * or a note from staff to follow up (e.g. "Special pass from JIM, valid for a month"), marked done with the action taken.
 */
class PermitRenewalLog extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['logged_at' => 'datetime', 'completed_at' => 'date'];
    }

    public function renewal(): BelongsTo
    {
        return $this->belongsTo(PermitRenewal::class, 'permit_renewal_id');
    }

    /** Record an event on a renewal. */
    public static function event(PermitRenewal $renewal, string $remarks, string $by): self
    {
        return static::create([
            'permit_renewal_id' => $renewal->id,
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
