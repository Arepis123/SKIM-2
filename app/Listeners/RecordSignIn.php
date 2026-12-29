<?php

namespace App\Listeners;

use App\Livewire\Auth\Login as SignInPage;
use App\Models\SignIn;
use App\Models\User;
use App\Support\SignedInAccounts;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Auth;

/**
 * Every sign-in, typed (with an emailed code too, for two-step sign-in) or by "Remember me" (SignIn), and when the
 * user last signed in (Super Admin > Users). The session keeps when it began, so "Sign out everywhere" ends it
 * (EnsureAccountIsActive). The sign-in page refuses a deactivated user before this; one "remembered" is recorded as
 * refused here and signed out on that request (EnsureAccountIsActive). So is one whose access has ended, deactivated
 * here if the night's job hasn't yet.
 */
class RecordSignIn
{
    public function handle(Login $event): void
    {
        $user = $event->user;

        if (! $user instanceof User) {
            return;
        }

        // Back to an account signed in on this browser already (SignedInAccounts): no new sign-in
        if (session()->pull(SignedInAccounts::SESSION_SWITCHING, false)) {
            return;
        }

        $user->endAccessIfDue();

        if ($user->isDeactivated()) {
            SignIn::record($user, 'deactivated');

            return;
        }

        $guard = Auth::guard($event->guard);
        $remembered = method_exists($guard, 'viaRemember') && $guard->viaRemember();

        session()->put(User::SESSION_SIGNED_IN_AT, now()->getTimestamp());
        $user->forceFill(['last_signed_in_at' => now()])->saveQuietly();
        $withCode = session()->pull(SignInPage::SESSION_WITH_CODE, false);
        SignIn::record($user, match (true) {
            $remembered => 'remembered',
            $withCode => 'code',
            default => 'password',
        });
    }
}
