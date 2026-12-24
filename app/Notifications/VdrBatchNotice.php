<?php

namespace App\Notifications;

use App\Models\VdrBatch;
use Illuminate\Notifications\Notification;

/**
 * To staff about a VDR batch (kind "task"): it is waiting for them to tick Processed, it was sent back to its draft or
 * returned for correction, or it was approved. Read once someone acts on it.
 */
class VdrBatchNotice extends Notification
{
    public function __construct(
        public VdrBatch $batch,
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
            'vdr_batch_id' => $this->batch->id,
            'icon' => 'id-card-lanyard',
            'color' => $this->color,
            'title' => $this->title,
            'text' => $this->text,
            'url' => route('vdr.batches.show', $this->batch),
            'action' => 'Open batch '.$this->batch->batch_no,
        ];
    }
}
