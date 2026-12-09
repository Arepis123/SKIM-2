<?php

namespace App\Livewire\Contractors;

use App\Livewire\Concerns\ListsWorkers;
use App\Models\Contractor;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithPagination;

/** Full-width worker list, opened in its own browser tab from the Workers tab. */
#[Layout('layouts.plain')]
class Workers extends Component
{
    use ListsWorkers;
    use WithPagination;

    public Contractor $contractor;

    /** The large view has room for more rows. */
    protected function workersPerPage(): int
    {
        return 50;
    }

    public function render()
    {
        return view('livewire.contractors.workers')->title('Workers · '.$this->contractor->name);
    }
}
