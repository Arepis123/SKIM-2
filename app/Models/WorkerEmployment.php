<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A period with one contractor. The current one has no end date; a local transfer ends one and starts the next. */
class WorkerEmployment extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['started_at' => 'date', 'ended_at' => 'date'];
    }

    public function worker(): BelongsTo
    {
        return $this->belongsTo(Worker::class);
    }

    public function contractor(): BelongsTo
    {
        return $this->belongsTo(Contractor::class)->withoutGlobalScope(Contractor::NOT_CLAB);
    }

    /** The local transfer that moved the worker to this contractor (none for the first employer). */
    public function localTransfer(): BelongsTo
    {
        return $this->belongsTo(LocalTransfer::class);
    }

    public function isCurrent(): bool
    {
        return $this->ended_at === null;
    }
}
