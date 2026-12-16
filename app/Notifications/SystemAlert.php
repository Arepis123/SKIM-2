<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Notifications\Notification;

/**
 * From SKIM itself: an alert about records that need attention (kind "alert"), or a message to users
 * such as planned downtime (kind "message"). $key stops the same alert going out twice.
 */
class SystemAlert extends Notification
{
    public function __construct(
        public string $key,
        public string $title,
        public string $text,
        public ?string $url = null,
        public ?string $action = null,
        public string $kind = 'alert',
        public string $color = 'amber',
    ) {}

    /**
     * Sends it to each of $users not yet sent an alert with its key.
     *
     * @param  iterable<User>  $users
     * @return int The alerts sent.
     */
    public function sendTo(iterable $users): int
    {
        $sent = 0;

        foreach ($users as $user) {
            if (! $user->notifications()->where('data->key', $this->key)->exists()) {
                $user->notify($this);
                $sent++;
            }
        }

        return $sent;
    }

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'kind' => $this->kind,
            'key' => $this->key,
            'icon' => $this->kind === 'message' ? 'megaphone' : 'triangle-exclamation-point',
            'color' => $this->kind === 'message' ? 'blue' : $this->color,
            'title' => $this->title,
            'text' => $this->text,
            'url' => $this->url,
            'action' => $this->action,
        ];
    }
}
