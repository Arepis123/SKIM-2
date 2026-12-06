<?php

namespace App\Livewire;

use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/** Landing page for staff. Management are sent to the Dashboard instead. */
#[Layout('layouts.app')]
#[Title('Home')]
class Home extends Component
{
    /** Quick links to the main modules (placeholders until their pages exist). */
    public array $modules = [
        ['icon' => 'building', 'label' => 'Contractor', 'description' => 'Register and manage contractors.', 'route' => 'contractors.index'],
        ['icon' => 'users', 'label' => 'Labour', 'description' => 'Labour records and placements.'],
        ['icon' => 'arrow-left-right', 'label' => 'Local Transfer', 'description' => 'Transfer workers between contractors.'],
        ['icon' => 'id-card-lanyard', 'label' => 'VDR', 'description' => 'Visa with reference applications.'],
        ['icon' => 'id-card', 'label' => 'G1G3', 'description' => 'G1G3 worker applications.'],
        ['icon' => 'refresh-cw', 'label' => 'Renewal', 'description' => 'Permit and pass renewals.'],
    ];

    public function mount()
    {
        if (auth()->user()->isManagement()) {
            return $this->redirectRoute('dashboard', navigate: true);
        }
    }
}
