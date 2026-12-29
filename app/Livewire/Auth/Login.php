<?php

namespace App\Livewire\Auth;

use App\Models\Setting;
use App\Models\SignIn;
use App\Models\TrustedBrowser;
use App\Models\User;
use App\Notifications\SignInCode;
use App\Support\SignedInAccounts;
use Illuminate\Auth\Events\Failed;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Validate;
use Livewire\Component;
use Throwable;

/**
 * The sign-in page. WRONG_PASSWORDS wrong passwords for one email from one place (IP address) within LOCKED_MINUTES
 * lock that email there until LOCKED_MINUTES after the first: guessing is slowed, and the owner can still sign in
 * elsewhere, or set a new password from "Forgot password?". A right password clears the count.
 *
 * With two-step sign-in on (Configuration > Two-step sign-in), a right password on a browser SKIM doesn't trust for
 * the user yet is followed by a 6-digit code, emailed to them (SignInCode) and good for CODE_MINUTES. "Trust this
 * browser" spares them the code there for TrustedBrowser::DAYS. WRONG_CODES wrong codes and they start again from
 * the password; WRONG_CODES_PER_HOUR across sign-ins and no more codes are sent for that account until the hour is up.
 *
 * Opened by someone signed in (accounts.add, in the header's menu), it signs in to a second account on the same browser,
 * the same way (SignedInAccounts): two at most.
 */
#[Layout('layouts.auth')]
#[Title('Sign In')]
class Login extends Component
{
    public const WRONG_PASSWORDS = 5;

    public const LOCKED_MINUTES = 15;

    public const CODE_MINUTES = 10;

    public const WRONG_CODES = 5;

    public const WRONG_CODES_PER_HOUR = 10;

    /** Codes that can be asked for again in one sign-in, at most one each RESEND_SECONDS. */
    public const RESENDS = 3;

    public const RESEND_SECONDS = 60;

    /** Set for App\Listeners\RecordSignIn: the sign-in was with an emailed code. */
    public const SESSION_WITH_CODE = 'sign_in.with_code';

    /** Where the session keeps a sign-in waiting for its code. */
    private const PENDING = 'sign_in.pending';

    #[Validate('required|email')]
    public string $email = '';

    #[Validate('required|string')]
    public string $password = '';

    public bool $remember = false;

    public string $code = '';

    public bool $trustBrowser = true;

    /** Said under the code once another is sent. */
    public ?string $notice = null;

    /** The account in use here, when this signs in to a second one. */
    #[Locked]
    public ?string $signedInAs = null;

    public function mount(): void
    {
        $this->signedInAs = Auth::user()?->name;

        // No room for a third: the menu doesn't offer it
        if ($this->signedInAs !== null && SignedInAccounts::other()) {
            $this->redirectRoute(Auth::user()->homeRoute());
        }
    }

    public function login(): void
    {
        $this->validate();

        $user = $this->checkPassword();

        // Deactivated in Super Admin > Users, or its access ended: told so, once the password is right.
        $this->refuseIfDeactivated($user);

        if (Auth::check() && ($problem = SignedInAccounts::problemAdding($user))) {
            throw ValidationException::withMessages(['email' => $problem]);
        }

        if (Setting::valueOf(Setting::TWO_STEP_SIGN_IN) && ! TrustedBrowser::trusts($user, request())) {
            $this->sendCode($user, $this->remember);

            return;
        }

        $this->signIn($user, $this->remember);
    }

    /** The code step: the code from the email, then signed in, and the browser trusted if ticked. */
    public function verify(): void
    {
        $pending = $this->pending;
        $user = $pending ? User::find($pending['user_id']) : null;

        if (! $user) {
            $this->expired();
        }

        $this->validate(['code' => 'required|digits:6'], ['code.*' => 'Enter the 6 digits from the email.']);

        if (! hash_equals($pending['code'], $this->hashOf($this->code))) {
            $this->wrongCode($user, $pending);
        }

        session()->forget(self::PENDING);
        $this->refuseIfDeactivated($user);

        if ($this->trustBrowser) {
            TrustedBrowser::trust($user, request());
        }

        session()->put(self::SESSION_WITH_CODE, true);
        $this->signIn($user, $pending['remember']);
    }

    /** Emails another code, which replaces the last: RESENDS times at most, RESEND_SECONDS apart. */
    public function resend(): void
    {
        $this->resetErrorBag();
        $pending = $this->pending;
        $user = $pending ? User::find($pending['user_id']) : null;

        if (! $user) {
            $this->expired();
        }

        if ($pending['resends'] >= self::RESENDS) {
            throw ValidationException::withMessages(['code' => 'No more codes for this sign-in. Use the latest email, or start again.']);
        }

        if (now()->getTimestamp() - $pending['sent_at'] < self::RESEND_SECONDS) {
            throw ValidationException::withMessages(['code' => 'A code was sent less than a minute ago. Give it a moment to arrive.']);
        }

        $this->sendCode($user, $pending['remember'], $pending['resends'] + 1, $pending['tries']);
        $this->notice = 'A new code is on its way. Earlier ones no longer work.';
    }

    /** Back to the password, for another account or another try. */
    public function startOver(): void
    {
        session()->forget(self::PENDING);
        $this->reset('code', 'notice');
        unset($this->pending);
    }

    /**
     * A sign-in waiting for its code, while the code still works.
     *
     * @return array{user_id: int, email: string, remember: bool, code: string, expires_at: int, sent_at: int, tries: int, resends: int}|null
     */
    #[Computed]
    public function pending(): ?array
    {
        $pending = session(self::PENDING);

        return is_array($pending) && $pending['expires_at'] > now()->getTimestamp() ? $pending : null;
    }

    /** The user whose email and password these are; a wrong password counts towards the lock. */
    private function checkPassword(): User
    {
        $key = 'login:'.Str::lower(trim($this->email)).'|'.request()->ip();

        if (RateLimiter::tooManyAttempts($key, self::WRONG_PASSWORDS)) {
            $this->lockedOut($key);
        }

        $credentials = ['email' => $this->email, 'password' => $this->password];
        $provider = Auth::getProvider();
        $user = $provider->retrieveByCredentials($credentials);

        if (! $user instanceof User || ! $provider->validateCredentials($user, $credentials)) {
            event(new Failed(Auth::getDefaultDriver(), $user, $credentials));
            RateLimiter::hit($key, self::LOCKED_MINUTES * 60);

            // Locked from this one on: recorded once, as what follows isn't tried
            if (RateLimiter::tooManyAttempts($key, self::WRONG_PASSWORDS)) {
                if ($user instanceof User) {
                    SignIn::record($user, 'locked');
                }

                $this->lockedOut($key);
            }

            throw ValidationException::withMessages(['email' => __('auth.failed')]);
        }

        RateLimiter::clear($key);

        if (config('hashing.rehash_on_login', true)) {
            $provider->rehashPasswordIfRequired($user, $credentials);
        }

        return $user;
    }

    private function refuseIfDeactivated(User $user): void
    {
        $user->endAccessIfDue();

        if (! $user->isDeactivated()) {
            return;
        }

        SignIn::record($user, 'deactivated');

        throw ValidationException::withMessages(['email' => $user->accessHasEnded()
            ? 'This account\'s access ended on '.$user->access_until->format('d M Y').'. Ask a Super Admin if you need it longer.'
            : 'This account is deactivated. Ask a Super Admin to reactivate it.']);
    }

    /** Emails a new code, kept (hashed) in the session with the sign-in waiting for it. */
    private function sendCode(User $user, bool $remember, int $resends = 0, int $tries = 0): void
    {
        $limit = 'sign-in-code:'.$user->id;

        if (RateLimiter::tooManyAttempts($limit, self::WRONG_CODES_PER_HOUR)) {
            $this->startOver();
            $minutes = max(1, (int) ceil(RateLimiter::availableIn($limit) / 60));

            throw ValidationException::withMessages(['email' => 'Too many wrong codes for this account. Try again in '.$minutes.' '.Str::plural('minute', $minutes).', or ask a Super Admin.']);
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        try {
            $user->notify(new SignInCode($code, self::CODE_MINUTES, (new SignIn(['user_agent' => request()->userAgent()]))->browser()));
        } catch (Throwable $e) {
            report($e);

            throw ValidationException::withMessages([$resends ? 'code' : 'email' => 'SKIM couldn\'t email your sign-in code. Try again in a few minutes, or ask a Super Admin.']);
        }

        session()->put(self::PENDING, [
            'user_id' => $user->id,
            'email' => $user->email,
            'remember' => $remember,
            'code' => $this->hashOf($code),
            'expires_at' => now()->addMinutes(self::CODE_MINUTES)->getTimestamp(),
            'sent_at' => now()->getTimestamp(),
            'tries' => $tries,
            'resends' => $resends,
        ]);

        $this->reset('password', 'code', 'notice');
        unset($this->pending);
    }

    /**
     * @param  array{tries: int}  $pending
     */
    private function wrongCode(User $user, array $pending): never
    {
        SignIn::record($user, 'wrong_code');
        RateLimiter::hit('sign-in-code:'.$user->id, 60 * 60);
        $this->reset('code');

        if (++$pending['tries'] >= self::WRONG_CODES) {
            $this->startOver();

            throw ValidationException::withMessages(['email' => 'Too many wrong codes. Sign in again for a new one.']);
        }

        session()->put(self::PENDING, $pending);

        throw ValidationException::withMessages(['code' => 'That code isn\'t right. Use the one in the latest email from SKIM.']);
    }

    private function expired(): never
    {
        $this->startOver();

        throw ValidationException::withMessages(['email' => 'Your code has expired. Sign in again for a new one.']);
    }

    private function signIn(User $user, bool $remember): void
    {
        if (Auth::check()) {
            SignedInAccounts::add($user, $remember);
        } else {
            Auth::login($user, $remember);
            session()->regenerate();
        }

        $this->redirectIntended(route($user->homeRoute()), navigate: true);
    }

    private function hashOf(string $code): string
    {
        return hash_hmac('sha256', $code, (string) config('app.key'));
    }

    private function lockedOut(string $key): never
    {
        $minutes = max(1, (int) ceil(RateLimiter::availableIn($key) / 60));

        throw ValidationException::withMessages([
            'email' => 'Too many wrong passwords. Try again in '.$minutes.' '.Str::plural('minute', $minutes).', or use "Forgot password?" to set a new one.',
        ]);
    }
}
