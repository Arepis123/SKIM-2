<?php

namespace App\Models;

use App\Models\Concerns\HasOperationStages;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** VDR: a contractor's application to bring in new foreign workers (visa, arrival, work permit). */
class VdrApplication extends Model
{
    use HasOperationStages;

    protected $guarded = [];

    /** Placeholder stages until the VDR module confirms CLAB's actual steps. */
    public const STAGES = [
        'submitted' => ['label' => 'Submitted', 'color' => 'zinc'],
        'visa_approved' => ['label' => 'Visa approved', 'color' => 'blue'],
        'arrived' => ['label' => 'Arrived, permit in process', 'color' => 'amber'],
        'completed' => ['label' => 'Permit issued', 'color' => 'green'],
        'rejected' => ['label' => 'Rejected', 'color' => 'red'],
    ];

    public function contractor(): BelongsTo
    {
        return $this->belongsTo(Contractor::class);
    }
}
