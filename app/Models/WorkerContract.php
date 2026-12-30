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
 * transfer or VDR batch that made it, or once an outsource renewal renewed the worker's permit, and ends early
 * (ended_at, with the reason) when the worker leaves the contractor first: moved on or returned to CLAB by local
 * transfer, no longer active, or given a new contract on renewal. One with none of the three (isDirect()) was made in
 * Labour > Outsource Contracts for a worker already with the contractor (PlacementContracts).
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

    public function outsourceRenewal(): BelongsTo
    {
        return $this->belongsTo(OutsourceRenewal::class);
    }

    /** Made for a worker already with the contractor, not by a local transfer, a VDR batch or a renewal. */
    public function isDirect(): bool
    {
        return $this->local_transfer_id === null && $this->vdr_batch_id === null && $this->outsource_renewal_id === null;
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
     * The worker is still with the contractor on this contract, past its end or not: active there, and on no later
     * contract (an outsource renewal's follows this one without ending it). One ended early because they stopped working
     * (Runaway, say) counts again once they are active there again. One from before they last moved there never does, ended
     * early or run out. A later one that ended before this one began is not later: made ahead by a renewal, before the
     * worker moved here.
     */
    public function scopeStillPlaced(Builder $query): Builder
    {
        return $query
            ->whereHas('worker', fn (Builder $worker) => $worker->where('workers.status', 'active')->whereColumn('workers.contractor_id', 'worker_contracts.contractor_id')
                ->whereDoesntHave('currentEmployment', fn (Builder $employment) => $employment->whereColumn('worker_employments.started_at', '>', 'worker_contracts.starts_at')))
            ->whereNotExists(fn ($later) => $later->from('worker_contracts as later')
                ->whereColumn('later.worker_id', 'worker_contracts.worker_id')->whereColumn('later.starts_at', '>', 'worker_contracts.starts_at')
                ->where(fn ($q) => $q->whereNull('later.ended_at')->orWhereColumn('later.ended_at', '>', 'worker_contracts.starts_at')));
    }

    /**
     * Put each worker on a contract with the contractor, from $startsOn for $months months.
     *
     * @param  iterable<Worker>  $workers
     * @param  array{local_transfer_id?: int, vdr_batch_id?: int, outsource_renewal_id?: int}  $source
     * @return list<self>
     */
    public static function startFor(iterable $workers, int $contractorId, CarbonInterface $startsOn, int $months, array $source, ?string $by): array
    {
        $contracts = [];
        foreach ($workers as $worker) {
            $contracts[] = static::create([
                'contractor_id' => $contractorId,
                'worker_id' => $worker->id,
                'period_months' => $months,
                'starts_at' => $startsOn->toDateString(),
                'ends_at' => OutsourceContract::end($startsOn, $months)->toDateString(),
                'created_by' => $by,
            ] + $source);
        }

        return $contracts;
    }

    /**
     * The contracts printed on one letter with $contract, a renewal's or one made directly: those made the same way for
     * the workers placed with the same contractor for the same dates.
     */
    public function scopeOnLetterWith(Builder $query, self $contract): Builder
    {
        return $query
            ->when($contract->isDirect(),
                fn (Builder $q) => $q->whereNull(['worker_contracts.local_transfer_id', 'worker_contracts.vdr_batch_id', 'worker_contracts.outsource_renewal_id']),
                fn (Builder $q) => $q->whereNotNull('worker_contracts.outsource_renewal_id'))
            ->where('worker_contracts.contractor_id', $contract->contractor_id)
            ->whereDate('worker_contracts.starts_at', $contract->starts_at)
            ->whereDate('worker_contracts.ends_at', $contract->ends_at);
    }

    /**
     * End early, on $on and for $reason, the worker's contracts that would run past that day (with one contractor, if
     * given): each one saved, so each is in the Activity Logs.
     */
    public static function endFor(Worker $worker, CarbonInterface $on, string $reason, ?int $contractorId = null): void
    {
        static::where('worker_id', $worker->id)
            ->whereNull('ended_at')
            ->whereDate('ends_at', '>', $on)
            ->when($contractorId, fn ($q) => $q->where('contractor_id', $contractorId))
            ->get()
            ->each->update(['ended_at' => $on->toDateString(), 'end_reason' => $reason]);
    }
}
