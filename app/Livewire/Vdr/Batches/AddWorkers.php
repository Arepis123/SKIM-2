<?php

namespace App\Livewire\Vdr\Batches;

use App\Livewire\Concerns\OpensFromBatch;
use App\Livewire\Concerns\PicksVdrBiodata;
use App\Models\VdrBatch;
use App\Models\VdrLog;
use App\Models\VdrWorkorder;
use Illuminate\Support\Facades\DB;
use Livewire\Component;

/**
 * VDR > Batch > Add workers (/vdr/batches/{batch}/add-workers): more workers for a draft batch, from the candidates of
 * the batch's country, within the workorder's quota. Once the batch has left draft, it goes back to the batch page.
 */
class AddWorkers extends Component
{
    use OpensFromBatch;
    use PicksVdrBiodata;

    public VdrBatch $batch;

    public function mount(VdrBatch $batch): void
    {
        $this->rememberFullPage();
        $this->batch = $batch;

        if (! $batch->canChangeWorkers()) {
            $this->backToBatch();
        }
    }

    protected function pickingFor(): VdrWorkorder
    {
        return $this->batch->workorder;
    }

    protected function pickingCountry(): string
    {
        return $this->batch->country;
    }

    public function submit()
    {
        abort_unless($this->batch->canChangeWorkers(), 400);
        if ($this->dropUnavailable()) {
            return null;
        }
        $this->validate($this->biodataRules(), $this->biodataMessages());

        $picked = $this->pickedBiodata();
        DB::transaction(function () use ($picked) {
            $this->batch->addWorkers($picked);
            VdrLog::event($this->batch, 'Added '.$picked->count().' '.str('worker')->plural($picked->count()).': '.$picked->pluck('name')->join(', ').'.', auth()->user()->name);
        });

        $left = $this->batch->workorder->quotaLeft();

        return $this->backToBatch("Added {$picked->count()} ".str('worker')->plural($picked->count())." to batch {$this->batch->batch_no}. {$left} ".str('place')->plural($left).' left in the quota.');
    }

    public function render()
    {
        return view('livewire.vdr.batches.add-workers')
            ->layout($this->batchLayout())
            ->title('Add Workers · Batch '.$this->batch->batch_no);
    }
}
