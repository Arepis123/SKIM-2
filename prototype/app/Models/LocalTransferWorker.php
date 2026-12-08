<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;

/** One worker in a local transfer: a row of the Local Transfer > Workers tab. */
class LocalTransferWorker extends Pivot
{
    protected $table = 'local_transfer_worker';

    public $incrementing = true;

    public $timestamps = false;

    public function worker(): BelongsTo
    {
        return $this->belongsTo(Worker::class);
    }

    public function transfer(): BelongsTo
    {
        return $this->belongsTo(LocalTransfer::class, 'local_transfer_id');
    }
}
