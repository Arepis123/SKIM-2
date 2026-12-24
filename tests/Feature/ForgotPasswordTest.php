<?php

namespace Tests\Feature;

use App\Livewire\Auth\ForgotPassword;
use App\Livewire\Auth\SetPassword;
use App\Models\User;
use App\Notifications\SetPasswordLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/** "Forgot password?" on the sign-in page: the emailed link to set a new password, and how long it works. */
class ForgotPasswordTest extends TestCase
{
    use RefreshDatabase;

    private function linkSentTo(User $user): SetPasswordLink
    {
        $sent = null;
        Notification::assertSentTo($user, SetPasswordLink::class, function (SetPasswordLink $link) use (&$sent): bool {
            $sent = $link;

            return true;
        });

        return $sent;
    }

    private function setPassword(User $user, string $token, string $password): Testable
    {
        return Livewire::withQueryParams(['email' => $user->email])->test(SetPassword::class, ['token' => $token])
            ->set('password', $password)->set('password_confirmation', $password)->call('save');
    }

    public function test_a_user_who_forgot_is_emailed_a_link_for_an_hour_and_sets_a_new_password(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'aida@example.test', 'password' => 'password']);

        $this->get(route('login'))->assertSee(route('password.request'));
        $this->get(route('password.request'))->assertOk()->assertSee('Forgot Password');

        Livewire::test(ForgotPassword::class)->set('email', ' Aida@Example.test ')->call('send')
            ->assertHasNoErrors()->assertSee('Check your email');

        $link = $this->linkSentTo($user);
        $mail = $link->toMail($user);
        $this->assertFalse($link->isNew);
        $this->assertNull($link->sentBy);
        $this->assertSame('You asked for a link to set a new password for SKIM.', $mail->introLines[0]);
        $this->assertStringContainsString('for 1 hour', $mail->outroLines[0]);

        $this->setPassword($user, $link->token, 'kelapa123')->assertHasNoErrors()->assertRedirect(route('home'));
        $this->assertTrue(Auth::user()->is($user));
        Auth::logout();
        $this->assertTrue(Auth::attempt(['email' => $user->email, 'password' => 'kelapa123']));
    }

    public function test_the_link_lasts_an_hour_once_a_password_is_set_and_a_week_before(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'aida@example.test']);
        $invited = User::factory()->unverified()->create(['email' => 'nur@example.test']);

        Livewire::test(ForgotPassword::class)->set('email', $user->email)->call('send');
        Livewire::test(ForgotPassword::class)->set('email', $invited->email)->call('send');
        $this->assertStringContainsString('for 7 days', $this->linkSentTo($invited)->toMail($invited)->outroLines[0]);

        $this->travel(61)->minutes();

        $this->setPassword($user, $this->linkSentTo($user)->token, 'kelapa123')
            ->assertHasErrors('password')->assertSee('This link has expired or has already been used.');
        $this->setPassword($invited, $this->linkSentTo($invited)->token, 'kelapa123')->assertHasNoErrors();
        $this->assertFalse($invited->fresh()->isInvited());
    }

    public function test_unknown_and_deactivated_emails_get_the_same_answer_and_no_link(): void
    {
        Notification::fake();
        User::factory()->create(['email' => 'aida@example.test', 'deactivated_at' => now()]);

        foreach (['aida@example.test', 'nobody@example.test'] as $email) {
            Livewire::test(ForgotPassword::class)->set('email', $email)->call('send')
                ->assertHasNoErrors()->assertSee('Check your email');
        }

        Notification::assertNothingSent();
    }

    public function test_one_email_is_sent_at_most_three_links_in_15_minutes(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'aida@example.test']);

        foreach (range(1, ForgotPassword::LINKS_PER_15_MINUTES) as $ignored) {
            Livewire::test(ForgotPassword::class)->set('email', $user->email)->call('send')->assertHasNoErrors();
        }

        Livewire::test(ForgotPassword::class)->set('email', $user->email)->call('send')
            ->assertHasErrors('email')->assertSee('Too many links asked for.');
        Notification::assertSentToTimes($user, SetPasswordLink::class, ForgotPassword::LINKS_PER_15_MINUTES);

        $this->travel(16)->minutes();
        Livewire::test(ForgotPassword::class)->set('email', $user->email)->call('send')->assertHasNoErrors();
    }
}
