<?php

namespace App\Notifications;

use App\Models\ApprovalRequest;
use Illuminate\Notifications\Notification;

/** To the staff member who asked: Management approved or rejected, and what to do next. */
class ApprovalDecided extends Notification
{
    public function __construct(public ApprovalRequest $request) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $request = $this->request->loadMissing(ApprovalRequest::withDetails());
        $approved = $request->status === 'approved';
        $by = $request->decider?->name ?? 'Management';

        return [
            'kind' => 'decision',
            'approval_request_id' => $request->id,
            'icon' => $approved ? 'circle-check' : 'circle-x',
            'color' => $approved ? 'green' : 'red',
            'title' => $request->title().($approved ? ' approved' : ' rejected'),
            'text' => $approved
                ? "Approved by {$by}. Next: ".lcfirst($request->nextStep())
                : "Rejected by {$by}: {$request->decision_note}",
        ];
    }
}
