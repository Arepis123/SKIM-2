<?php

namespace App\Livewire\Renewals;

use App\Livewire\Concerns\ListsPermitRenewalWorkers;
use App\Models\PermitRenewal;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Full-width worker list of a PLKS renewal, opened in its own browser tab from the Workers tab (Actions > Open in new
 * tab), as a contractor's is: searched, sorted and exported, with no changes made here.
 */
#[Layout('layouts.plain')]
class Workers extends Component
{
    use ListsPermitRenewalWorkers;

    public PermitRenewal $renewal;

    public function render()
    {
        return view('livewire.renewals.workers')->title('Workers · '.$this->renewal->workorder_no);
    }
}
