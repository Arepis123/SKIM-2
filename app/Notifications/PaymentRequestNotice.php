<?php

namespace App\Notifications;

use App\Models\PaymentRequest;
use Illuminate\Notifications\Notification;

/**
 * To those who mark payment requests paid (kind "task"): one is approved, to pay. Read once it is paid or cancelled.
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
