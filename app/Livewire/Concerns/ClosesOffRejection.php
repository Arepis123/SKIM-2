<?php

namespace App\Livewire\Concerns;

use App\Models\LocalTransfer;
use App\Models\OutsourceRenewal;
use App\Models\PermitRenewal;
use App\Models\VdrBatch;
use Flux\Flux;

/**
 * "What to undo", on the page of an application rejected in approval (Models\Concerns\ClosesOffRejection): whoever sent
 * it for approval ticks what to undo, and closes it off. The page shows the x-rejection-callout and x-close-off-modal
 * components.
 */
trait ClosesOffRejection
{
    /** @var list<string> what is ticked to undo (undoChoices keys): all there is, until some is unticked */
    public array $undo = [];

    /** The application on this page (MarksDone). */
    abstract protected function doneRecord(): VdrBatch|PermitRenewal|LocalTransfer|OutsourceRenewal;

    public function startCloseOff(): void
    {
        abort_unless($this->doneRecord()->canCloseOff(auth()->user()), 403);
        $this->undo = array_keys($this->doneRecord()->undoChoices());
        Flux::modal('close-off')->show();
    }

    /** Undoes what is ticked and closes it off, or says why it wasn't: someone else was first. */
    public function closeOffRejection(): void
    {
        $record = $this->doneRecord();
        $why = $record->closeOffRejection(auth()->user(), $this->undo);

        $this->reset('undo');
        Flux::modal('close-off')->close();
        $why === null
            ? Flux::toast(variant: 'success', text: "{$record->approvalName()} is closed off, and marked as done.")
            : Flux::toast(variant: 'warning', text: $why);
    }
}
