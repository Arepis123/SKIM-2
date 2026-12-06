<?php

namespace App\Models;

use App\Models\Concerns\HasOperationStages;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphOne;

/** Local transfer: moving workers from one CLAB contractor to another. Management approve each request first. */
class LocalTransfer extends Model
{
    use HasOperationStages;

    protected $guarded = [];

    /** Placeholder stages until the Local Transfer module confirms CLAB's actual steps. */
    public const STAGES = [
        'requested' => ['label' => 'Requested', 'color' => 'zinc'],
        'approved' => ['label' => 'Approved, moving', 'color' => 'blue'],
        'completed' => ['label' => 'Transferred', 'color' => 'green'],
        'rejected' => ['label' => 'Rejected', 'color' => 'red'],
    ];

    public function approvalRequest(): MorphOne
    {
        return $this->morphOne(ApprovalRequest::class, 'subject')->latestOfMany();
    }

    public function fromContractor(): BelongsTo
    {
        return $this->belongsTo(Contractor::class, 'from_contractor_id');
    }

    public function toContractor(): BelongsTo
    {
        return $this->belongsTo(Contractor::class, 'to_contractor_id');
    }
}
