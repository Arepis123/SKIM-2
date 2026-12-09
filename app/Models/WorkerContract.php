<?php

namespace App\Models;

use App\Support\OutsourceContract;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One outsourced worker on CLAB's contract with a contractor (see OutsourceContract): the legacy contract_worker
 * row, which e-Salary reads to know whose salary each contractor pays. It starts at the handover of the local
 * transfer or VDR batch that made it, and ends early (ended_at, with the reason) when the worker leaves the
 * contractor first: moved on or returned to CLAB by local transfer, or no longer active.
 */
class WorkerContract extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['starts_at' => 'date', 'ends_at' => 'date', 'ended_at' => 'date'];
    }

    public function worker(): BelongsTo
    {
        return $this->belongsTo(Worker::class);
    }

    public function contractor(): BelongsTo
    {
        return $this->belongsTo(Contractor::class)->withoutGlobalScope(Contractor::NOT_CLAB);
    }

    public function localTransfer(): BelongsTo
    {
        return $this->belongsTo(LocalTransfer::class);
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(VdrBatch::class, 'vdr_batch_id');
    }

    /** The day it stopped, or stops: early, or at its end. */
    public function effectiveEnd(): CarbonInterface
    {
        return $this->ended_at ?? $this->ends_at;
    }

    public function statusLabel(): string
    {
        return match (true) {
            $this->ended_at !== null => 'Ended early',
            $this->ends_at->lt(today()) => 'Ended',
            $this->starts_at->gt(today()) => 'Not started',
            default => 'Current',
        };
    }

    public function statusColor(): string
    {
        return match ($this->statusLabel()) {
            'Current' => 'green',
            'Not started' => 'sky',
            default => 'zinc',
        };
    }

    /** Not ended early and not past its end: the contractor still pays the worker's salary through e-Salary. */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNull('worker_contracts.ended_at')->whereDate('worker_contracts.ends_at', '>=', today());
    }

    /**
     * Put each worker on contract $contractNo with the contractor, from $startsOn for $months months.
     *
     * @param  iterable<Worker>  $workers
     * @param  array{local_transfer_id?: int, vdr_batch_id?: int}  $source
     */
    public static function startFor(iterable $workers, int $contractorId, string $contractNo, CarbonInterface $startsOn, int $months, array $source, ?string $by): void
    {
        foreach ($workers as $worker) {
            static::create([
                'contract_no' => $contractNo,
                'contractor_id' => $contractorId,
                'worker_id' => $worker->id,
                'period_months' => $months,
                'starts_at' => $startsOn->toDateString(),
                'ends_at' => OutsourceContract::end($startsOn, $months)->toDateString(),
                'created_by' => $by,
            ] + $source);
        }
    }

    /** End early, on $on and for $reason, the worker's contracts that would run past that day (with one contractor, if given). */
    public static function endFor(Worker $worker, CarbonInterface $on, string $reason, ?int $contractorId = null): void
    {
        static::where('worker_id', $worker->id)
            ->whereNull('ended_at')
            ->whereDate('ends_at', '>', $on)
            ->when($contractorId, fn ($q) => $q->where('contractor_id', $contractorId))
            ->update(['ended_at' => $on->toDateString(), 'end_reason' => $reason]);
    }
}
