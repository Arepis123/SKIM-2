<?php

namespace App\Livewire\Concerns;

use App\Models\VdrBatch;
use App\Models\VdrLog;
use App\Models\VdrWorkorder;
use Flux\Flux;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The tracking log on a VDR workorder or batch page: SKIM records what happens, and staff add plain remarks or notes
 * to follow up, then mark each note done with the action taken and when. See the vdr.partials.tracking-log view.
 */
trait KeepsVdrLog
{
    public string $logRemarks = '';

    /** Off: a plain log entry. On: a note to follow up, open until someone marks it done. */
    public bool $logFollowUp = false;

    public ?int $completingLogId = null;

    public string $logAction = '';

    public string $logCompletedAt = '';

    /** Whose log it is: the workorder's own, or a batch's. */
    abstract protected function logOwner(): VdrWorkorder|VdrBatch;

    public function startLog(): void
    {
        $this->refuseIfLogLocked();
        $this->reset('logRemarks', 'logFollowUp');
        $this->resetValidation();
        Flux::modal('tracking-log-new')->show();
    }

    public function addLog(): void
    {
        $this->refuseIfLogLocked();
        $this->validate(['logRemarks' => ['required', 'string', 'max:1000']], [], ['logRemarks' => 'remarks']);

        $owner = $this->logOwner();
        VdrLog::create([
            'vdr_workorder_id' => $owner instanceof VdrBatch ? $owner->vdr_workorder_id : $owner->id,
            'vdr_batch_id' => $owner instanceof VdrBatch ? $owner->id : null,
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
        $this->refuseIfLogLocked();
        abort_unless($this->ownLogs()->findOrFail($logId)->isOpen(), 400);

        $this->completingLogId = $logId;
        $this->logAction = '';
        $this->logCompletedAt = today()->toDateString();
        $this->resetValidation();
        Flux::modal('tracking-log-complete')->show();
    }

    /** Mark a note done: what was done about it, by whom (whoever marks it) and when. */
    public function completeLog(): void
    {
        $this->refuseIfLogLocked();
        $log = $this->ownLogs()->findOrFail($this->completingLogId);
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

    private function ownLogs(): HasMany
    {
        return $this->logOwner()->logs();
    }

    /** A batch marked as done is locked: no more notes (CanBeMarkedDone). */
    private function refuseIfLogLocked(): void
    {
        $owner = $this->logOwner();
        if ($owner instanceof VdrBatch) {
            $owner->ensureNotDone();
        }
    }
}
