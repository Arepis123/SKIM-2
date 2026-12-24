<?php

namespace App\Livewire\LocalTransfers;

use App\Livewire\Concerns\ListsLocalTransferWorkers;
use App\Models\LocalTransfer;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Full-width worker list of a local transfer, opened in its own browser tab from the Workers tab (Actions > Open in
 * new tab), as a contractor's is: searched, sorted and exported, with no changes made here.
 */
#[Layout('layouts.plain')]
class Workers extends Component
{
    use ListsLocalTransferWorkers;

    public LocalTransfer $transfer;

    public function render()
    {
        return view('livewire.local-transfers.workers')->title('Workers · '.$this->transfer->reference_no);
    }
}
