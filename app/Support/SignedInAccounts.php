<?php

namespace App\Support;

use App\Http\Middleware\KeepNewestSession;
use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;

/**
 * The accounts signed in on this browser: the one in use and at most one more (MAX), each with its own password, and
 * its own code with two-step sign-in (Auth\Login, on accounts.add). The header's menu switches between them without
 * asking for it again. The one not in use waits in the session, with what the session kept for it (its saved views, when
 * it signed in), and is dropped once deactivated or signed out everywhere, as it would be while in use.
 *
 * "Remember me" is the account in use's alone, as a browser keeps one such cookie: when the session ends, that account
 * comes back if it was ticked for it, never the other one, and the other signs in again.
 */
class SignedInAccounts
{
    public const MAX = 2;

    /** Set for App\Listeners\RecordSignIn: the account was signed in here already, so this is no new sign-in. */
    public const SESSION_SWITCHING = 'sign_in.switching';

    /** Where the session keeps the account not in use: its id, whether it is remembered, and its part of the session. */
    private const OTHER = 'other_account';

    /** What the session keeps for the browser, whichever account is in use. */
    private const SHARED = ['_token', '_flash', '_previous', 'url', 'sign_in', self::OTHER];

    /** The account signed in here but not in use, while it may still be used. */
    public static function other(): ?User
    {
        $account = session(self::OTHER);
        $user = $account ? User::find($account['id']) : null;
        $user?->endAccessIfDue();

        if (! $user || $user->isDeactivated() || $user->wasSignedOutSince((int) ($account['session'][User::SESSION_SIGNED_IN_AT] ?? 0))) {
            session()->forget(self::OTHER);

            return null;
        }

        return $user;
    }

    /** Why $user can't be signed in here beside the account in use, or null if they can. */
    public static function problemAdding(User $user): ?string
    {
        $other = self::other();

        return match (true) {
            $user->is(Auth::user()) || $user->is($other) => "{$user->name} is signed in here already.",
            $other !== null => 'Two accounts are signed in here already. Sign out of one of them first.',
            default => null,
        };
    }

    /** $user, whose password was just checked, is signed in here too and is the account in use. */
    public static function add(User $user, bool $remember): void
    {
        abort_if(self::problemAdding($user) !== null, 403);

        ActivityLog::recordAction('switched', "Signed in to {$user->name} ({$user->email}) as well, on the same browser", $user);
        KeepNewestSession::replace(request());
        self::putAside();
        self::signIn($user, $remember);
    }

    /** The other account is the one in use now. */
    public static function switch(): User
    {
        $user = self::other();
        abort_if($user === null, 403, 'This account is no longer signed in here.');
        $account = session(self::OTHER);

        ActivityLog::recordAction('switched', "Switched to {$user->name} ({$user->email})", $user);
        KeepNewestSession::replace(request());
        self::putAside();
        self::resume($user, $account);

        return $user;
    }

    /**
     * Signs out of one account here, by its id: the one in use, carrying on as the other, or the one not in use, from a
     * page still open as it.
     */
    public static function signOutOf(int $id): void
    {
        $user = self::other();

        if ($user?->id === $id) {
            session()->forget(self::OTHER);
        } elseif (Auth::id() === $id) {
            $account = session(self::OTHER);
            $user && KeepNewestSession::replace(request());
            self::signOut();
            $user && self::resume($user, $account);
        }
    }

    /** Signs out of every account here. */
    public static function signOut(): void
    {
        Auth::logout();
        session()->invalidate();
        session()->regenerateToken();
    }

    /**
     * On test copies only (config/prototype.php), never on the live server: the demo accounts the one in use can become
     * without a password, listed as in the config.
     *
     * @return Collection<int, User>
     */
    public static function demoAccounts(): Collection
    {
        $emails = config('prototype.demo_switcher') && ! app()->isProduction() ? config('prototype.demo_accounts', []) : [];

        return in_array(Auth::user()?->email, $emails, true)
            ? User::with('flowSteps')->whereIn('email', $emails)->whereKeyNot(Auth::id())->get()->sortBy(fn (User $user) => array_search($user->email, $emails, true))->values()
            : collect();
    }

    /** Becomes one of demoAccounts(), in place of the account in use. */
    public static function becomeDemo(User $user): void
    {
        abort_unless(self::demoAccounts()->contains($user), 403, 'Sign in to this account first.');

        ActivityLog::recordAction('switched', "Switched to {$user->name} ({$user->email})", $user);
        KeepNewestSession::replace(request());
        self::signIn($user, false);
    }

    /** The account in use waits in the session, with its part of it, and leaves the rest as for a new sign-in. */
    private static function putAside(): void
    {
        $own = Arr::except(session()->all(), [...self::SHARED, Auth::getName(), ...session('_flash.old', []), ...session('_flash.new', [])]);

        session()->forget([...array_keys($own), 'url']);
        session()->put(self::OTHER, ['id' => Auth::id(), 'remember' => request()->hasCookie(Auth::getRecallerName()), 'session' => $own]);
    }

    /** @param  array{id: int, remember: bool, session: array<string, mixed>}  $account  as putAside() kept it */
    private static function resume(User $user, array $account): void
    {
        session()->put(self::SESSION_SWITCHING, true);
        self::signIn($user, $account['remember']);
        session()->put($account['session']);
    }

    /** The session is $user's, with a new id and token. Pages still open as another account can't act as $user (KeepToAccount). */
    private static function signIn(User $user, bool $remember): void
    {
        Auth::login($user, $remember);
        session()->regenerate();

        if (! $remember) {
            Cookie::queue(Cookie::forget(Auth::getRecallerName()));
        }
    }
}
