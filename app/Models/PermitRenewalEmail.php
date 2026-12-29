<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An email SKIM sent to a PLKS renewal's contractor (PermitRenewal::emailContractor()), kept as sent: a
 * NotifyContractorEmail::KINDS email, who it went to, the renewal workers it was about, and the files with it.
 *
 * @property list<int> $worker_ids
 * @property list<array{name: string, size: int, document_id: ?int}> $attachments the renewal document of each, or null for CLAB's payment form
 */
class PermitRenewalEmail extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['worker_ids' => 'array', 'attachments' => 'array', 'sent_at' => 'datetime'];
    }

    public function renewal(): BelongsTo
    {
        return $this->belongsTo(PermitRenewal::class, 'permit_renewal_id');
    }

    /** Who sent it, for the replies; null once their user is gone. */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by_id');
    }
}
