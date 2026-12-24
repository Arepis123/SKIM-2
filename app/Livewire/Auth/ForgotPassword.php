<?php

namespace App\Livewire\Auth;

use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Throwable;

/**
 * "Forgot password?" on the sign-in page: emails the same link a Super Admin can send (SetPasswordLink), to set a new
 * password on Auth\SetPassword. The answer is the same whether or not the email has an account, so the page can't be
 * used to find out who has one; a deactivated account is sent nothing.
 */
#[Layout('layouts.auth')]
#[Title('Forgot Password')]
class ForgotPassword extends Component
{
    /** Links one email can be sent from one place, every 15 minutes. */
    public const LINKS_PER_15_MINUTES = 3;

    public string $email = '';

    #[Locked]
    public bool $sent = false;

    public function send(): void
    {
        $this->email = trim($this->email);
        $this->validate(['email' => 'required|email']);

        $email = Str::lower($this->email);
        $key = 'forgot-password:'.$email.'|'.request()->ip();

        if (RateLimiter::tooManyAttempts($key, self::LINKS_PER_15_MINUTES)) {
            $minutes = (int) ceil(RateLimiter::availableIn($key) / 60);

            throw ValidationException::withMessages(['email' => 'Too many links asked for. Try again in '.$minutes.' '.Str::plural('minute', $minutes).'.']);
        }

        RateLimiter::hit($key, 15 * 60);

        $user = User::where('email', $email)->first();
        $user?->endAccessIfDue();

        if ($user && ! $user->isDeactivated()) {
            try {
                $user->sendSetPasswordLink();
            } catch (Throwable $e) {
                report($e);

                throw ValidationException::withMessages(['email' => "The email couldn't be sent. Try again later, or ask a Super Admin."]);
            }
        }

        $this->sent = true;
    }

    public function render()
    {
        return view('livewire.auth.forgot-password');
    }
}
