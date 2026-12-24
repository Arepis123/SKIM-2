<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One of a worker's bank accounts: the bank, by its name in Configuration > Banks, and the account no. Changes are
 * logged on the worker (Worker::setBankAccounts), as one "Bank accounts" field.
 */
class WorkerBankAccount extends Model
{
    protected $guarded = [];

    public function worker(): BelongsTo
    {
        return $this->belongsTo(Worker::class);
    }
}
