<?php

namespace App\Livewire;

use App\Models\User;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Appearance and text size are device preferences handled in the browser
 * (localStorage). The menu layout and email notifications are saved to the user's account. Approvers also have Away
 * (Settings\Away): who stands in for them.
 */
#[Layout('layouts.app')]
#[Title('Settings')]
class Settings extends Component
{
    public array $notifications = [];

    public string $menuLayout = 'sidebar';

    public function mount(): void
    {
        $this->notifications = auth()->user()->notificationPreferences();
        $this->menuLayout = auth()->user()->menu_layout ?? 'sidebar';
    }

    /** Saves the menu layout, then reloads the page so the sidebar goes or comes back. */
    public function updatedMenuLayout(): void
    {
        $this->validate(['menuLayout' => ['required', Rule::in(array_keys(User::MENU_LAYOUTS))]]);

        auth()->user()->update(['menu_layout' => $this->menuLayout]);

        $this->redirectRoute('settings', navigate: true);
    }

    /** Saves each switch as soon as it changes. */
    public function updatedNotifications(): void
    {
        $allowed = array_keys(User::NOTIFICATION_DEFAULTS);

        $clean = collect($this->notifications)
            ->only($allowed)
            ->map(fn ($on) => (bool) $on)
            ->put('security', true) // always on
            ->all();

        auth()->user()->update(['notification_preferences' => $clean]);

        $this->notifications = auth()->user()->notificationPreferences();
        $this->dispatch('settings-saved');
    }
}
