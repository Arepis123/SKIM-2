<?php

namespace App\Livewire\Concerns;

use App\Models\OutsourceRenewal;
use App\Models\PermitRenewal;
use Flux\Flux;

/**
 * The tracking log on a renewal page (PLKS or outsource), as on VDR's: SKIM records what happens, and staff add plain remarks
 * or notes to follow up (e.g. a special pass from JIM, or telling the contractor the passports are ready), then mark each
 * note done with the action taken and when. See the vdr.partials.tracking-log view.
 */
trait KeepsRenewalLog
{
    public string $logRemarks = '';

    /** Off: a plain log entry. On: a note to follow up, open until someone marks it done. */
    public bool $logFollowUp = false;

    public ?int $completingLogId = null;

    public string $logAction = '';

    public string $logCompletedAt = '';

    abstract protected function logOwner(): PermitRenewal|OutsourceRenewal;

    public function startLog(): void
    {
        $this->logOwner()->ensureNotDone();
        $this->reset('logRemarks', 'logFollowUp');
        $this->resetValidation();
        Flux::modal('tracking-log-new')->show();
    }

    public function addLog(): void
    {
        $this->logOwner()->ensureNotDone();
        $this->validate(['logRemarks' => ['required', 'string', 'max:1000']], [], ['logRemarks' => 'remarks']);

        $this->logOwner()->logs()->create([
            'kind' => $this->logFollowUp ? 'note' : 'remark',
            'logged_at' => now(),
            'attend_by' => auth()->user()->name,
            'remarks' => trim($this->logRemarks),
        ]);

        Flux::modal('tracking-log-new')->close();
        Flux::toast(variant: 'success', text: 'Added to the tracking log.');
        $this->reset('logRemarks', 'logFollowUp');
    }

    public function startComplete(int $logId): void
    {
        $this->logOwner()->ensureNotDone();
        abort_unless($this->logOwner()->logs()->findOrFail($logId)->isOpen(), 400);

        $this->completingLogId = $logId;
        $this->logAction = '';
        $this->logCompletedAt = today()->toDateString();
        $this->resetValidation();
        Flux::modal('tracking-log-complete')->show();
    }

    /** Mark a note done: what was done about it, by whom (whoever marks it) and when. */
    public function completeLog(): void
    {
        $this->logOwner()->ensureNotDone();
        $log = $this->logOwner()->logs()->findOrFail($this->completingLogId);
        abort_unless($log->isOpen(), 400);

        $this->validate([
            'logAction' => ['required', 'string', 'max:500'],
            'logCompletedAt' => ['required', 'date', 'before_or_equal:today', 'after_or_equal:'.$log->logged_at->toDateString()],
        ], [
            'logCompletedAt.after_or_equal' => 'The completion date cannot be before the note was logged ('.$log->logged_at->format('d M Y').').',
        ], ['logAction' => 'action taken', 'logCompletedAt' => 'completion date']);

        $log->update(['action' => trim($this->logAction), 'action_by' => auth()->user()->name, 'completed_at' => $this->logCompletedAt]);

        Flux::modal('tracking-log-complete')->close();
        Flux::toast(variant: 'success', text: 'Marked done in the tracking log.');
        $this->reset('completingLogId', 'logAction', 'logCompletedAt');
    }
}
