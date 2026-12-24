<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * One worker on a payment request, with their amount on it (pivot->amount): saved as a record of its own, so who a
 * request pays for, and how much each, is in the Activity Logs.
 */
class PaymentRequestWorker extends Pivot
{
    protected $table = 'payment_request_workers';

    public $incrementing = true;

    public $timestamps = false;

    public function paymentRequest(): BelongsTo
    {
        return $this->belongsTo(PaymentRequest::class);
    }

    public function worker(): BelongsTo
    {
        return $this->belongsTo(OutsourceRenewalWorker::class, 'outsource_renewal_worker_id');
    }
}
