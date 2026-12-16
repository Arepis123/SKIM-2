<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/**
 * The email with a link to set a password (Auth\SetPassword): for a new user (sent by a Super Admin in Super Admin >
 * Users), or for one who forgot theirs (sent by a Super Admin, or asked for with "Forgot password?"). The link works
 * once, for as long as the user's password broker allows (User::passwordBroker, config/auth.php).
 */
class SetPasswordLink extends Notification
{
    /**
     * @param  bool  $isNew  a new user (welcome to SKIM), or one whose password is being set again
     * @param  string|null  $sentBy  the Super Admin who sent it, or null when the user asked for it
     */
    public function __construct(public string $token, public bool $isNew, public ?string $sentBy = null) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        $url = route('password.set', ['token' => $this->token, 'email' => $notifiable->email]);
        $lasts = $this->lasts((int) config("auth.passwords.{$notifiable->passwordBroker()}.expire"));

        return (new MailMessage)
            ->subject($this->isNew ? 'Your SKIM account' : 'Set a new SKIM password')
            ->greeting("Hello {$notifiable->name},")
            ->line(match (true) {
                $this->isNew && $this->sentBy !== null => "{$this->sentBy} has added you to SKIM, CLAB's system. Choose a password to sign in.",
                $this->sentBy !== null => "{$this->sentBy} has sent you a link to set a new password for SKIM.",
                default => 'You asked for a link to set a new password for SKIM.',
            })
            ->action('Set your password', $url)
            ->line("The link works once, for {$lasts}. If you weren't expecting it, you can ignore this email".($this->isNew ? '.' : ': your password stays as it is.'));
    }

    /** How long the link works, in words: "7 days", "1 hour". */
    private function lasts(int $minutes): string
    {
        [$count, $unit] = match (true) {
            $minutes % (60 * 24) === 0 => [intdiv($minutes, 60 * 24), 'day'],
            $minutes % 60 === 0 => [intdiv($minutes, 60), 'hour'],
            default => [$minutes, 'minute'],
        };

        return $count.' '.Str::plural($unit, $count);
    }
}
