<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One step of a VDR batch's approval chain, done or sent back to Operation (returned), in a round.
 * The step keys are VdrBatch::APPROVAL_STEPS.
 */
class VdrApprovalStep extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['acted_at' => 'datetime'];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(VdrBatch::class, 'vdr_batch_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function stepLabel(): string
    {
        return VdrBatch::APPROVAL_STEPS[$this->step]['label'] ?? $this->step;
    }

    public function isReturned(): bool
    {
        return $this->outcome === 'returned';
    }
}
