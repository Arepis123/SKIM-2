<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * An arrival batch: the outsource workers who entered Malaysia on one date. Batches are numbered in date order, the
 * first date batch 1, as CLAB numbers them (the user, 19 Dec 2026). A number is given once, when the first outsource
 * worker with that entry date is saved, and never changes: a later date takes the next number. Each outsource worker
 * keeps it as arrival_batch_no. The outsource renewal opens by batch, as everyone in it reaches a year on one day.
 */
class ArrivalBatch extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['entered_on' => 'date'];
    }

    public function workers(): HasMany
    {
        return $this->hasMany(Worker::class, 'arrival_batch_no', 'no');
    }

    /** The batch number of outsource workers who entered on $date: its batch's, or the next number for a new date. */
    public static function numberFor(CarbonInterface $date): int
    {
        return DB::transaction(function () use ($date) {
            $batch = static::query()->whereDate('entered_on', $date->toDateString())->lockForUpdate()->first();

            return $batch?->no ?? static::query()->create([
                'no' => (int) static::query()->lockForUpdate()->max('no') + 1,
                'entered_on' => $date->toDateString(),
            ])->no;
        });
    }

    /** "Batch 21 · 22 Apr 2026". */
    public function label(): string
    {
        return "Batch {$this->no} · {$this->entered_on->format('d M Y')}";
    }
}
