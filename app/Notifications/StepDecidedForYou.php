<?php

namespace App\Notifications;

use App\Models\ApprovalRequest;
use App\Models\ApprovalRequestStep;
use Illuminate\Notifications\Notification;

/** To a step's approver: someone else (their stand-in, or a Super Admin) decided their step, the first decision counting. */
class StepDecidedForYou extends Notification
{
    public function __construct(public ApprovalRequest $request, public ApprovalRequestStep $step) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $request = $this->request->loadMissing(ApprovalRequest::withDetails());
        $step = $this->step;
        $as = ApprovalRequestStep::CAPACITIES[$step->capacity] ?? '';

        return [
            'kind' => 'decision',
            'approval_request_id' => $request->id,
            'icon' => match ($step->outcome) {
                'approved' => 'circle-check', 'returned' => 'undo-2', default => 'circle-x'
            },
            'color' => 'sky',
            'title' => "{$request->title()}: your step was decided for you",
            'text' => "{$step->decided_by_name} ({$as}) {$step->outcome} “{$step->name}” for you on {$step->decided_at->format('d M Y, g:i a')}."
                .($step->note ? " Note: {$step->note}" : ''),
        ];
    }
}
