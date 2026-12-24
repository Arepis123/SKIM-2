<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

/**
 * To the user who asked for an export, made in the queue (ExportList): the file is ready, with a link
 * to download it. "download" tells the bell to follow the link as a download, not as a page.
 */
class ExportReady extends Notification
{
    public function __construct(public string $title, public string $text, public string $url) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'kind' => 'message',
            'icon' => 'download',
            'color' => 'green',
            'title' => $this->title,
            'text' => $this->text,
            'url' => $this->url,
            'action' => 'Download',
            'download' => true,
        ];
    }
}
