<?php

namespace Tests\Feature;

use App\Http\Middleware\KeepNewestSession;
use App\Livewire\Auth\Login;
use App\Livewire\Profile;
use App\Models\ActivityLog;
use App\Models\Setting;
use App\Models\SignIn;
use App\Models\User;
use App\Notifications\SignInCode;
use App\Support\SignedInAccounts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

class AccountSwitchTest extends TestCase
{
    use RefreshDatabase;

    private User $aida;

    private User $lim;

    protected function setUp(): void
    {
        parent::setUp();

        $this->aida = User::factory()->create(['name' => 'Aida Kamaruddin']);
        $this->lim = User::factory()->create(['name' => 'Lim Siew Peng']);
    }

    /** On the sign-in page: the first account, or a second one while someone is signed in. */
    private function signIn(User $user, string $password = 'password'): Testable
    {
        return Livewire::test(Login::class)->set('email', $user->email)->set('password', $password)->call('login');
    }

    /** Who the session itself says is signed in, not who the last request left in memory. */
    private function assertInUse(User $user, ?User $other): void
    {
        Auth::forgetGuards();
        $this->get(route('home'))->assertOk();
        $this->assertAuthenticatedAs($user);
        $this->assertTrue($other ? $other->is(SignedInAccounts::other()) : SignedInAccounts::other() === null);
    }

    public function test_a_second_account_signs_in_with_its_own_password_and_the_two_are_switched_without_it(): void
    {
        $this->freezeSecond();
        $this->signIn($this->aida);
        $aidaSince = now()->getTimestamp();
        session(['saved_views' => ['contractors' => ['Expiring soon']]]);

        $this->get(route('home'))->assertSee('Sign in to another account')->assertDontSee('Sign out of both accounts')->assertDontSee('Demo accounts');
        $this->get(route('accounts.add'))->assertOk()->assertSee('You stay signed in as')->assertSee('Aida Kamaruddin');
        $this->signIn($this->lim, 'wrong')->assertHasErrors('email');
        $this->assertInUse($this->aida, null);

        $this->travel(1)->hour();
        $this->signIn($this->lim)->assertHasNoErrors()->assertRedirect(route('home'));
        $this->assertInUse($this->lim, $this->aida);
        // What the session keeps for one account isn't the other's
        $this->assertSame([now()->getTimestamp(), null], [session(User::SESSION_SIGNED_IN_AT), session('saved_views')]);
        $this->get(route('home'))->assertSee([route('accounts.switch', $this->aida), 'Sign out of Lim Siew Peng', 'Sign out of both accounts'])->assertDontSee('Sign in to another account');

        $this->travel(1)->hour();
        $this->post(route('accounts.switch', $this->aida))->assertRedirect(route('home'));
        $this->assertInUse($this->aida, $this->lim);
        $this->assertSame([$aidaSince, ['Expiring soon']], [session(User::SESSION_SIGNED_IN_AT), session('saved_views.contractors')]);

        // A switch is in the Activity Logs, put down to the account switched from, but is no new sign-in
        $this->assertSame([
            [$this->aida->id, "Signed in to Lim Siew Peng ({$this->lim->email}) as well, on the same browser"],
            [$this->lim->id, "Switched to Aida Kamaruddin ({$this->aida->email})"],
        ], ActivityLog::where('action', 'switched')->orderBy('id')->get()->map(fn (ActivityLog $log) => [$log->user_id, $log->description])->all());
        $this->assertSame([1, 1], [$this->aida->signIns()->where('outcome', 'password')->count(), $this->lim->signIns()->where('outcome', 'password')->count()]);
    }

    public function test_two_accounts_at_most(): void
    {
        $third = User::factory()->create(['name' => 'Chong Mei Ling']);
        $this->signIn($this->aida);
        $this->signIn($this->aida)->assertHasErrors(['email' => 'Aida Kamaruddin is signed in here already.']);
        $openBefore = Livewire::test(Login::class);
        $this->signIn($this->lim);
        $this->post(route('accounts.switch', $this->aida));

        // Not offered, nor from a sign-in page opened while there was room
        $this->get(route('accounts.add'))->assertRedirect(route('home'));
        $openBefore->set('email', $third->email)->set('password', 'password')->call('login')
            ->assertHasErrors(['email' => 'Two accounts are signed in here already. Sign out of one of them first.'])
            ->set('email', $this->lim->email)->set('password', 'password')->call('login')
            ->assertHasErrors(['email' => 'Lim Siew Peng is signed in here already.']);
        $this->post(route('accounts.switch', $third))->assertForbidden();
        $this->assertInUse($this->aida, $this->lim);
    }

    public function test_a_page_still_open_as_one_account_never_acts_as_the_other(): void
    {
        $this->signIn($this->aida);
        $this->signIn($this->lim);
        $limsPage = Livewire::test(Profile::class);
        $limsPage->call('$refresh')->assertOk();

        // Switched in another tab: the page says it has expired, until it is loaded again or Lim is in use again
        $this->post(route('accounts.switch', $this->aida));
        $limsPage->call('$refresh')->assertStatus(419);
        // Its menu: "switch to Aida" is done already, and "Sign out of Lim" is still Lim's
        $this->post(route('accounts.switch', $this->aida))->assertRedirect(route('home'));
        $this->assertInUse($this->aida, $this->lim);
        $this->post(route('logout'), ['only' => $this->lim->id])->assertRedirect(route('home'));
        $this->assertInUse($this->aida, null);
    }

    public function test_what_another_tab_asked_for_before_a_switch_does_not_bring_the_old_session_back(): void
    {
        [$cookie, $remember] = [config('session.cookie'), Auth::guard()->getRecallerName()];
        Route::middleware('web')->get('/loading', fn () => 'Loaded');
        Route::middleware('web')->get('/loading-during-a-switch', function () use ($cookie) {
            KeepNewestSession::replace(Request::create('/', cookies: [$cookie => request()->cookie($cookie)]));
        });

        Auth::login($this->aida, remember: true);
        $signedIn = $this->withSession(['other_account' => ['id' => $this->lim->id, 'remember' => false, 'session' => [User::SESSION_SIGNED_IN_AT => now()->getTimestamp()]]])->get('/loading');
        $this->withCookies([$cookie => $old = $signedIn->getCookie($cookie)->getValue(), $remember => $signedIn->getCookie($remember)->getValue()]);
        // While nothing is switched, an open session lasts longer with every page
        $this->assertSame($old, $this->get('/loading')->getCookie($cookie)?->getValue());

        $switched = $this->post(route('accounts.switch', $this->lim))->assertRedirect(route('home'));
        $new = $switched->getCookie($cookie)->getValue();
        $this->assertNotSame($old, $new);

        // Another tab's request, sent before the browser had the new session: "Remember me" doesn't sign Aida in again
        Auth::forgetGuards();
        $this->flushSession();
        $signIns = SignIn::count();
        $this->get(route('home'))->assertRedirect(route('login'))->assertCookieMissing($cookie);
        $this->assertSame($signIns, SignIn::count());

        // The browser goes on with both accounts, and a page that was loading during the next switch keeps out of it too
        $this->flushSession();
        $this->withCookies([$cookie => $new, $remember => '']);
        $this->assertInUse($this->lim, $this->aida);
        $this->get('/loading-during-a-switch')->assertOk()->assertCookieMissing($cookie);
    }

    public function test_a_second_account_needs_its_emailed_code_with_two_step_sign_in(): void
    {
        Notification::fake();
        $this->signIn($this->aida);
        Setting::put(Setting::TWO_STEP_SIGN_IN, true);

        $page = $this->signIn($this->lim)->assertHasNoErrors()->assertSee('Check your email');
        $this->assertInUse($this->aida, null);

        $code = Notification::sent($this->lim, SignInCode::class)->sole()->code;
        $page->set('code', $code)->call('verify')->assertHasNoErrors();
        $this->assertInUse($this->lim, $this->aida);
        $this->assertSame('code', $this->lim->signIns()->latest('id')->value('outcome'));
    }

    public function test_signing_out_of_one_carries_on_as_the_other_and_signing_out_ends_both(): void
    {
        $this->signIn($this->aida);
        $this->signIn($this->lim);

        $this->post(route('logout'), ['only' => $this->lim->id])->assertRedirect(route('home'))
            ->assertSessionHas('toast', "You're now signed in as Aida Kamaruddin only.");
        $this->assertInUse($this->aida, null);

        $this->signIn($this->lim);
        $this->post(route('logout'))->assertRedirect(route('login'));
        Auth::forgetGuards();
        $this->get(route('home'))->assertRedirect(route('login'));
        $this->assertNull(SignedInAccounts::other());
    }

    public function test_the_account_not_in_use_is_dropped_once_deactivated_or_signed_out_everywhere(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);

        foreach ([fn () => $this->aida->signOutEverywhere($admin), fn () => $this->aida->update(['deactivated_at' => now()])] as $end) {
            $this->signIn($this->aida)->assertHasNoErrors();
            $this->signIn($this->lim);
            $end();

            $this->get(route('home'))->assertOk()->assertSee('Sign in to another account')->assertDontSee('Aida Kamaruddin');
            $this->post(route('accounts.switch', $this->aida))->assertForbidden();
            $this->assertInUse($this->lim, null);

            $this->post(route('logout'));
            $this->travel(1)->minute();
        }
    }

    public function test_remember_me_follows_the_account_in_use(): void
    {
        $cookie = Auth::guard()->getRecallerName();
        $this->signIn($this->aida);
        $this->signIn($this->lim);

        // Lim was remembered and Aida wasn't: Aida in use, the browser remembers no one; Lim again, it remembers Lim
        $this->withCookie($cookie, 'remembers Lim')->post(route('accounts.switch', $this->aida))->assertCookieExpired($cookie);
        $this->defaultCookies = [];
        $remembered = $this->post(route('accounts.switch', $this->lim))->getCookie($cookie)?->getValue();
        $this->assertStringStartsWith($this->lim->id.'|', (string) $remembered);
    }

    public function test_test_copies_list_the_demo_accounts_to_become_without_a_password_and_the_live_server_never_does(): void
    {
        $redzuan = User::factory()->create(['name' => 'Redzuan', 'email' => 'test@example.com']);
        $ceo = User::factory()->ceo()->create(['name' => 'Datuk Hamid', 'email' => 'ceo@example.com']);
        config(['prototype.demo_switcher' => true]);

        $this->actingAs($redzuan)->get(route('home'))->assertSeeInOrder(['Switch account', 'Demo accounts', 'Datuk Hamid · CEO']);
        $this->post(route('accounts.switch', $ceo))->assertRedirect(route($ceo->homeRoute()));
        $this->assertAuthenticatedAs($ceo);
        $this->post(route('accounts.switch', $this->aida))->assertForbidden(); // not a demo account

        // Not to anyone who isn't one of them
        $this->actingAs($this->aida)->get(route('home'))->assertDontSee('Demo accounts');
        $this->post(route('accounts.switch', $ceo))->assertForbidden();

        $this->app['env'] = 'production';
        $this->actingAs($redzuan)->get(route('home'))->assertOk()->assertDontSee('Demo accounts')->assertSee('Sign in to another account');
        $this->post(route('accounts.switch', $ceo), ['_token' => session()->token()])->assertForbidden();
        $this->assertAuthenticatedAs($redzuan);
    }

    public function test_guests_cannot_switch(): void
    {
        $this->post(route('accounts.switch', $this->lim))->assertRedirect(route('login'));
        $this->get(route('accounts.add'))->assertRedirect(route('login'));
        $this->assertGuest();
    }
}
