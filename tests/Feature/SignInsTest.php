<?php

namespace Tests\Feature;

use App\Livewire\Auth\Login;
use App\Livewire\Users\Form;
use App\Livewire\Users\Index;
use App\Models\SignIn;
use App\Models\User;
use App\Notifications\SetPasswordLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class SignInsTest extends TestCase
{
    use RefreshDatabase;

    private function superAdmin(): User
    {
        return User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
    }

    private function signIn(string $email, string $password = 'password'): void
    {
        Livewire::test(Login::class)->set('email', $email)->set('password', $password)->call('login');
    }

    /** The "Remember me" cookie for $user, as SKIM sets it. */
    private function rememberCookie(User $user): array
    {
        return [Auth::guard()->getRecallerName(), $user->id.'|'.$user->getRememberToken().'|'.$user->getAuthPassword()];
    }

    public function test_each_sign_in_and_wrong_password_is_recorded_and_shown_on_the_users_page(): void
    {
        $this->freezeSecond();
        $user = User::factory()->create(['name' => 'Aida Kamaruddin']);

        $this->signIn($user->email, 'wrong');
        $this->signIn('nobody@example.test', 'wrong');
        $this->signIn($user->email);

        $this->assertSame(['wrong_password', 'password'], $user->signIns()->orderBy('id')->pluck('outcome')->all());
        $this->assertTrue($user->fresh()->last_signed_in_at->equalTo(now()));
        $this->assertSame(now()->getTimestamp(), session(User::SESSION_SIGNED_IN_AT));

        // A deactivated account is refused, and doesn't count as signed in
        Auth::logout();
        $user->update(['deactivated_at' => now()]);
        $this->travel(1)->day();
        $this->signIn($user->email);
        $this->assertSame('deactivated', $user->signIns()->latest('id')->value('outcome'));
        $this->assertTrue($user->fresh()->last_signed_in_at->equalTo(now()->subDay()));

        Livewire::actingAs($this->superAdmin())->test(Form::class, ['user' => $user])
            ->assertSee('1 wrong password in the last 30 days.')
            ->assertSeeInOrder(['Refused: deactivated', 'Signed in', 'Wrong password']);
    }

    public function test_wrong_passwords_lock_the_email_from_that_place_until_15_minutes_after_the_first(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $attempt = fn (string $email, string $password = 'wrong') => Livewire::test(Login::class)->set('email', $email)->set('password', $password)->call('login');

        // A right password clears the count
        foreach (range(1, 4) as $i) {
            $attempt($user->email)->assertHasErrors(['email' => __('auth.failed')]);
        }
        $attempt($user->email, 'password')->assertHasNoErrors();
        Auth::logout();

        foreach (range(1, 4) as $i) {
            $attempt(Str::upper($user->email))->assertHasErrors(['email' => __('auth.failed')]);
        }
        $attempt($user->email)->assertSee('Too many wrong passwords. Try again in 15 minutes');

        // Locked: even the right password isn't tried, and nothing more is recorded. Other emails sign in.
        $attempt($user->email, 'password')->assertSee('Too many wrong passwords');
        $this->assertGuest();
        $this->assertSame(['wrong_password', 'locked'], $user->signIns()->latest('id')->limit(2)->pluck('outcome')->reverse()->values()->all());
        $this->assertSame(1, $user->signIns()->where('outcome', 'locked')->count());
        $attempt($other->email, 'password')->assertHasNoErrors();
        Auth::logout();

        $this->travel(15)->minutes();
        $attempt($user->email, 'password')->assertHasNoErrors();
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_sign_in_by_remember_me_is_recorded_as_one(): void
    {
        $user = User::factory()->create(['remember_token' => 'kept-on-this-laptop']);

        $this->withCookie(...$this->rememberCookie($user))->get(route('home'))->assertOk();

        $this->assertSame(['remembered'], $user->signIns()->pluck('outcome')->all());
        $this->assertNotNull($user->fresh()->last_signed_in_at);
    }

    public function test_the_browser_is_named_from_its_user_agent(): void
    {
        $browser = fn (string $agent) => SignIn::factory()->make(['user_agent' => $agent])->browser();

        $this->assertSame('Chrome on Windows', $browser('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36'));
        $this->assertSame('Edge on Windows', $browser('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 Edg/131.0.0.0'));
        $this->assertSame('Safari on iOS', $browser('Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1'));
        $this->assertSame('Chrome on Android', $browser('Mozilla/5.0 (Linux; Android 14; SM-A546E) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36'));
        $this->assertSame('Unknown browser', $browser(''));
    }

    public function test_the_list_finds_accounts_not_signed_in_for_90_days(): void
    {
        $long = User::factory()->create(['name' => 'Faizal Rahim', 'last_signed_in_at' => now()->subDays(100)]);
        User::factory()->create(['name' => 'Lim Siew Peng', 'last_signed_in_at' => now()->subDays(10)]);
        User::factory()->create(['name' => 'Chong Mei Ling', 'last_signed_in_at' => null]);
        User::factory()->unverified()->create(['name' => 'Invited Officer']);
        User::factory()->create(['name' => 'Gone Officer', 'last_signed_in_at' => now()->subDays(200), 'deactivated_at' => now()]);
        $admin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN, 'last_signed_in_at' => now()]);
        $list = fn () => Livewire::actingAs($admin)->test(Index::class)->set('status', 'dormant')->get('users')->pluck('name')->all();

        // One with no sign-in recorded may have signed in before SKIM recorded them
        $this->assertSame(['Faizal Rahim'], $list());

        SignIn::factory()->for($long)->create(['attempted_at' => now()->subDays(100)]);
        $this->assertSame(['Chong Mei Ling', 'Faizal Rahim'], $list());

        Livewire::actingAs($admin)->test(Index::class)->assertSee('3 months ago')->assertSee('Never');
    }

    public function test_sign_out_everywhere_ends_their_sessions_and_remember_me(): void
    {
        $admin = $this->superAdmin();
        $user = User::factory()->create(['name' => 'Aida Kamaruddin', 'remember_token' => 'kept-on-this-laptop']);
        $session = [User::SESSION_SIGNED_IN_AT => now()->subHour()->getTimestamp()];
        $cookie = $this->rememberCookie($user);

        $this->actingAs($user)->withSession($session)->get(route('home'))->assertOk();

        Livewire::actingAs($admin)->test(Index::class)
            ->call('confirmSignOut', $admin->id)->assertForbidden();
        Livewire::actingAs($admin)->test(Index::class)
            ->call('confirmSignOut', $user->id)->assertSee('Sign Aida Kamaruddin out everywhere?')
            ->call('signOutEverywhere')->assertHasNoErrors();

        // Signed out on their next click, and told why
        $this->actingAs($user->fresh())->withSession($session)->get(route('home'))
            ->assertRedirect(route('login'))->assertSessionHas('status', 'A Super Admin signed you out of SKIM. Sign in again to carry on.');
        $this->assertGuest();

        // "Remember me" no longer signs them in
        Auth::forgetGuards();
        $this->withCookie(...$cookie)->get(route('home'))->assertRedirect(route('login'));

        // Signing in again works, and their password still does
        $this->travel(1)->second();
        $this->signIn($user->email);
        $this->get(route('home'))->assertOk();
    }

    public function test_sign_out_everywhere_can_make_them_set_a_new_password(): void
    {
        Notification::fake();
        $admin = $this->superAdmin();
        $user = User::factory()->create();

        Livewire::actingAs($admin)->test(Form::class, ['user' => $user])
            ->call('confirmSignOut', $user->id)->set('newPassword', true)->call('signOutEverywhere');

        $this->assertNotNull($user->fresh()->signed_out_everywhere_at);
        $this->assertFalse(Auth::validate(['email' => $user->email, 'password' => 'password']));
        Notification::assertSentTo($user, SetPasswordLink::class);
    }
}
