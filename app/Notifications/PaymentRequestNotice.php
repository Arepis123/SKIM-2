<?php

namespace App\Notifications;

use App\Models\PaymentRequest;
use Illuminate\Notifications\Notification;

/**
 * To staff about a payment request (kind "task"): a step of its approval chain is waiting for them, it was sent back to
 * Operation, or it is approved and Finance are to pay it. Read once the step is done by anyone.
 */
class PaymentRequestNotice extends Notification
{
    public function __construct(
        public PaymentRequest $paymentRequest,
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
            'payment_request_id' => $this->paymentRequest->id,
            'icon' => 'banknote',
            'color' => $this->color,
            'title' => $this->title,
            'text' => $this->text,
            'url' => route('outsource-renewals.show', ['renewal' => $this->paymentRequest->outsource_renewal_id, 'tab' => 'payments']),
            'action' => 'Open payment request '.$this->paymentRequest->reference_no,
        ];
    }
}
