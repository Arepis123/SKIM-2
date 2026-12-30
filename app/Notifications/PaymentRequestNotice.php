<?php

namespace App\Notifications;

use App\Models\PaymentRequest;
use Illuminate\Notifications\Notification;

/**
 * About a payment request (kind "task"): to those who mark them paid, one is approved, to pay, read once it is paid or
 * cancelled; to who asked for green cards, the money is transferred, read once the proforma invoice and the receipt are in.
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
            'url' => route('payment-requests.show', $this->paymentRequest),
            'action' => 'Open payment request '.$this->paymentRequest->reference_no,
        ];
    }
}
