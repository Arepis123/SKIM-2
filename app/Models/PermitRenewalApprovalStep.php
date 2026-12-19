<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One step of a PLKS renewal's approval chain, done or sent back to Operation (returned), in a round.
 * The step keys are PermitRenewal::APPROVAL_STEPS, or FORMER_STEPS in older rounds.
 */
class PermitRenewalApprovalStep extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['acted_at' => 'datetime'];
    }

    public function renewal(): BelongsTo
    {
        return $this->belongsTo(PermitRenewal::class, 'permit_renewal_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function stepLabel(): string
    {
        return PermitRenewal::APPROVAL_STEPS[$this->step]['label'] ?? PermitRenewal::FORMER_STEPS[$this->step] ?? $this->step;
    }

    public function isReturned(): bool
    {
        return $this->outcome === 'returned';
    }
}
