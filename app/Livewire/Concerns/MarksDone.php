<?php

namespace App\Livewire\Concerns;

use App\Models\LocalTransfer;
use App\Models\OutsourceRenewal;
use App\Models\PermitRenewal;
use App\Models\VdrBatch;
use Flux\Flux;

/**
 * "Mark as done" on an application's page once its process has ended, and a Super Admin's "Undo done"
 * (CanBeMarkedDone). The page shows the x-done-callout and x-done-modals components.
 */
trait MarksDone
{
    /** Optional remark when marking it done, e.g. "Done handover at counter". */
    public string $doneRemark = '';

    /** Why a Super Admin undoes it. */
    public string $undoDoneReason = '';

    /** The application on this page. */
    abstract protected function doneRecord(): VdrBatch|PermitRenewal|LocalTransfer|OutsourceRenewal;

    public function startMarkDone(): void
    {
        abort_unless($this->doneRecord()->canMarkDone(auth()->user()), 403);

        $this->reset('doneRemark');
        $this->resetValidation();
        Flux::modal('mark-done')->show();
    }

    public function markDone(): void
    {
        $this->validate(['doneRemark' => ['nullable', 'string', 'max:255']], [], ['doneRemark' => 'remark']);

        $record = $this->doneRecord();
        $record->markDone(auth()->user(), $this->doneRemark);

        $this->reset('doneRemark');
        Flux::modal('mark-done')->close();
        Flux::toast(variant: 'success', text: "{$record->doneName()} marked as done. It is now locked for audit.");
    }

    public function startUndoDone(): void
    {
        abort_unless($this->doneRecord()->canUndoDone(auth()->user()), 403);

        $this->reset('undoDoneReason');
        $this->resetValidation();
        Flux::modal('undo-done')->show();
    }

    public function undoDone(): void
    {
        $this->validate(['undoDoneReason' => ['required', 'string', 'max:255']], [], ['undoDoneReason' => 'reason']);

        $record = $this->doneRecord();
        $record->undoDone(auth()->user(), $this->undoDoneReason);

        $this->reset('undoDoneReason');
        Flux::modal('undo-done')->close();
        Flux::toast(text: "{$record->doneName()} is no longer done, and can be changed again.");
    }
}
