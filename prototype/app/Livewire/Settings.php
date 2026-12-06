<?php

namespace App\Livewire;

use App\Models\User;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Appearance and text size are device preferences handled in the browser
 * (localStorage). Email notifications are saved to the user's account.
 */
#[Layout('layouts.app')]
#[Title('Settings')]
class Settings extends Component
{
    public array $notifications = [];

    public function mount(): void
    {
        $this->notifications = auth()->user()->notificationPreferences();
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
