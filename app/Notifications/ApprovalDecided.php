<?php

namespace App\Notifications;

use App\Models\ApprovalRequest;
use Illuminate\Notifications\Notification;

/** To the staff member who asked: it was approved, rejected or returned for correction (or a Super Admin took it back for them), by whom (and for whom), and what to do next. */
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
        $by = $request->deciderLabel();
        $sendAgain = in_array($request->status, ['returned', 'taken_back'], true) ? 'It is a draft again: '.$request->subject->howToSendAgain().'.' : '';

        [$icon, $color, $title, $text] = match ($request->status) {
            'approved' => ['circle-check', 'green', 'approved', "Approved by {$by}. ".$request->approvedNote()],
            'returned' => ['undo-2', 'orange', 'returned for correction', 'Returned by '.str("{$by}: {$request->decision_note}")->finish('.')." {$sendAgain}"],
            'taken_back' => ['undo-2', 'zinc', 'taken back', "Taken back by {$by}. {$sendAgain}"],
            default => ['circle-x', 'red', 'rejected', "Rejected by {$by}: ".(($then = $request->subject->onceRejected()) ? str((string) $request->decision_note)->finish('.')." {$then}" : $request->decision_note)],
        };

        return [
            'kind' => 'decision',
            'approval_request_id' => $request->id,
            'icon' => $icon,
            'color' => $color,
            'title' => "{$request->title()} {$title}",
            'text' => $text,
        ];
    }
}
