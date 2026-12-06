<?php

namespace App\Notifications;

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
