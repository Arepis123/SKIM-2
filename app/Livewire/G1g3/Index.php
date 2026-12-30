<?php

namespace App\Livewire\G1g3;

use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * G1G3: the module is not built yet, so its menu item opens the "page not found" screen (x-crt-404). The module's first
 * page takes this one's place.
 */
#[Layout('layouts.app')]
#[Title('G1G3')]
class Index extends Component
{
    public function render(): View
    {
        return view('livewire.g1g3.index');
    }
}
