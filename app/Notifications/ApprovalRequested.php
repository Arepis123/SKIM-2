<?php

namespace App\Notifications;

use App\Models\ApprovalRequest;
use App\Models\ApprovalRequestStep;
use App\Models\User;
use Illuminate\Notifications\Notification;

/**
 * To whoever decides what is asked: the approver of the step it reached ($step), whoever stands in for them today
 * ($standsInFor: the approver), or the CEO, for a request for their approval.
 */
class ApprovalRequested extends Notification
{
    public function __construct(public ApprovalRequest $request, public ?ApprovalRequestStep $step = null, public ?User $standsInFor = null) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $request = $this->request->loadMissing(ApprovalRequest::withDetails());

        return [
            'kind' => 'approval',
            'approval_request_id' => $request->id,
            ...($this->standsInFor ? ['stand_in_for_id' => $this->standsInFor->id] : []),
            'icon' => $request->icon(),
            'color' => 'amber',
            'title' => $request->title().' needs your approval',
            // A summary ending in "Sdn. Bhd." already ends the sentence.
            'text' => str($request->summary())->finish('.').' Requested by '.$request->requesterName().'.'
                .match (true) {
                    $this->step === null => '',
                    $this->standsInFor !== null => " You stand in for {$this->standsInFor->name}: {$this->step->name}.",
                    default => " Your step: {$this->step->name}.",
                },
        ];
    }
}
