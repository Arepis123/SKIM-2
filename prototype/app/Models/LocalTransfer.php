<?php

namespace App\Models;

use App\Models\Concerns\HasOperationStages;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Local transfer: moving workers from one CLAB contractor to another. Staff request it, Management
 * approve it (ApprovalRequest), then staff do the handover: each worker's employment with the sending
 * contractor ends and one with the receiving contractor starts. Staff may cancel it until then.
 *
 * Worker type: Normal workers are the contractor's own and move for good. Outsource workers are CLAB's:
 * staff generate a one-year contract for the receiving contractor before the handover, the year runs from
 * the handover date, and the workers must be back with CLAB when it ends.
 */
class LocalTransfer extends Model
{
    use HasOperationStages;

    protected $guarded = [];

    /** Placeholder stages until the Local Transfer module confirms CLAB's actual steps. */
    public const STAGES = [
        'requested' => ['label' => 'Requested', 'color' => 'amber'],
        'approved' => ['label' => 'Approved, moving', 'color' => 'blue'],
        'completed' => ['label' => 'Transferred', 'color' => 'green'],
        'rejected' => ['label' => 'Rejected', 'color' => 'red'],
        'cancelled' => ['label' => 'Cancelled', 'color' => 'zinc'],
    ];

    /** Days an open transfer may wait before it counts as overdue (placeholder, as on the dashboard). */
    public const OVERDUE_AFTER = 10;

    /** What can happen to a transfer, for the Activity tab and timeline. step orders events on the same day. */
    public const EVENTS = [
        'requested' => ['label' => 'Requested', 'icon' => 'send', 'color' => 'amber', 'step' => 1],
        'approved' => ['label' => 'Approved', 'icon' => 'circle-check', 'color' => 'blue', 'step' => 2],
        'rejected' => ['label' => 'Rejected', 'icon' => 'circle-x', 'color' => 'red', 'step' => 2],
        'contract' => ['label' => 'Contract generated', 'icon' => 'file-text', 'color' => 'sky', 'step' => 3],
        'transferred' => ['label' => 'Transferred', 'icon' => 'arrow-left-right', 'color' => 'green', 'step' => 4],
        'cancelled' => ['label' => 'Cancelled', 'icon' => 'undo-2', 'color' => 'zinc', 'step' => 4],
    ];

    /** How long CLAB places outsourced workers with the receiving contractor. */
    public const CONTRACT_YEARS = 1;

    protected function casts(): array
    {
        return [
            'submitted_at' => 'date', 'completed_at' => 'date', 'cancelled_at' => 'datetime',
            'contract_starts_at' => 'date', 'contract_ends_at' => 'date', 'contract_generated_at' => 'datetime',
        ];
    }

    public function approvalRequest(): MorphOne
    {
        return $this->morphOne(ApprovalRequest::class, 'subject')->latestOfMany();
    }

    public function fromContractor(): BelongsTo
    {
        return $this->belongsTo(Contractor::class, 'from_contractor_id');
    }

    public function toContractor(): BelongsTo
    {
        return $this->belongsTo(Contractor::class, 'to_contractor_id');
    }

    public function workers(): BelongsToMany
    {
        return $this->belongsToMany(Worker::class)->using(LocalTransferWorker::class)->orderBy('workers.name');
    }

    public function isOutsource(): bool
    {
        return $this->worker_type === 'outsource';
    }

    public function workerTypeLabel(): string
    {
        return Worker::TYPES[$this->worker_type] ?? ucfirst($this->worker_type);
    }

    /** Waiting for Management, or approved and waiting for handover. */
    public function isOpen(): bool
    {
        return in_array($this->status, ['requested', 'approved'], true);
    }

    public function canHandOver(): bool
    {
        return $this->status === 'approved';
    }

    public function canCancel(): bool
    {
        return $this->isOpen();
    }

    /** Open longer than OVERDUE_AFTER days. */
    public function isOverdue(): bool
    {
        return $this->isOpen() && $this->submitted_at->diffInDays(today()) > self::OVERDUE_AFTER;
    }

    /** "3 workers". */
    public function workersLabel(): string
    {
        return $this->workers_count.' '.str('worker')->plural($this->workers_count);
    }

    /** "LT-2612-00004": the next running number for the month, given before the transfer is saved (it is required). */
    public static function nextReferenceNo(?Carbon $on = null): string
    {
        $prefix = 'LT-'.($on ?? now())->format('ym').'-';
        $last = static::where('reference_no', 'like', $prefix.'%')->max('reference_no');
        $next = $last ? (int) substr($last, -5) + 1 : 1;

        return $prefix.str_pad((string) $next, 5, '0', STR_PAD_LEFT);
    }

    /**
     * Workers in a transfer that is still open: they can't be put in another one.
     *
     * @return array<int, int>
     */
    public static function workerIdsInOpenTransfers(?int $except = null): array
    {
        return LocalTransferWorker::query()
            ->whereHas('transfer', fn ($q) => $q->whereIn('status', ['requested', 'approved'])->when($except, fn ($q) => $q->whereKeyNot($except)))
            ->pluck('worker_id')->all();
    }

    /** Why $worker can't be transferred now, or null. */
    public static function workerProblem(Worker $worker, array $openTransferWorkerIds): ?string
    {
        return match (true) {
            $worker->status !== 'active' => 'Not active',
            (bool) $worker->permit_expires_at?->isPast() => 'Permit expired',
            in_array($worker->id, $openTransferWorkerIds, true) => 'In another transfer',
            default => null,
        };
    }

    /** Why workers can't go from $from to $to, or null. Only an active contractor can take workers. */
    public static function contractorProblem(?Contractor $from, ?Contractor $to): ?string
    {
        return match (true) {
            ! $from || ! $to => null,
            $from->is($to) => 'Choose a different contractor to transfer to.',
            $to->status !== 'active' => "{$to->name} is ".mb_strtolower($to->statusLabel()).'. Only an active contractor can take workers.',
            default => null,
        };
    }

    /** Why it can't be handed over as it stands, or null: things may have changed since it was approved. */
    public function handoverProblem(): ?string
    {
        if (! $this->canHandOver()) {
            return 'Only an approved transfer can be handed over.';
        }

        if ($problem = self::contractorProblem($this->fromContractor, $this->toContractor)) {
            return $problem;
        }

        if ($this->isOutsource() && ! $this->hasContract()) {
            return 'Generate the contract before the handover.';
        }

        foreach ($this->workers as $worker) {
            if ($worker->contractor_id !== $this->from_contractor_id) {
                return "{$worker->name} is no longer with the sending contractor.";
            }
            if ($worker->status !== 'active') {
                return "{$worker->name} is no longer active.";
            }
            if ($worker->type !== $this->worker_type) {
                return "{$worker->name} is no longer a ".mb_strtolower($this->workerTypeLabel()).' worker.';
            }
        }

        return null;
    }

    /** The earliest handover date: the day Management approved it. */
    public function earliestHandoverDate(): Carbon
    {
        return ($this->approvalRequest?->decided_at ?? $this->submitted_at)->copy()->startOfDay();
    }

    /**
     * Move the workers to the receiving contractor on $on. Each worker's current employment ends that day and
     * one with the receiving contractor starts, linked to this transfer. Both contractors' worker counts follow.
     */
    public function handOver(Carbon $on, string $by): void
    {
        DB::transaction(function () use ($on, $by) {
            // Outsourced workers are on the contract until it ends, when they go back to CLAB.
            $contractEnd = $this->isOutsource() ? self::contractEnd($on) : null;

            foreach ($this->workers as $worker) {
                $worker->currentEmployment?->update(['ended_at' => $on]);
                $worker->employments()->create(['contractor_id' => $this->to_contractor_id, 'local_transfer_id' => $this->id, 'started_at' => $on]);
                $worker->update(['contractor_id' => $this->to_contractor_id] + ($contractEnd ? ['contract_expires_at' => $contractEnd] : []));
            }

            foreach ([$this->fromContractor, $this->toContractor] as $contractor) {
                $contractor->update(['workers' => $contractor->workerRecords()->count()]);
            }

            // An outsource contract runs one year from the handover date.
            $contract = $contractEnd ? ['contract_starts_at' => $on, 'contract_ends_at' => $contractEnd] : [];
            $this->update(['status' => 'completed', 'completed_at' => $on, 'completed_by' => $by, 'workers_count' => $this->workers->count()] + $contract);
        });
    }

    // ----- Outsource contract -----

    /** Staff generate the contract once Management approve an outsource transfer, before the handover. */
    public function canGenerateContract(): bool
    {
        return $this->isOutsource() && $this->status === 'approved';
    }

    public function hasContract(): bool
    {
        return $this->contract_no !== null;
    }

    /** The last day of a contract starting on $start: one year, less a day. */
    public static function contractEnd(Carbon $start): Carbon
    {
        return $start->copy()->addYears(self::CONTRACT_YEARS)->subDay();
    }

    /** "OSC-2612-00004": the next contract number for the month. */
    public static function nextContractNo(?Carbon $on = null): string
    {
        $prefix = 'OSC-'.($on ?? now())->format('ym').'-';
        $last = static::where('contract_no', 'like', $prefix.'%')->max('contract_no');
        $next = $last ? (int) substr($last, -5) + 1 : 1;

        return $prefix.str_pad((string) $next, 5, '0', STR_PAD_LEFT);
    }

    /** Record the contract, planned to start on $startsOn (the handover date sets the final dates). */
    public function generateContract(Carbon $startsOn, string $by): void
    {
        $this->update([
            'contract_no' => $this->contract_no ?? self::nextContractNo(),
            'contract_starts_at' => $startsOn,
            'contract_ends_at' => self::contractEnd($startsOn),
            'contract_generated_at' => now(),
            'contract_generated_by' => $by,
        ]);
    }

    /**
     * Outsourced workers still on this contract: handed over, and still active with the receiving contractor.
     *
     * @return Collection<int, Worker>
     */
    public function workersOnContract(): Collection
    {
        if (! $this->isOutsource() || $this->status !== 'completed') {
            return new Collection;
        }

        return $this->workers->filter(fn (Worker $worker) => $worker->contractor_id === $this->to_contractor_id && $worker->status === 'active')->values();
    }

    /** When the workers must be back with CLAB, while any of them is still on the contract. */
    public function returnDueAt(): ?Carbon
    {
        return $this->workersOnContract()->isNotEmpty() ? $this->contract_ends_at : null;
    }

    /** "overdue", "soon" (within 60 days, as other expiry dates in SKIM) or null. */
    public function returnTone(): ?string
    {
        return match (Contractor::expiryTone($this->returnDueAt())) {
            'expired' => 'overdue',
            'soon' => 'soon',
            default => null,
        };
    }

    /** Outsource transfers whose workers are due back with CLAB within 60 days, or overdue, and still placed. */
    public function scopeDueBackToClab(Builder $query): Builder
    {
        return $query->where('local_transfers.worker_type', 'outsource')
            ->where('local_transfers.status', 'completed')
            ->whereDate('local_transfers.contract_ends_at', '<=', today()->addDays(60))
            ->whereHas('workers', fn ($q) => $q->whereColumn('workers.contractor_id', 'local_transfers.to_contractor_id')->where('workers.status', 'active'));
    }

    /** Called off before the handover. A request still waiting for Management is withdrawn. */
    public function cancel(string $reason, string $by): void
    {
        $this->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $by, 'cancel_reason' => $reason]);
        $this->approvalRequest?->withdraw();
    }

    /**
     * What has happened to the transfer, oldest first: the request, Management's decision, the contract
     * (outsource), then handed over or cancelled. Needs fromContractor, toContractor and approvalRequest (with requester and decider) loaded.
     *
     * @return array<int, array{type: string, at: Carbon, timed: bool, by: ?string, text: ?string, label: string, icon: string, color: string, step: int, transfer: LocalTransfer}>
     */
    public function activity(): array
    {
        $request = $this->approvalRequest;
        $events = [[
            'type' => 'requested',
            'at' => $request?->requested_at ?? $this->submitted_at,
            'timed' => (bool) $request,
            'by' => $request?->requester?->name,
            'text' => $this->workersLabel().($this->reason ? ' · '.$this->reason : ''),
        ]];

        if ($request && in_array($request->status, ['approved', 'rejected'], true)) {
            $events[] = ['type' => $request->status, 'at' => $request->decided_at, 'timed' => true, 'by' => $request->decider?->name, 'text' => $request->decision_note];
        }

        if ($this->contract_generated_at) {
            $events[] = ['type' => 'contract', 'at' => $this->contract_generated_at, 'timed' => true, 'by' => $this->contract_generated_by, 'text' => "{$this->contract_no}, one year with {$this->toContractor->name}"];
        }

        if ($this->status === 'completed') {
            $events[] = ['type' => 'transferred', 'at' => $this->completed_at, 'timed' => false, 'by' => $this->completed_by, 'text' => "{$this->workersLabel()} moved."];
        } elseif ($this->status === 'cancelled') {
            $events[] = ['type' => 'cancelled', 'at' => $this->cancelled_at, 'timed' => true, 'by' => $this->cancelled_by, 'text' => $this->cancel_reason];
        }

        return array_map(fn (array $event) => $event + self::EVENTS[$event['type']] + ['transfer' => $this], $events);
    }

    /**
     * Sorts events by when they happened. An event with a date only counts from the start of that day if it
     * began the transfer, otherwise from the end of it (handed over after it was approved that day). On a tie
     * the later step comes later.
     */
    public static function eventSortKey(array $event): string
    {
        $at = match (true) {
            $event['timed'] => $event['at'],
            $event['step'] === 1 => $event['at']->copy()->startOfDay(),
            default => $event['at']->copy()->endOfDay(),
        };

        return $at->format('Y-m-d H:i:s').$event['step'];
    }
}
