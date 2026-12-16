<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent to the Super Admin turning two-step sign-in on (Configuration > Two-step sign-in): it only goes on once this
 * reaches the mail server, so no one is locked out waiting for codes SKIM can't send. Not queued, for that reason.
 */
class TwoStepSignInCheck extends Notification
{
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Two-step sign-in is on for SKIM')
            ->greeting("Hello {$notifiable->name},")
            ->line('You turned on two-step sign-in. This email shows SKIM can send the sign-in codes.')
            ->line('From now on, anyone signing in on a browser SKIM doesn\'t know yet is emailed a 6-digit code to enter after their password. A browser they tick "Trust this browser" on asks again after 30 days.');
    }
}
