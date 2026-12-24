<?php

namespace App\Notifications;

use App\Models\ApprovalDelegation;
use Illuminate\Notifications\Notification;

/**
 * About a period someone stands in for an approver who is away (ApprovalDelegation): that it was set, that it started,
 * or that it was ended early or cancelled. Worded for who gets it: the stand-in, the approver, or a Super Admin, told
 * of what an approver set or ended themselves. Each request waiting for the stand-in is sent on its own
 * (ApprovalRequested).
 */
class StandInNotice extends Notification
{
    /**
     * @param  string  $event  set, started or ended
     * @param  int  $waiting  when it started: the requests waiting at the approver's steps
     */
    public function __construct(public ApprovalDelegation $period, public string $event, public int $waiting = 0) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $period = $this->period;
        $who = match ($notifiable->id) {
            $period->stand_in_id => 'stand_in',
            $period->approver_id => 'approver',
            default => 'super_admin',
        };
        [$title, $text] = match ($this->event) {
            'set' => $this->set($who),
            'started' => $this->started(),
            'ended' => $this->ended($who),
        };
        [$url, $action] = match ($who) {
            'stand_in' => [route('notifications', ['tab' => 'approvals']), 'View approval requests'],
            'approver' => [route('settings').'#away', 'View Settings'],
            'super_admin' => [route('configuration', 'stand-ins'), 'View stand-ins'],
        };

        return [
            'kind' => 'alert', 'icon' => 'user-check', 'color' => 'sky',
            'title' => $title, 'text' => $text, 'url' => $url, 'action' => $action,
        ];
    }

    /** @return array{0: string, 1: string} */
    private function set(string $who): array
    {
        $p = $this->period;
        $when = 'From '.$p->dates();
        $what = ApprovalDelegation::kindsOf($p->approver);
        $reason = 'Reason: '.str($p->reason)->finish('.');

        return match ($who) {
            'stand_in' => ["You stand in for {$p->approver_name}", "{$when}, you can decide {$what} waiting at their approval steps, as they can. Each decision is marked as made by their stand-in. Set by {$p->set_by_name}. {$reason}"],
            'approver' => ["{$p->stand_in_name} stands in for you", "{$when}, they can decide {$what} waiting at your approval steps, as you can. Set by {$p->set_by_name}. {$reason}"],
            default => ["{$p->approver_name} named a stand-in", "{$when}, {$p->stand_in_name} can decide {$what} waiting at their approval steps, as they can. {$reason}"],
        };
    }

    /** @return array{0: string, 1: string} to the stand-in */
    private function started(): array
    {
        $p = $this->period;
        $waiting = match ($this->waiting) {
            0 => 'Nothing waits at their approval steps now.',
            1 => '1 request waits at their approval steps now.',
            default => "{$this->waiting} requests wait at their approval steps now.",
        };

        return ["You stand in for {$p->approver_name} from today", "Until {$p->ends_on->format('d M Y')}, you can decide what waits at their approval steps, as they can. {$waiting}"];
    }

    /** @return array{0: string, 1: string} */
    private function ended(string $who): array
    {
        $p = $this->period;
        $how = "{$p->ended_by_name} ".($p->status() === 'cancelled' ? 'cancelled' : 'ended')." the period {$p->dates()}.";

        return match ($who) {
            'stand_in' => ["You no longer stand in for {$p->approver_name}", "{$how} What waits at their approval steps is theirs alone."],
            'approver' => ["{$p->stand_in_name} no longer stands in for you", "{$how} What waits at your approval steps is yours alone."],
            default => ["{$p->stand_in_name} no longer stands in for {$p->approver_name}", $how],
        };
    }
}
