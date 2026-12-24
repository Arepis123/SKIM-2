<?php

namespace App\Models;

use App\Models\Concerns\IsFeeLine;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One fee an official receipt covers. */
class ReceiptLine extends Model
{
    use IsFeeLine;

    protected $guarded = [];

    /** @return BelongsTo<Receipt, $this> */
    public function receipt(): BelongsTo
    {
        return $this->belongsTo(Receipt::class);
    }
}
