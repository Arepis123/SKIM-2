<?php

namespace App\Livewire\Vdr\Batches;

use App\Livewire\Concerns\ListsVdrBatchWorkers;
use App\Models\VdrBatch;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * The workers of a VDR batch, full width in their own browser tab, opened from the Workers tab (Actions > Open in new
 * tab), as a contractor's are: searched, sorted and exported, with no changes made here.
 */
#[Layout('layouts.plain')]
class Workers extends Component
{
    use ListsVdrBatchWorkers;

    public VdrBatch $batch;

    public function render()
    {
        return view('livewire.vdr.batches.workers')->title('Workers · Batch '.$this->batch->batch_no);
    }
}
