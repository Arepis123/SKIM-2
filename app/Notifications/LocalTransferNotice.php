<?php

namespace App\Notifications;

use App\Models\LocalTransfer;
use Illuminate\Notifications\Notification;

/**
 * To staff about a local transfer (kind "task"): it is waiting for HOU Operation to verify it, or HOU Operation
 * rejected it. Read once HOU Operation act on it, or it is cancelled.
 */
class LocalTransferNotice extends Notification
{
    public function __construct(
        public LocalTransfer $transfer,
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
            'local_transfer_id' => $this->transfer->id,
            'icon' => 'handshake',
            'color' => $this->color,
            'title' => $this->title,
            'text' => $this->text,
            'url' => route('local-transfers.show', $this->transfer),
            'action' => 'Open transfer '.$this->transfer->reference_no,
        ];
    }
}
