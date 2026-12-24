<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Whether a worker who is Runaway in SKIM is still with their contractor: asked when the contractor is told their
 * renewed workers' ePass is ready, in a PLKS or an outsource renewal (Concerns\AsksAboutRunaways), as in legacy, where
 * the PIC asked in the same email (the user, 23 Dec 2026). Still with them: the worker is Hired again. No longer with them: the contractor makes a
 * police report and pays CLAB the Cancel Permit fee for the worker's nationality, for CLAB to cancel the permit at JIM;
 * until staff set the worker to Cancel Permit, they are due in Labour > Change Status (Worker::scopeCancelPermitDue).
 */
class RunawayCheck extends Model
{
    public const ANSWERS = [
        'with_contractor' => ['label' => 'Still with them', 'color' => 'green'],
        'left_contractor' => ['label' => 'No longer with them', 'color' => 'red'],
    ];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['asked_on' => 'date', 'answered_on' => 'date'];
    }

    public function worker(): BelongsTo
    {
        return $this->belongsTo(Worker::class);
    }

    public function contractor(): BelongsTo
    {
        return $this->belongsTo(Contractor::class);
    }

    /** The PLKS renewal it was asked in, if any. */
    public function renewal(): BelongsTo
    {
        return $this->belongsTo(PermitRenewal::class, 'permit_renewal_id');
    }

    /** The outsource renewal it was asked in, if any. */
    public function outsourceRenewal(): BelongsTo
    {
        return $this->belongsTo(OutsourceRenewal::class);
    }

    public function isAnswered(): bool
    {
        return $this->answer !== null;
    }

    /** @return array{label: string, color: string} the answer, or that it is awaited */
    public function badge(): array
    {
        return self::ANSWERS[$this->answer] ?? ['label' => 'Awaiting answer', 'color' => 'amber'];
    }

    /** What came of it, for $worker as they are now: asked when, back to Hired, or the Cancel Permit due. */
    public function note(Worker $worker): string
    {
        return match ($this->answer) {
            'with_contractor' => 'Set back to Hired · '.$this->answered_on->format('d M Y'),
            'left_contractor' => ($worker->substatus === Worker::RUNAWAY_SUBSTATUS ? 'Cancel Permit due' : "Now {$worker->substatus}").' · '.$this->answered_on->format('d M Y'),
            default => 'Asked '.$this->asked_on->format('d M Y'),
        };
    }
}
