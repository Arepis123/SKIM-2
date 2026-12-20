<?php

namespace App\Notifications;

use App\Models\OutsourceRenewal;
use Illuminate\Notifications\Notification;

/**
 * To staff about an outsource renewal (kind "task"): a step of its approval chain is waiting for them, it was sent back
 * to Operation, or the CEO approved it. Read once the step is done by anyone.
 */
class OutsourceRenewalNotice extends Notification
{
    public function __construct(
        public OutsourceRenewal $renewal,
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
            'outsource_renewal_id' => $this->renewal->id,
            'icon' => 'repeat-2',
            'color' => $this->color,
            'title' => $this->title,
            'text' => $this->text,
            'url' => route('outsource-renewals.show', $this->renewal),
            'action' => 'Open renewal '.$this->renewal->workorder_no,
        ];
    }
}
