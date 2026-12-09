<?php

namespace App\Livewire;

use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;

#[Layout('layouts.app')]
#[Title('Profile')]
class Profile extends Component
{
    use WithFileUploads;

    /**
     * Users may only change their profile picture here. Name and email are
     * read-only and managed by administrators from the admin menu.
     */
    public $photo;

    /** Saves the picture as soon as one is chosen. */
    public function updatedPhoto(): void
    {
        $this->validate(['photo' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:2048']]);

        $user = auth()->user();
        $old = $user->avatar_path;

        $user->update(['avatar_path' => $this->photo->store('avatars', 'public')]);

        if ($old) {
            Storage::disk('public')->delete($old);
        }

        $this->reset('photo');
        $this->dispatch('profile-photo-updated');
    }

    public function removePhoto(): void
    {
        $user = auth()->user();

        if ($user->avatar_path) {
            Storage::disk('public')->delete($user->avatar_path);
            $user->update(['avatar_path' => null]);
        }
    }


    public function render()
    {
        return view('livewire.profile', ['user' => auth()->user()->fresh()]);
    }
}
