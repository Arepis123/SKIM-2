<?php

namespace App\Models;

use App\Models\Concerns\HasOperationStages;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Renewal: a contractor's application to renew its workers' work permits. */
class PermitRenewal extends Model
{
    use HasOperationStages;

    protected $guarded = [];

    /** Placeholder stages until the Renewal module confirms CLAB's actual steps. */
    public const STAGES = [
        'submitted' => ['label' => 'Submitted', 'color' => 'zinc'],
        'processing' => ['label' => 'With Immigration', 'color' => 'amber'],
        'completed' => ['label' => 'Renewed', 'color' => 'green'],
        'rejected' => ['label' => 'Rejected', 'color' => 'red'],
    ];

    public function contractor(): BelongsTo
    {
        return $this->belongsTo(Contractor::class);
    }
}
