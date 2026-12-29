<?php

namespace App\Livewire\Concerns;

use Livewire\Attributes\Locked;

/**
 * A page opened from a VDR batch's page: Add workers, or a stage's form (RecordStage). Opened from the batch page on
 * its own in a tab (FullPage, with ?full-page=1), it has no sidebar either and goes back there. Needs a public
 * VdrBatch $batch; call rememberFullPage() first thing in mount().
 */
trait OpensFromBatch
{
    #[Locked]
    public bool $fullPage = false;

    protected function rememberFullPage(): void
    {
        $this->fullPage = request()->boolean('full-page');
    }

    /** The batch page this one was opened from. */
    public function batchUrl(): string
    {
        return route($this->fullPage ? 'vdr.batches.full-page' : 'vdr.batches.show', $this->batch);
    }

    /** Back to the batch page, which shows $toast: as done, or as a warning ($variant). */
    protected function backToBatch(?string $toast = null, string $variant = 'success')
    {
        if ($toast !== null) {
            session()->flash('toast', $toast);
            session()->flash('toast_variant', $variant);
        }

        return $this->redirect($this->batchUrl(), navigate: true);
    }

    protected function batchLayout(): string
    {
        return $this->fullPage ? 'layouts.plain' : 'layouts.app';
    }
}
