<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One step of an outsource renewal's approval chain, done or sent back to Operation (returned), in a round. */
class OutsourceRenewalApprovalStep extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['acted_at' => 'datetime'];
    }

    public function renewal(): BelongsTo
    {
        return $this->belongsTo(OutsourceRenewal::class, 'outsource_renewal_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function stepLabel(): string
    {
        return OutsourceRenewal::APPROVAL_STEPS[$this->step]['label'] ?? $this->step;
    }

    public function isReturned(): bool
    {
        return $this->outcome === 'returned';
    }
}
