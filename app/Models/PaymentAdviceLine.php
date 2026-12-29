<?php

namespace App\Models;

use App\Models\Concerns\IsFeeLine;
use App\Support\ReceiptFees;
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

    /** As printed on the advice, with what it is for where the label doesn't say: "Other fees: Late collection". */
    public function printed(): string
    {
        return ReceiptFees::advisedLabel($this->fee).($this->description ? ': '.$this->description : '');
    }
}
