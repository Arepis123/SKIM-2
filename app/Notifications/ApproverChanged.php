<?php

namespace App\Notifications;

use App\Models\ApprovalFlowStep;
use Illuminate\Notifications\Notification;

/**
 * To the old and the new approver of an approval step (Configuration > Approval Steps): who approves it from now on.
 * The new one hears of each request already waiting at it separately (ApprovalRequested).
 */
class ApproverChanged extends Notification
{
    /** @param  bool  $isNew  whether they are its new approver, rather than the one before */
    public function __construct(public ApprovalFlowStep $step, public bool $isNew, public string $changedBy, public int $waiting = 0) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $step = $this->step->loadMissing('flow', 'approver');
        $what = $step->flow->label().': '.$step->name;

        return [
            'kind' => 'alert',
            'icon' => 'user-check',
            'color' => 'sky',
            'title' => $this->isNew ? "You now approve {$what}" : "You no longer approve {$what}",
            'text' => $this->isNew
                ? "{$this->changedBy} named you its approver in Configuration > Approval Steps."
                    .($this->waiting ? ' '.$this->waiting.' '.str('request')->plural($this->waiting).' waiting at it now '.($this->waiting === 1 ? 'is' : 'are').' yours.' : '')
                : "{$this->changedBy} named ".($step->approver?->name ?? 'someone else').' its approver: what waits at it, and what reaches it from now on, is theirs.',
            'url' => route('notifications', ['tab' => 'approvals']),
            'action' => 'View approval requests',
        ];
    }
}
