<?php

namespace Tests\Feature;

use App\Livewire\Auth\Login;
use App\Livewire\Auth\SetPassword;
use App\Livewire\Configuration\TwoStepSignIn;
use App\Models\Setting;
use App\Models\TrustedBrowser;
use App\Models\User;
use App\Notifications\SignInCode;
use App\Notifications\TwoStepSignInCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/** Two-step sign-in: an emailed code after the password on a browser SKIM doesn't trust yet, once a Super Admin turns it on. */
class TwoStepSignInTest extends TestCase
{
    use RefreshDatabase;

    private function staff(array $attributes = []): User
    {
        return User::factory()->create(['role' => User::ROLE_STAFF, 'modules' => ['labour'], 'password' => 'password', ...$attributes]);
    }

    private function turnedOn(): void
    {
        Setting::put(Setting::TWO_STEP_SIGN_IN, true);
    }

    /** The sign-in page after the right password, from a browser with $cookies. */
    private function passwordStep(User $user, array $cookies = []): Testable
    {
        return Livewire::withCookies($cookies)->test(Login::class)->set('email', $user->email)->set('password', 'password')->call('login');
    }

    /** The code in the latest email to $user. */
    private function latestCode(User $user): string
    {
        $code = '';
        Notification::assertSentTo($user, SignInCode::class, function (SignInCode $email) use (&$code): bool {
            $code = $email->code;

            return true;
        });

        return $code;
    }

    private function wrongCode(string $code): string
    {
        return str_pad((string) (((int) $code + 1) % 1000000), 6, '0', STR_PAD_LEFT);
    }

    public function test_off_by_default_a_password_is_enough(): void
    {
        Notification::fake();
        $user = $this->staff();

        $this->passwordStep($user)->assertRedirect(route('home'));

        $this->assertAuthenticatedAs($user);
        Notification::assertNothingSent();
    }

    public function test_on_a_new_browser_the_emailed_code_signs_in_and_the_browser_is_trusted_from_then(): void
    {
        Notification::fake();
        $this->turnedOn();
        $user = $this->staff();

        $page = $this->passwordStep($user)->assertNoRedirect()->assertSee(['Check your email', $user->email]);
        $this->assertGuest();

        $page->set('code', $this->latestCode($user))->call('verify')->assertRedirect(route('home'));

        $this->assertAuthenticatedAs($user);
        $this->assertSame('code', $user->signIns()->latest('id')->value('outcome'));
        $token = Cookie::queued(TrustedBrowser::cookieName($user))->getValue();
        $this->assertSame(1, $user->trustedBrowsers()->count());

        // Back on the same browser: the password is enough
        Auth::logout();
        Notification::fake();
        $this->passwordStep($user, [TrustedBrowser::cookieName($user) => $token])->assertRedirect(route('home'));
        Notification::assertNothingSent();
    }

    public function test_an_untrusted_or_expired_browser_or_one_signed_out_everywhere_is_asked_for_a_code(): void
    {
        Notification::fake();
        $this->turnedOn();
        $user = $this->staff();

        $this->passwordStep($user)->set('trustBrowser', false)->set('code', $this->latestCode($user))->call('verify')->assertRedirect(route('home'));
        $this->assertSame(0, $user->trustedBrowsers()->count());

        TrustedBrowser::factory()->for($user)->withToken('old-token')->expired()->create();
        TrustedBrowser::factory()->for($user)->withToken('current-token')->create();
        Auth::logout();
        $this->passwordStep($user, [TrustedBrowser::cookieName($user) => 'old-token'])->assertNoRedirect()->assertSee('Check your email');

        $user->signOutEverywhere($this->staff());
        $this->passwordStep($user, [TrustedBrowser::cookieName($user) => 'current-token'])->assertNoRedirect()->assertSee('Check your email');
        $this->assertGuest();
    }

    public function test_wrong_codes_are_refused_and_recorded_and_too_many_start_over(): void
    {
        Notification::fake();
        $this->turnedOn();
        $user = $this->staff();
        $page = $this->passwordStep($user);
        $wrong = $this->wrongCode($this->latestCode($user));

        $page->set('code', $wrong)->call('verify')->assertHasErrors('code')->assertSee('That code isn\'t right.');
        foreach (range(2, Login::WRONG_CODES) as $try) {
            $page->set('code', $wrong)->call('verify');
        }

        $page->assertHasErrors('email')->assertSee('Too many wrong codes. Sign in again for a new one.')->assertDontSee('Check your email');
        $this->assertGuest();
        $this->assertSame(Login::WRONG_CODES, $user->signIns()->where('outcome', 'wrong_code')->count());

        // The right code no longer works once started over
        $page->set('code', $this->latestCode($user))->call('verify')->assertHasErrors('email')->assertSee('Your code has expired.');
        $this->assertGuest();
    }

    public function test_too_many_wrong_codes_in_an_hour_stop_codes_for_that_account(): void
    {
        Notification::fake();
        $this->turnedOn();
        $user = $this->staff();

        foreach (range(1, Login::WRONG_CODES_PER_HOUR / Login::WRONG_CODES) as $signIn) {
            $page = $this->passwordStep($user);
            $wrong = $this->wrongCode($this->latestCode($user));
            foreach (range(1, Login::WRONG_CODES) as $try) {
                $page->set('code', $wrong)->call('verify');
            }
        }

        Notification::fake();
        $this->passwordStep($user)->assertHasErrors('email')->assertSee('Too many wrong codes for this account.');
        Notification::assertNothingSent();

        $this->travel(61)->minutes();
        $this->passwordStep($user)->assertSee('Check your email');
    }

    public function test_a_code_expires_and_another_can_be_sent_after_a_minute_replacing_the_first(): void
    {
        Notification::fake();
        $this->turnedOn();
        $user = $this->staff();
        $page = $this->passwordStep($user);
        $first = $this->latestCode($user);

        $page->call('resend')->assertHasErrors('code')->assertSee('A code was sent less than a minute ago.');

        $this->travel(Login::RESEND_SECONDS)->seconds();
        $page->call('resend')->assertHasNoErrors()->assertSee('A new code is on its way.');
        $second = $this->latestCode($user);

        if ($first !== $second) {
            $page->set('code', $first)->call('verify')->assertHasErrors('code');
        }

        $this->travel(Login::CODE_MINUTES)->minutes();
        $page->set('code', $second)->call('verify')->assertHasErrors('email')->assertSee('Your code has expired.');
        $this->assertGuest();
    }

    public function test_a_code_that_cannot_be_emailed_keeps_them_on_the_password(): void
    {
        $this->turnedOn();
        $user = $this->staff();
        Notification::shouldReceive('send')->andThrow(new RuntimeException('Mail server down'));

        $this->passwordStep($user)->assertHasErrors('email')->assertSee('SKIM couldn\'t email your sign-in code.')->assertDontSee('Check your email');

        $this->assertGuest();
    }

    public function test_a_deactivated_account_is_refused_before_any_code(): void
    {
        Notification::fake();
        $this->turnedOn();
        $user = $this->staff(['deactivated_at' => now()]);

        $this->passwordStep($user)->assertHasErrors('email')->assertSee('This account is deactivated.');

        Notification::assertNothingSent();
        $this->assertSame('deactivated', $user->signIns()->value('outcome'));
    }

    public function test_setting_a_password_from_the_emailed_link_trusts_the_browser(): void
    {
        $user = $this->staff(['email_verified_at' => null]);
        $token = Password::broker($user->passwordBroker())->createToken($user);

        Livewire::withQueryParams(['email' => $user->email])->test(SetPassword::class, ['token' => $token])
            ->set('password', 'kelapa123')->set('password_confirmation', 'kelapa123')->call('save')->assertHasNoErrors();

        $this->assertSame(1, $user->trustedBrowsers()->count());
        $this->assertNotNull(Cookie::queued(TrustedBrowser::cookieName($user)));
    }

    public function test_it_goes_on_only_once_the_super_admin_is_emailed(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
        $this->actingAs(User::factory()->create(['role' => User::ROLE_MANAGEMENT]))->get(route('configuration', 'two-step'))->assertForbidden();
        $this->actingAs($admin)->get(route('configuration', 'two-step'))->assertOk()->assertSee(['Two-step sign-in', 'php artisan skim:two-step off']);

        Notification::shouldReceive('send')->once()->andThrow(new RuntimeException('Mail server down'));
        Livewire::actingAs($admin)->test(TwoStepSignIn::class)->set('enabled', true)->assertSet('enabled', false);
        $this->assertFalse(Setting::valueOf(Setting::TWO_STEP_SIGN_IN));

        Notification::fake();
        Livewire::actingAs($admin)->test(TwoStepSignIn::class)->set('enabled', true)->assertSet('enabled', true);
        $this->assertTrue(Setting::valueOf(Setting::TWO_STEP_SIGN_IN));
        Notification::assertSentTo($admin, TwoStepSignInCheck::class);

        Livewire::actingAs($admin)->test(TwoStepSignIn::class)->set('enabled', false);
        $this->assertFalse(Setting::valueOf(Setting::TWO_STEP_SIGN_IN));
    }

    public function test_the_server_command_turns_it_on_and_off(): void
    {
        $this->artisan('skim:two-step', ['state' => 'on'])->assertSuccessful();
        $this->assertTrue(Setting::valueOf(Setting::TWO_STEP_SIGN_IN));

        $this->artisan('skim:two-step', ['state' => 'off'])->assertSuccessful();
        $this->assertFalse(Setting::valueOf(Setting::TWO_STEP_SIGN_IN));

        $this->artisan('skim:two-step', ['state' => 'maybe'])->assertFailed();
    }

    public function test_expired_trusted_browsers_are_pruned(): void
    {
        $current = TrustedBrowser::factory()->create();
        $expired = TrustedBrowser::factory()->expired()->create();

        $this->artisan('model:prune', ['--model' => [TrustedBrowser::class]])->assertSuccessful();

        $this->assertModelExists($current);
        $this->assertModelMissing($expired);
    }
}
