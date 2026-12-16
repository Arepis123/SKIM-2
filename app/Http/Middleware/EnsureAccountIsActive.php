<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * A user deactivated in Super Admin > Users, or whose access has ended (deactivated here if the night's job hasn't yet),
 * is signed out on their next request, a "remember me" one too, and told why on the sign-in page. Signing in again is
 * refused (Auth\Login). So is a session that began before a Super Admin signed the user out everywhere; they may sign
 * in again.
 */
class EnsureAccountIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $request->user()?->endAccessIfDue();

        if ($request->user()?->isDeactivated()) {
            $ended = $request->user()->accessHasEnded();
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->with('status', $ended
                ? 'Your access to SKIM has ended. Ask a Super Admin if you need it longer.'
                : 'Your account has been deactivated. Ask a Super Admin to reactivate it.');
        }

        if ($request->user()?->wasSignedOutSince((int) $request->session()->get(User::SESSION_SIGNED_IN_AT, 0))) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->with('status', 'A Super Admin signed you out of SKIM. Sign in again to carry on.');
        }

        return $next($request);
    }
}
