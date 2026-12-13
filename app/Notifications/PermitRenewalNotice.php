<?php

namespace App\Notifications;

use App\Models\PermitRenewal;
use Illuminate\Notifications\Notification;

/**
 * To staff about a PLKS renewal (kind "task"): a step of its approval chain is waiting for them, it was sent
 * back to Operation, or the CEO approved it. Read once the step is done by anyone.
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
