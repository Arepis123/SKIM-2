<?php

namespace App\Livewire;

use App\Support\Menu;
use App\Support\MenuAlerts;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Landing page for staff. Management are sent to the Dashboard instead.
 * With the box menu (Settings > Menu), Home is the menu: a box per module, and a group's pages once opened.
 */
#[Layout('layouts.app')]
#[Title('Home')]
class Home extends Component
{
    /** Quick links to the main modules (placeholders until their pages exist). */
    public array $modules = [
        ['icon' => 'building', 'label' => 'Contractor', 'description' => 'Register and manage contractors.', 'route' => 'contractors.index'],
        ['icon' => 'users', 'label' => 'Labour', 'description' => 'Labour records and placements.'],
        ['icon' => 'arrow-left-right', 'label' => 'Local Transfer', 'description' => 'Transfer workers between contractors.', 'route' => 'local-transfers.index'],
        ['icon' => 'id-card-lanyard', 'label' => 'VDR', 'description' => 'Visa with reference applications.'],
        ['icon' => 'id-card', 'label' => 'G1G3', 'description' => 'G1G3 worker applications.'],
        ['icon' => 'refresh-cw', 'label' => 'Renewal', 'description' => 'Permit and pass renewals.'],
    ];

    /** Box menu: the group opened (Contractor, Labour), by its key in App\Support\Menu. */
    #[Url(except: '')]
    public string $group = '';

    public function mount()
    {
        if (auth()->user()->isManagement()) {
            return $this->redirectRoute('dashboard', navigate: true);
        }
    }

    public function render(): View
    {
        $user = auth()->user();

        $boxes = $user->usesBoxMenu() ? Menu::boxes($user, $this->group) : null;

        $opened = isset($boxes['group']);

        return view('livewire.home', [
            'boxes' => $boxes,
            // Live counts: badges on a group's boxes (Contractor, Labour); on the top-level boxes, one line under the greeting
            'alerts' => $opened ? MenuAlerts::for($user) : [],
            'summary' => $boxes && ! $opened ? MenuAlerts::summary($user) : [],
        ]);
    }
}
