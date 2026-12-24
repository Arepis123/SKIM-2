<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One of a worker's work trades, by its code in Configuration > Work Trades, with its skill certificate (SKK) once
 * accredited: the date accredited and the certificate no. Changes are logged on the worker (Worker::setTrades), as one
 * "Work trades" field.
 */
class WorkerTrade extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['accredited_at' => 'date'];
    }

    public function worker(): BelongsTo
    {
        return $this->belongsTo(Worker::class);
    }

    /** "GW – General Worker" (Worker::tradeLabels). */
    public function label(): string
    {
        return Worker::tradeLabels([$this->code])[0];
    }

    /** Whether the trade has its skill certificate: a certificate no. on record. */
    public function isAccredited(): bool
    {
        return filled($this->certificate_no);
    }
}
