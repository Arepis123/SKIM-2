<?php

namespace App\Livewire\Configuration;

use App\Livewire\Concerns\SuperAdminOnly;
use App\Models\Setting;
use App\Models\TrustedBrowser;
use App\Notifications\TwoStepSignInCheck;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Throwable;

/**
 * Configuration > Sign-in page > Two-step sign-in: whether staff signing in on a browser SKIM doesn't trust yet are
 * emailed a code to enter after their password (Auth\Login). It goes on only once an email to the Super Admin turning
 * it on reaches the mail server (TwoStepSignInCheck): with mail broken, no one could sign in on a new browser. If mail
 * breaks later, `php artisan skim:two-step off` on the server turns it off.
 */
class TwoStepSignIn extends Component
{
    use SuperAdminOnly;

    public bool $enabled = false;

    public function mount(): void
    {
        $this->enabled = (bool) Setting::valueOf(Setting::TWO_STEP_SIGN_IN);
    }

    public function updatedEnabled(): void
    {
        if ($this->enabled) {
            try {
                auth()->user()->notify(new TwoStepSignInCheck);
            } catch (Throwable $e) {
                report($e);
                $this->enabled = false;
                Flux::toast(variant: 'danger', text: "Couldn't email you, so two-step sign-in stays off: no one would get their codes. Check SKIM's mail settings, then try again.");

                return;
            }
        }

        Setting::put(Setting::TWO_STEP_SIGN_IN, $this->enabled);

        Flux::toast(variant: 'success', text: $this->enabled
            ? 'Two-step sign-in is on. We emailed you, to show the codes can be sent.'
            : 'Two-step sign-in is off: a password is enough to sign in.');
    }

    /** Browsers trusted now, everyone's. */
    #[Computed]
    public function trustedBrowsers(): int
    {
        return TrustedBrowser::where('expires_at', '>', now())->count();
    }

    public function render()
    {
        return view('livewire.configuration.two-step-sign-in');
    }
}
