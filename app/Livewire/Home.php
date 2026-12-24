<?php

namespace App\Livewire;

use App\Support\Menu;
use App\Support\MenuAlerts;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Landing page for Staff and Super Admin; Management with the sidebar land on the Dashboard (User::homeRoute), and have
 * Home too. With the box menu (Settings > Menu), Home is the menu: a box per module, and a group's pages once opened.
 */
#[Layout('layouts.app')]
#[Title('Home')]
class Home extends Component
{
    /** Quick links to the main modules (placeholders until their pages exist); each user sees the modules they open. */
    public array $modules = [
        ['module' => 'contractor', 'icon' => 'building', 'label' => 'Contractor', 'description' => 'Register and manage contractors.', 'route' => 'contractors.index'],
        ['module' => 'labour', 'icon' => 'users', 'label' => 'Labour', 'description' => 'Labour records and placements.'],
        ['module' => 'local-transfer', 'icon' => 'handshake', 'label' => 'Local Transfer', 'description' => 'Transfer workers between contractors.', 'route' => 'local-transfers.index'],
        ['module' => 'vdr', 'icon' => 'id-card-lanyard', 'label' => 'VDR', 'description' => 'Visa with reference applications.'],
        ['module' => 'g1g3', 'icon' => 'id-card', 'label' => 'G1G3', 'description' => 'G1G3 worker applications.'],
        ['module' => 'renewal', 'icon' => 'repeat-2', 'label' => 'Renewal', 'description' => 'Permit and pass renewals.'],
    ];

    /** Box menu: the group opened (Contractor, Labour), by its key in App\Support\Menu. */
    #[Url(except: '')]
    public string $group = '';

    public function mount(): void
    {
        if (session()->has('toast')) {
            Flux::toast(variant: 'success', text: session('toast'));
        }
    }

    public function render(): View
    {
        $user = auth()->user();

        $boxes = $user->usesBoxMenu() ? Menu::boxes($user, $this->group) : null;

        $opened = isset($boxes['group']);

        return view('livewire.home', [
            'boxes' => $boxes,
            'quickLinks' => array_filter($this->modules, fn (array $module): bool => $user->canOpen($module['module'])),
            // Live counts: badges on a group's boxes (Contractor, Labour); on the top-level boxes, one line under the greeting,
            // and the CEO's Approval requests box
            'alerts' => $opened ? MenuAlerts::for($user) : ($boxes ? MenuAlerts::topLevel($user) : []),
            'summary' => $boxes && ! $opened ? MenuAlerts::summary($user) : [],
        ]);
    }
}
