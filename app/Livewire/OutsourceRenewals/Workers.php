<?php

namespace App\Livewire\OutsourceRenewals;

use App\Livewire\Concerns\ListsOutsourceRenewalWorkers;
use App\Models\OutsourceRenewal;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Full-width worker list of an outsource renewal, opened in its own browser tab from the Workers tab (Actions > Open
 * in new tab), as a contractor's is: searched, sorted and exported, with no changes made here.
 */
#[Layout('layouts.plain')]
class Workers extends Component
{
    use ListsOutsourceRenewalWorkers;

    public OutsourceRenewal $renewal;

    public function render()
    {
        return view('livewire.outsource-renewals.workers')->title('Workers · '.$this->renewal->workorder_no);
    }
}
