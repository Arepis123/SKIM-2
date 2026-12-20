<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One step of a payment request's approval chain, done or sent back to Operation (returned), in a round. */
class PaymentRequestApprovalStep extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['acted_at' => 'datetime'];
    }

    public function paymentRequest(): BelongsTo
    {
        return $this->belongsTo(PaymentRequest::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function stepLabel(): string
    {
        return collect(PaymentRequest::CHAINS)->collapse()->get($this->step)['label'] ?? $this->step;
    }

    public function isReturned(): bool
    {
        return $this->outcome === 'returned';
    }
}
