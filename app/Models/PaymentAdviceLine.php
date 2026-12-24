<?php

namespace App\Models;

use App\Models\Concerns\IsFeeLine;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One fee a payment advice asks for. */
class PaymentAdviceLine extends Model
{
    use IsFeeLine;

    protected $guarded = [];

    /** @return BelongsTo<PaymentAdvice, $this> */
    public function paymentAdvice(): BelongsTo
    {
        return $this->belongsTo(PaymentAdvice::class);
    }
}
