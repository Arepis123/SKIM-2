<?php

namespace App\Notifications;

use App\Models\PermitRenewal;
use Illuminate\Notifications\Notification;

/**
 * To those who process PLKS renewals (kind "task"): one was returned for correction, or approved. Read once someone
 * processes it again.
 */
class PermitRenewalNotice extends Notification
{
    public function __construct(
        public PermitRenewal $renewal,
        public string $title,
        public string $text,
        public string $color = 'amber',
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'kind' => 'task',
            'permit_renewal_id' => $this->renewal->id,
            'icon' => 'repeat-2',
            'color' => $this->color,
            'title' => $this->title,
            'text' => $this->text,
            'url' => route('renewals.show', $this->renewal),
            'action' => 'Open renewal '.$this->renewal->workorder_no,
        ];
    }
}
