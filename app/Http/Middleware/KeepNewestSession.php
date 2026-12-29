<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Switching accounts (App\Support\SignedInAccounts) gives the browser a new session. A page or a notification check
 * that another tab had asked for by then still carries the old one, and its answer would put the old session back, or,
 * with "Remember me", one signed in to the old account alone: either way the browser loses an account. So a session is
 * noted as replaced, and what still comes with it is answered without a session cookie and brings nobody back.
 *
 * Runs before the session starts, once the cookies are read (bootstrap/app.php).
 */
class KeepNewestSession
{
    /** Longer than any page takes to load. */
    private const MINUTES = 5;

    public function handle(Request $request, Closure $next): Response
    {
        if (self::isReplaced($request)) {
            $request->cookies->remove(Auth::guard()->getRecallerName());
        }

        $response = $next($request);

        if (self::isReplaced($request) && ! $request->attributes->has(self::class)) {
            $response->headers->removeCookie(config('session.cookie'), config('session.path'), config('session.domain'));
        }

        return $response;
    }

    /** $request is about to give its browser a new session: its own answer is the one that brings it. */
    public static function replace(Request $request): void
    {
        $request->attributes->set(self::class, true);

        if ($session = self::sent($request)) {
            Cache::put(self::key($session), true, now()->addMinutes(self::MINUTES));
        }
    }

    private static function isReplaced(Request $request): bool
    {
        $session = self::sent($request);

        return $session !== null && Cache::has(self::key($session));
    }

    /** The session the browser sent, whichever the request has now. */
    private static function sent(Request $request): ?string
    {
        return $request->cookies->get(config('session.cookie'));
    }

    private static function key(string $session): string
    {
        return 'replaced-session:'.hash('sha256', $session);
    }
}
