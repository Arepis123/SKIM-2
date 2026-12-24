<?php

namespace App\Livewire\Auth;

use App\Models\TrustedBrowser;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The page the emailed link opens (SetPasswordLink): a new user chooses their password, or one who forgot sets a new
 * one. The link works once, for as long as their password broker allows (User::passwordBroker: a week for a new user,
 * an hour after that). Setting it also confirms their email, and signs them in.
 */
#[Layout('layouts.auth')]
#[Title('Set Your Password')]
class SetPassword extends Component
{
    #[Locked]
    public string $token = '';

    #[Locked]
    public string $email = '';

    public string $password = '';

    public string $password_confirmation = '';

    public function mount(string $token): void
    {
        $this->token = $token;
        $this->email = (string) request()->query('email', '');
    }

    public function save(): void
    {
        $this->validate(
            ['password' => ['required', 'confirmed', PasswordRule::min(8)->letters()->numbers()]],
            ['password.confirmed' => 'The two passwords are not the same.'],
        );

        $user = User::where('email', $this->email)->first();
        $user?->endAccessIfDue();

        if ($user?->isDeactivated()) {
            throw ValidationException::withMessages(['password' => 'This account is deactivated. Ask a Super Admin to reactivate it.']);
        }

        $status = Password::broker($user?->passwordBroker() ?? 'invites')->reset(
            ['email' => $this->email, 'token' => $this->token, 'password' => $this->password, 'password_confirmation' => $this->password_confirmation],
            function (User $user, string $password): void {
                // Signed in first, so the Activity Logs put the new password down to them
                Auth::login($user);

                $user->forceFill([
                    'password' => $password,
                    'remember_token' => Str::random(60),
                    'email_verified_at' => $user->email_verified_at ?? now(),
                ])->save();

                // The link came by email, as a code would: no code on this browser for a while
                TrustedBrowser::trust($user, request());
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['password' => 'This link has expired or has already been used. Get a new one with "Forgot password?" on the sign-in page.']);
        }

        session()->regenerate();
        session()->flash('toast', 'Your password is set. Welcome to SKIM.');

        $this->redirect(route(Auth::user()->homeRoute()), navigate: true);
    }

    public function render()
    {
        return view('livewire.auth.set-password');
    }
}
