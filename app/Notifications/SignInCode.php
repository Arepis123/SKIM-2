<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The 6-digit code for two-step sign-in (Auth\Login): emailed when a user signs in on a browser SKIM doesn't know
 * yet. Sent straight away, not queued, so the sign-in page can say at once if it couldn't be.
 */
class SignInCode extends Notification
{
    /**
     * @param  string  $browser  where they are signing in: "Chrome on Windows"
     */
    public function __construct(public string $code, public int $minutes, public string $browser) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("Your SKIM sign-in code: {$this->code}")
            ->greeting("Hello {$notifiable->name},")
            ->line("Your code to sign in to SKIM on {$this->browser} is:")
            ->line("**{$this->code}**")
            ->line("It works for {$this->minutes} minutes.")
            ->line("If you aren't signing in to SKIM right now, someone may know your password: set a new one with \"Forgot password?\" on the sign-in page, and tell a Super Admin.");
    }
}
