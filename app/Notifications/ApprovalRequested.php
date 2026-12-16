<?php

namespace App\Notifications;

use App\Models\ApprovalRequest;
use Illuminate\Notifications\Notification;

/** To the CEO (users ranked CEO): staff are asking for approval. */
class ApprovalRequested extends Notification
{
    public function __construct(public ApprovalRequest $request) {}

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
            'icon' => $request->icon(),
            'color' => 'amber',
            'title' => $request->title().' needs your approval',
            // A summary ending in "Sdn. Bhd." already ends the sentence.
            'text' => str($request->summary())->finish('.').' Requested by '.$request->requester->name.'.',
        ];
    }
}
