<?php

namespace App\Livewire;

use App\Models\RecentView;
use App\Models\User;
use App\Support\Menu;
use App\Support\MenuAlerts;
use App\Support\WorkToDo;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Landing page for Staff and Super Admin; Management with the sidebar land on the Dashboard (User::homeRoute), and have
 * Home too. With the sidebar, Home is the user's work: what waits for them, what they sent for approval, what needs
 * attention in their modules, and what they opened last (the CEO: the requests to approve alone). With the box menu
 * (Settings > Menu), Home is the menu: a box per module, and a group's pages once opened.
 */
#[Layout('layouts.app')]
#[Title('Home')]
class Home extends Component
{
    /** How many are listed before View all. */
    public const WAITING_SHOWN = 8;

    public const SENT_SHOWN = 5;

    /** Box menu: the group opened (Contractor, Labour), by its key in App\Support\Menu. */
    #[Url(except: '')]
    public string $group = '';

    /** Waiting for you: every one, once View all is clicked. */
    #[Locked]
    public bool $allWaiting = false;

    public function mount(): void
    {
        if (session()->has('toast')) {
            Flux::toast(variant: 'success', text: session('toast'));
        }
    }

    public function toggleAllWaiting(): void
    {
        $this->allWaiting = ! $this->allWaiting;
    }

    public function render(): View
    {
        $user = auth()->user();

        return $user->usesBoxMenu() ? $this->boxes($user) : $this->work($user);
    }

    private function boxes(User $user): View
    {
        $boxes = Menu::boxes($user, $this->group);
        $opened = isset($boxes['group']);

        return view('livewire.home-boxes', [
            'greeting' => $this->greeting($user),
            'boxes' => $boxes,
            // Live counts: badges on a group's boxes (Contractor, Labour); on the top-level boxes, one line under the greeting,
            // and the CEO's Approval requests box
            'alerts' => $opened ? MenuAlerts::for($user) : MenuAlerts::topLevel($user),
            'summary' => $opened ? [] : MenuAlerts::summary($user),
        ]);
    }

    private function work(User $user): View
    {
        $ceo = $user->isCeo();

        return view('livewire.home', [
            'greeting' => $this->greeting($user),
            'waiting' => WorkToDo::waitingFor($user, $this->allWaiting ? null : self::WAITING_SHOWN),
            'sent' => $ceo ? ['total' => 0, 'items' => []] : WorkToDo::sentBy($user, self::SENT_SHOWN),
            'figures' => $ceo ? [] : MenuAlerts::figures($user),
            'recent' => $ceo ? collect() : RecentView::latestFor($user),
            'actions' => $ceo ? [] : Menu::actions($user),
        ]);
    }

    /** "Good morning, Aida". */
    private function greeting(User $user): string
    {
        $hour = now()->hour;

        return 'Good '.($hour < 12 ? 'morning' : ($hour < 18 ? 'afternoon' : 'evening')).', '.str($user->name)->before(' ');
    }
}
