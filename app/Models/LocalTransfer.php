<?php

namespace App\Models;

use App\Models\Concerns\CanBeMarkedDone;
use App\Models\Concerns\GoesForApproval;
use App\Models\Concerns\HasOperationStages;
use App\Models\Concerns\HasTags;
use App\Support\OutsourceContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;

/**
 * Local transfer: moving workers from one CLAB contractor to another. Staff request it, which sends it for approval:
 * it goes through the Local transfer steps in Configuration > Approval Steps (HOU Operation's, then the CEO's, as they
 * start), each decided in Notifications (ApprovalRequest). Any of them may reject it, which ends it, or return it for
 * correction: it is a draft again, as when whoever sent it takes it back, until it is put right and sent again, for a
 * new round. Once approved, staff do the handover: each worker's employment with the sending contractor ends and one
 * with the receiving contractor starts. Staff may cancel it until then. The workers are held, so in no other transfer,
 * while it is open, a draft too.
 *
 * Worker type: Normal workers are the contractor's own and move for good. Outsource workers go on CLAB's contract
 * with the receiving contractor (usually a year, see OutsourceContract), whose salary it pays through e-Salary: staff
 * generate it before the handover, it runs from the handover date, and the workers must be back with CLAB when it ends.
 * A transfer to CLAB (Contractor::CLAB_ID) is a return: CLAB holds the workers, of either type, until a new
 * contractor takes them by a transfer from CLAB. A return needs no contract, and ends the one the workers were on.
 * Returned workers stay Hired while their work permit is valid; one whose permit has expired becomes Permit Expired.
 */
class LocalTransfer extends Model
{
    use CanBeMarkedDone, GoesForApproval, HasOperationStages, HasTags;

    protected $guarded = [];

    /** The module (User::MODULES) it belongs to. */
    public const MODULE = 'local-transfer';

    /** Placeholder stages until the Local Transfer module confirms CLAB's actual steps. Requested is waiting for approval; a draft, returned or taken back. */
    public const STAGES = [
        'draft' => ['label' => 'Draft', 'color' => 'zinc'],
        'requested' => ['label' => 'Requested', 'color' => 'amber'],
        'approved' => ['label' => 'Approved, moving', 'color' => 'blue'],
        'completed' => ['label' => 'Transferred', 'color' => 'green'],
        'rejected' => ['label' => 'Rejected', 'color' => 'red'],
        'cancelled' => ['label' => 'Cancelled', 'color' => 'zinc'],
    ];

    /** What each worker type means for a transfer, under the list's worker type tabs. */
    public const WORKER_TYPE_NOTES = [
        'normal' => "The contractor's own workers. They move to the receiving contractor for good.",
        'outsource' => "CLAB's workers, placed with the receiving contractor on CLAB's contract. They come back to CLAB when it ends.",
    ];

    /** Days an open transfer may wait before it counts as overdue (placeholder, as on the dashboard). */
    public const OVERDUE_AFTER = 10;

    /**
     * What can happen to a transfer, for its tracking log and the list's Activity tab. step orders events on the same
     * day. A step of its approval that isn't the last goes by the step's own name ("Verified by HOU Operation").
     */
    public const EVENTS = [
        'requested' => ['label' => 'Requested', 'icon' => 'send', 'color' => 'amber', 'step' => 1],
        'sent_again' => ['label' => 'Sent for approval again', 'icon' => 'send', 'color' => 'amber', 'step' => 1],
        'verified' => ['label' => 'Approval step done', 'icon' => 'user-check', 'color' => 'sky', 'step' => 2],
        'approved' => ['label' => 'Approved', 'icon' => 'circle-check', 'color' => 'blue', 'step' => 3],
        'returned' => ['label' => 'Returned for correction', 'icon' => 'undo-2', 'color' => 'orange', 'step' => 3],
        'rejected' => ['label' => 'Rejected', 'icon' => 'circle-x', 'color' => 'red', 'step' => 3],
        'taken_back' => ['label' => 'Taken back to draft', 'icon' => 'undo-2', 'color' => 'zinc', 'step' => 3],
        'contract' => ['label' => 'Contract generated', 'icon' => 'file-text', 'color' => 'sky', 'step' => 4],
        'transferred' => ['label' => 'Transferred', 'icon' => 'handshake', 'color' => 'green', 'step' => 5],
        'cancelled' => ['label' => 'Cancelled', 'icon' => 'undo-2', 'color' => 'zinc', 'step' => 5],
    ];

    /** Transferred, rejected or cancelled: the end of it, which ticks it as done (CanBeMarkedDone). */
    public const ENDED_STAGES = ['completed', 'rejected', 'cancelled'];

    /** The printable letters to the receiving contractor (letters/transfer-*), by key. See hasLetter(). */
    public const LETTERS = [
        'handover' => ['label' => 'Handover Letter', 'icon' => 'handshake'],
        'pengesahan' => ['label' => 'Confirmation Letter', 'icon' => 'badge-check'],
        'reminder' => ['label' => 'Reminder Notice', 'icon' => 'triangle-exclamation-point'],
    ];

    /** Marked as done for audit, or undone by a Super Admin (CanBeMarkedDone): in the transfer's tracking log. */
    private const DONE_EVENTS = [
        'done' => ['label' => 'Marked as done', 'icon' => 'lock', 'color' => 'green', 'step' => 6],
        'undone' => ['label' => 'Done undone', 'icon' => 'lock-open', 'color' => 'amber', 'step' => 6],
    ];

    protected function casts(): array
    {
        return [
            'submitted_at' => 'date', 'completed_at' => 'date', 'cancelled_at' => 'datetime',
            'contract_starts_at' => 'date', 'contract_ends_at' => 'date', 'contract_generated_at' => 'datetime',
        ];
    }

    /** Who asked for it first. A decision goes back to whoever sent it that round (ApprovalRequest::requester). */
    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_id');
    }

    public function fromContractor(): BelongsTo
    {
        return $this->belongsTo(Contractor::class, 'from_contractor_id')->withoutGlobalScope(Contractor::NOT_CLAB);
    }

    public function toContractor(): BelongsTo
    {
        return $this->belongsTo(Contractor::class, 'to_contractor_id')->withoutGlobalScope(Contractor::NOT_CLAB);
    }

    public function workers(): BelongsToMany
    {
        return $this->belongsToMany(Worker::class)->using(LocalTransferWorker::class)->orderBy('workers.name');
    }

    /** The tracking log, newest first. */
    public function logs(): HasMany
    {
        return $this->hasMany(LocalTransferLog::class)->latest('logged_at')->latest('id');
    }

    /** The documents uploaded on the transfer, newest first. */
    public function documents(): HasMany
    {
        return $this->hasMany(LocalTransferDocument::class)->latest('uploaded_at')->latest('id');
    }

    public function isOutsource(): bool
    {
        return $this->worker_type === 'outsource';
    }

    /** Workers going back to CLAB, who holds them until a new contractor takes them. Needs toContractor. */
    public function isReturn(): bool
    {
        return (bool) $this->toContractor?->isClab();
    }

    /** Workers CLAB was holding, going to a new contractor. Needs fromContractor. */
    public function isFromClab(): bool
    {
        return (bool) $this->fromContractor?->isClab();
    }

    /** Outsourced workers going to a contractor: they go on CLAB's contract. A return to CLAB needs none. */
    public function needsContract(): bool
    {
        return $this->isOutsource() && ! $this->isReturn();
    }

    public function workerTypeLabel(): string
    {
        return Worker::TYPES[$this->worker_type] ?? ucfirst($this->worker_type);
    }

    // ----- Approval (GoesForApproval) -----

    /** While it waits for approval, who for: "Pending HOU Operation", "Pending CEO". Needs approvalRequest.steps. */
    public function stageLabel(): string
    {
        $step = $this->status === 'requested' ? $this->approvalRequest?->currentStep() : null;

        return $step?->waitingLabel() ?? static::STAGES[$this->status]['label'] ?? ucfirst($this->status);
    }

    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }

    /**
     * Checked before each step's approval: it still waits for it, the receiving contractor can take workers, and each
     * worker can still go (as when they were picked). Things may have changed since it was sent.
     */
    public function approvalCheck(): ?string
    {
        if ($this->status !== 'requested') {
            return 'The transfer is no longer waiting for approval.';
        }

        if ($problem = self::contractorProblem($this->fromContractor, $this->toContractor)) {
            return $problem;
        }

        $elsewhere = self::workerIdsInOpenTransfers($this->id);
        foreach ($this->workers as $worker) {
            if ($change = $this->workerChange($worker)) {
                return "{$worker->name} is {$change}.";
            }
            if ($problem = self::workerProblem($worker, $elsewhere, $this->toContractor)) {
                return "{$worker->name} can't be transferred now: ".mb_lcfirst($problem).'.';
            }
        }

        return null;
    }

    /** Its last step is approved: ready for the handover. */
    public function approvedByAll(User $by, ?string $note): void
    {
        $this->update(['status' => 'approved']);
    }

    /** Rejected at a step: it ends here (ticked as done), and the workers stay where they are. */
    public function rejectedInApproval(User $by, string $note): void
    {
        $this->update(['status' => 'rejected']);
        $this->closeOff($by, $this->endingRemark());
    }

    /** Returned for correction, or taken back, it is a draft: its reference, workers and history stay, and its workers are still held. */
    public function backToDraft(): void
    {
        $this->update(['status' => 'draft']);
    }

    /**
     * A draft put right, with $changes and $workerIds, and sent for approval again by $by, from the first step. False
     * if it is no longer a draft (sent or cancelled meanwhile by someone else).
     *
     * @param  array<string, mixed>  $changes
     * @param  array<int, int>  $workerIds
     */
    public function sendAgain(User $by, array $changes, array $workerIds): bool
    {
        $sent = ApprovalRequest::locking($this, function (self $transfer) use ($by, $changes, $workerIds): bool {
            if (! $transfer->isDraft()) {
                return false;
            }
            $transfer->workers()->sync($workerIds);
            $transfer->update($changes + ['status' => 'requested', 'workers_count' => count($workerIds)]);
            ApprovalRequest::send($transfer, $by);

            return true;
        });
        $this->refresh();

        return $sent;
    }

    /** Transferred, rejected or cancelled: it is ticked as done. */
    public function hasEnded(): bool
    {
        return in_array($this->status, self::ENDED_STAGES, true);
    }

    public function doneName(): string
    {
        return "Transfer {$this->reference_no}";
    }

    /** @return array{by: User|string|null, at: ?Carbon, remark: ?string} */
    protected function endingStep(): array
    {
        $request = $this->approvalRequest;

        return match (true) {
            // completed_at is the handover date; the step was taken when the transfer last changed.
            $this->status === 'completed' => ['by' => $this->completed_by, 'at' => $this->updated_at],
            $this->status === 'cancelled' => ['by' => $this->cancelled_by, 'at' => $this->cancelled_at],
            default => ['by' => $request?->decider ?? $request?->decided_by_name, 'at' => $request?->decided_at],
        } + ['remark' => $this->endingRemark()];
    }

    /** What the step that ended it said, for its done mark: "Rejected by HOU Operation: No quota left.". */
    private function endingRemark(): string
    {
        $rejected = $this->status === 'rejected' ? $this->approvalRequest?->steps->firstWhere('outcome', 'rejected') : null;

        return match (true) {
            $this->status === 'completed' => $this->workersLabel().($this->isReturn() ? ' returned to CLAB.' : str(" handed over to {$this->toContractor->name}")->finish('.')),
            $this->status === 'cancelled' => "Cancelled: {$this->cancel_reason}",
            $rejected !== null => $rejected->decisionLabel().($rejected->note ? ": {$rejected->note}" : '.'),
            default => 'Rejected.',
        };
    }

    /** A draft, waiting for approval, or approved and waiting for handover: its workers are held. */
    public function isOpen(): bool
    {
        return in_array($this->status, self::openStages(), true);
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
     * Workers in a transfer that is still open ($except aside): they can't be put in another one.
     *
     * @return array<int, int>
     */
    public static function workerIdsInOpenTransfers(?int $except = null): array
    {
        return LocalTransferWorker::query()
            ->whereHas('transfer', fn ($q) => $q->open()->when($except, fn ($q) => $q->whereKeyNot($except)))
            ->pluck('worker_id')->all();
    }

    /**
     * Why $worker can't be transferred now (to $to, if chosen), or null. A worker whose permit has expired, or who
     * is past the 13-year limit, can only go back to CLAB.
     */
    public static function workerProblem(Worker $worker, array $openTransferWorkerIds, ?Contractor $to = null): ?string
    {
        $toClab = (bool) $to?->isClab();

        return match (true) {
            $worker->status !== 'active' => 'Not active',
            in_array($worker->id, $openTransferWorkerIds, true) => 'In another transfer',
            (bool) $worker->permit_expires_at?->isPast() && ! $toClab => 'Permit expired: return to CLAB only',
            $worker->workLimitTone() === 'over' && ! $toClab => 'Past the 13-year limit: return to CLAB only',
            default => null,
        };
    }

    /**
     * Why the workers can't go on a contract from $startsOn for $months months, or null: one of them reaches the
     * 13-year limit before it ends.
     */
    public function contractProblem(Carbon $startsOn, int $months): ?string
    {
        $end = self::contractEnd($startsOn, $months);

        foreach ($this->workers as $worker) {
            if ($problem = $worker->workLimitProblem($end)) {
                return "{$worker->name}: {$problem} ({$end->format('d M Y')}). Shorten the contract or leave them out of the transfer.";
            }
        }

        return null;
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

    /**
     * Why it can't be handed over on $on as it stands, or null: things may have changed since it was approved, and
     * the contract runs from the handover date.
     */
    public function handoverProblem(?Carbon $on = null): ?string
    {
        if (! $this->canHandOver()) {
            return 'Only an approved transfer can be handed over.';
        }

        if ($problem = self::contractorProblem($this->fromContractor, $this->toContractor)) {
            return $problem;
        }

        if ($this->needsContract() && ! $this->hasContract()) {
            return 'Generate the contract before the handover.';
        }

        if ($this->needsContract() && ($problem = $this->contractProblem($on ?? $this->contract_starts_at, $this->contractMonths()))) {
            return $problem;
        }

        foreach ($this->workers as $worker) {
            if ($change = $this->workerChange($worker)) {
                return "{$worker->name} is {$change}.";
            }
            if (! $this->isReturn() && $worker->workLimitTone() === 'over') {
                return "{$worker->name} is past the 13-year limit and can only go back to CLAB.";
            }
        }

        return null;
    }

    /**
     * Whether it has got far enough for a letter (LETTERS). The Handover Letter asks the contractor to collect the
     * passports, so it is ready once the transfer is approved; the others say the workers have moved. A return to CLAB
     * has none: CLAB would be writing to itself.
     */
    public function hasLetter(string $letter): bool
    {
        return ! $this->isReturn() && match ($letter) {
            'handover' => in_array($this->status, ['approved', 'completed'], true),
            'pengesahan', 'reminder' => $this->status === 'completed',
            default => false,
        };
    }

    /**
     * The number in its letters' references, as legacy's: the digits of $contractor's CLAB ID ("005539"), or of the
     * receiving contractor's when $contractor is CLAB itself, whose own is all zeros.
     */
    public function letterNumber(Contractor $contractor): string
    {
        return str($contractor->isClab() ? $this->toContractor->clab_id : $contractor->clab_id)->after('CLAB')->toString();
    }

    /** What changed about $worker since they were put in the transfer, so they can't go in it ("no longer active"), or null. */
    public function workerChange(Worker $worker): ?string
    {
        return match (true) {
            $worker->contractor_id !== $this->from_contractor_id => 'no longer with the sending contractor',
            $worker->status !== 'active' => 'no longer active',
            $worker->type !== $this->worker_type => 'no longer a '.mb_strtolower($this->workerTypeLabel()).' worker',
            default => null,
        };
    }

    /** The earliest handover date: the day it was approved. */
    public function earliestHandoverDate(): Carbon
    {
        return ($this->approvalRequest?->decided_at ?? $this->submitted_at)->copy()->startOfDay();
    }

    /**
     * Move the workers to the receiving contractor on $on. Each worker's current employment ends that day and
     * one with the receiving contractor starts, linked to this transfer. Any outsource contract a worker was on
     * ends early that day; outsourced workers going to a contractor start on this transfer's contract. A worker
     * returned to CLAB with an expired work permit becomes Permit Expired (Hired otherwise stays). Both contractors'
     * worker counts follow.
     */
    public function handOver(Carbon $on, string $by): void
    {
        DB::transaction(function () use ($on, $by) {
            // Outsourced workers are on the contract until it ends, when they go back to CLAB.
            $contractEnd = $this->needsContract() ? self::contractEnd($on, $this->contractMonths()) : null;
            $leaving = $this->isReturn() ? "Returned to CLAB by {$this->reference_no}." : "Transferred to {$this->toContractor->name} by {$this->reference_no}.";

            foreach ($this->workers as $worker) {
                $worker->currentEmployment?->update(['ended_at' => $on]);
                $worker->employments()->create(['contractor_id' => $this->to_contractor_id, 'local_transfer_id' => $this->id, 'started_at' => $on]);
                WorkerContract::endFor($worker, $on, $leaving);
                $worker->update(['contractor_id' => $this->to_contractor_id] + match (true) {
                    $contractEnd !== null => ['contract_expires_at' => $contractEnd],
                    $this->isReturn() => ['contract_expires_at' => null],
                    default => [],
                });
                if ($this->isReturn() && $worker->permit_expires_at?->lt($on) && $worker->substatus !== 'Permit Expired') {
                    $worker->changeSubstatus('Permit Expired', "Returned to CLAB by {$this->reference_no} with the work permit expired.", $by);
                }
            }

            if ($contractEnd) {
                WorkerContract::startFor($this->workers, $this->to_contractor_id, $on, $this->contractMonths(), ['local_transfer_id' => $this->id], $by);
            }

            foreach ([$this->fromContractor, $this->toContractor] as $contractor) {
                $contractor->update(['workers' => $contractor->workerRecords()->count()]);
            }

            // An outsource contract runs from the handover date.
            $contract = $contractEnd ? ['contract_starts_at' => $on, 'contract_ends_at' => $contractEnd] : [];
            $this->update(['status' => 'completed', 'completed_at' => $on, 'completed_by' => $by, 'workers_count' => $this->workers->count()] + $contract);
            $this->closeOff($by, $this->endingRemark());
        });
    }

    // ----- Outsource contract -----

    /** Staff generate the contract once an outsource transfer to a contractor is approved, before the handover. */
    public function canGenerateContract(): bool
    {
        return $this->needsContract() && $this->status === 'approved';
    }

    public function hasContract(): bool
    {
        return $this->contract_generated_at !== null;
    }

    /** How long the contract runs: usually 12 months. */
    public function contractMonths(): int
    {
        return $this->contract_months ?? OutsourceContract::MONTHS;
    }

    /** "1 year", "6 months". */
    public function contractPeriodLabel(): string
    {
        return OutsourceContract::periodLabel($this->contractMonths());
    }

    /** The last day of a contract starting on $start and running $months months (usually a year), less a day. */
    public static function contractEnd(Carbon $start, int $months = OutsourceContract::MONTHS): Carbon
    {
        return OutsourceContract::end($start, $months);
    }

    /** Record the contract, planned to start on $startsOn for $months months (the handover date sets the final dates). */
    public function generateContract(Carbon $startsOn, string $by, int $months = OutsourceContract::MONTHS): void
    {
        $this->update([
            'contract_months' => $months,
            'contract_starts_at' => $startsOn,
            'contract_ends_at' => self::contractEnd($startsOn, $months),
            'contract_generated_at' => now(),
            'contract_generated_by' => $by,
        ]);
    }

    /**
     * Outsourced workers still on this contract: handed over, still active with the receiving contractor, not moved there
     * again since, and on no later contract, as an outsource renewal gives them. One already ended when this contract
     * began is not later: made ahead by a renewal, before the worker moved here.
     *
     * @return Collection<int, Worker>
     */
    public function workersOnContract(): Collection
    {
        if (! $this->needsContract() || $this->status !== 'completed') {
            return new Collection;
        }

        return $this->workers->filter(fn (Worker $worker) => $worker->contractor_id === $this->to_contractor_id && $worker->status === 'active'
            && ! $worker->currentEmployment?->started_at->gt($this->contract_starts_at)
            && ! $worker->contracts->contains(fn (WorkerContract $contract) => $this->contract_starts_at?->lt($contract->starts_at)
                && ($contract->ended_at === null || $contract->ended_at->gt($this->contract_starts_at))))->values();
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

    /** Outsource transfers with workers due back with CLAB within 60 days, or overdue, and still on its contract (workersOnContract()). */
    public function scopeDueBackToClab(Builder $query): Builder
    {
        return $query->where('local_transfers.worker_type', 'outsource')
            ->where('local_transfers.status', 'completed')
            ->whereDate('local_transfers.contract_ends_at', '<=', today()->addDays(60))
            ->whereHas('workers', fn ($q) => $q->whereColumn('workers.contractor_id', 'local_transfers.to_contractor_id')->where('workers.status', 'active')
                ->whereDoesntHave('currentEmployment', fn ($moved) => $moved->whereColumn('worker_employments.started_at', '>', 'local_transfers.contract_starts_at'))
                ->whereDoesntHave('contracts', fn ($later) => $later->whereColumn('worker_contracts.starts_at', '>', 'local_transfers.contract_starts_at')
                    ->where(fn ($q) => $q->whereNull('worker_contracts.ended_at')->orWhereColumn('worker_contracts.ended_at', '>', 'local_transfers.contract_starts_at'))));
    }

    /**
     * Called off before the handover (ticked as done), a draft too. A request not yet decided is withdrawn. False if it
     * can't be any more: handed over, rejected or cancelled meanwhile by someone else.
     */
    public function cancel(string $reason, string $by): bool
    {
        $cancelled = ApprovalRequest::locking($this, function (self $transfer) use ($reason, $by): bool {
            if (! $transfer->canCancel()) {
                return false;
            }
            $transfer->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $by, 'cancel_reason' => $reason]);
            ApprovalRequest::withdrawFor($transfer);
            $transfer->closeOff($by, $transfer->endingRemark());

            return true;
        });
        $this->refresh();

        return $cancelled;
    }

    /**
     * The tracking log on the transfer's page, newest first: its steps (activity(), read from the transfer, never kept twice)
     * as SKIM's entries, among the staff's remarks and notes and SKIM's note of each document (logs). A step kept by its
     * date alone, such as the handover, stays after the step before it on that day. Needs what activity() needs, and logs.
     *
     * @return SupportCollection<int, LocalTransferLog>
     */
    public function trackingLog(): SupportCollection
    {
        $previous = null;
        $steps = collect($this->activity())->map(function (array $event) use (&$previous): array {
            $previous = $previous?->gt($event['at']) ? $previous : $event['at'];
            $step = (new LocalTransferLog)->forceFill([
                'kind' => 'event',
                'logged_at' => $event['at'],
                'attend_by' => $event['by'] ?? '—',
                'remarks' => $event['label'].($event['text'] ? ': '.$event['text'] : '.'),
            ]);
            $step->timed = $event['timed'];

            return ['at' => $previous, 'entry' => $step];
        });
        $logs = $this->logs->reverse()->map(fn (LocalTransferLog $log): array => ['at' => $log->logged_at, 'entry' => $log]);

        // Oldest first, reversed, then sorted: of two at the same moment, the later one stays first
        return $steps->concat($logs)->reverse()->sortByDesc(fn (array $row): int => $row['at']->getTimestamp())->pluck('entry')->values();
    }

    /**
     * What has happened to the transfer, oldest first: the request, each decision on it in every round it was sent in,
     * the contract (outsource), then handed over or cancelled. Needs requestedBy, fromContractor, toContractor,
     * approvalRequests.steps and doneMarks loaded.
     *
     * @return array<int, array{type: string, at: Carbon, timed: bool, by: ?string, text: ?string, label: string, icon: string, color: string, step: int, transfer: LocalTransfer}>
     */
    public function activity(): array
    {
        $first = $this->approvalRequests->first();
        $requestedAt = $first?->requested_at ?? ($this->requested_by_id !== null ? $this->created_at : null);
        $events = [[
            'type' => 'requested',
            'at' => $requestedAt ?? $this->submitted_at,
            'timed' => $requestedAt !== null,
            'by' => $this->requested_by_name ?? $this->requestedBy?->name ?? $first?->requesterName(),
            'text' => $this->workersLabel().($this->reason ? ' · '.$this->reason : ''),
        ]];

        foreach ($this->approvalRequests as $request) {
            if (! $request->is($first)) {
                $events[] = ['type' => 'sent_again', 'at' => $request->requested_at, 'timed' => true, 'by' => $request->requesterName(), 'text' => null];
            }

            foreach ($request->steps->filter->isDecided() as $step) {
                // Its last step approved is the transfer approved; one before it goes by its own name
                $done = $step->outcome === 'approved' && ! $step->is($request->steps->last());
                $events[] = ['type' => $done ? 'verified' : $step->outcome, 'at' => $step->decided_at, 'timed' => true, 'by' => $step->deciderLabel(), 'text' => $step->note]
                    + ($done ? ['label' => $step->name] : []);
            }

            if ($request->status === 'taken_back') {
                $events[] = ['type' => 'taken_back', 'at' => $request->decided_at, 'timed' => true, 'by' => $request->decided_by_name, 'text' => null];
            }
        }

        if ($this->contract_generated_at) {
            $events[] = ['type' => 'contract', 'at' => $this->contract_generated_at, 'timed' => true, 'by' => $this->contract_generated_by, 'text' => "{$this->contractPeriodLabel()} with {$this->toContractor->name}"];
        }

        if ($this->status === 'completed') {
            $events[] = ['type' => 'transferred', 'at' => $this->completed_at, 'timed' => false, 'by' => $this->completed_by, 'text' => $this->isReturn() ? "{$this->workersLabel()} returned to CLAB." : "{$this->workersLabel()} moved."];
        } elseif ($this->status === 'cancelled') {
            $events[] = ['type' => 'cancelled', 'at' => $this->cancelled_at, 'timed' => true, 'by' => $this->cancelled_by, 'text' => $this->cancel_reason];
        }

        foreach ($this->doneMarks->reverse() as $mark) {
            $events[] = ['type' => $mark->action, 'at' => $mark->created_at, 'timed' => true, 'by' => $mark->by, 'text' => $mark->note];
        }

        return array_map(fn (array $event) => $event + (self::EVENTS[$event['type']] ?? self::DONE_EVENTS[$event['type']]) + ['transfer' => $this], $events);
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

    /**
     * Every transfer's events as rows (transfer_id, type, day, time, step), built in the database so a page of the
     * activity can be read without loading every transfer. Sorting by day, time and step, newest first, gives the
     * order of eventSortKey(). Only $event's rows when it is an EVENTS key; a search matches the reference, either
     * contractor, the person and the event's note. Each kind of event joins only the tables it reads: the first
     * approval request for when it was asked for, the rounds' steps for the decisions, the contractors only to search.
     */
    public static function eventRows(string $event = '', string $term = ''): QueryBuilder
    {
        $firstRequests = ApprovalRequest::where('subject_type', 'local_transfer')->selectRaw('subject_id, min(id) as id')->groupBy('subject_id')->toBase();
        $searching = $term !== '';

        $branch = function (string $type, string $day, string $time, int $step, array $searchable, ?callable $joins = null) use ($term, $searching): QueryBuilder {
            $query = DB::table('local_transfers as t')
                ->when($joins !== null, fn (QueryBuilder $q) => $joins($q))
                ->selectRaw("t.id as transfer_id, {$type} as type, date({$day}) as day, {$time} as time, {$step} as step");

            if ($searching) {
                $query->join('contractors as fc', 'fc.id', '=', 't.from_contractor_id')
                    ->join('contractors as tc', 'tc.id', '=', 't.to_contractor_id')
                    ->where(fn (QueryBuilder $q) => collect(['t.reference_no', 'fc.name', 'tc.name', ...$searchable])
                        ->each(fn (string $column) => $q->orWhere($column, 'like', "%{$term}%")));
            }

            return $query;
        };

        $first = fn (QueryBuilder $q) => $q->leftJoinSub($firstRequests, 'first', 'first.subject_id', '=', 't.id')->leftJoin('approval_requests as ar', 'ar.id', '=', 'first.id');
        $later = fn (QueryBuilder $q) => $q->joinSub($firstRequests, 'first', 'first.subject_id', '=', 't.id')
            ->join('approval_requests as ar', fn ($on) => $on->on('ar.subject_id', '=', 't.id')->on('ar.id', '>', 'first.id')->where('ar.subject_type', 'local_transfer'));
        $requests = fn (QueryBuilder $q) => $q->join('approval_requests as ar', fn ($on) => $on->on('ar.subject_id', '=', 't.id')->where('ar.subject_type', 'local_transfer'));
        $steps = fn (QueryBuilder $q) => $q->join('approval_request_steps as s', fn ($on) => $on->on('s.subject_id', '=', 't.id')->where('s.subject_type', 'local_transfer')->whereNotNull('s.approval_request_id'));

        // As activity(): when it was first sent, or for one with no request on record, made
        $requestedAt = 'coalesce(ar.requested_at, case when t.requested_by_id is not null then t.created_at end)';
        // Its last step approved is the transfer approved; one before it, a step done
        $hasLater = 'exists (select 1 from approval_request_steps as l where l.approval_request_id = s.approval_request_id and l.sort > s.sort)';

        $branches = [
            'requested' => fn () => $branch("'requested'", "coalesce({$requestedAt}, t.submitted_at)",
                "coalesce(time({$requestedAt}), time('00:00:00'))", 1, ['t.requested_by_name', 'ar.requested_by_name', 't.reason'], $first),
            'sent_again' => fn () => $branch("'sent_again'", 'ar.requested_at', 'time(ar.requested_at)', 1, ['ar.requested_by_name'], $later),
            'verified' => fn () => $branch("'verified'", 's.decided_at', 'time(s.decided_at)', 2, ['s.decided_by_name', 's.on_behalf_of_name', 's.note'], $steps)
                ->where('s.outcome', 'approved')->whereRaw($hasLater),
            'approved' => fn () => $branch("'approved'", 's.decided_at', 'time(s.decided_at)', 3, ['s.decided_by_name', 's.on_behalf_of_name', 's.note'], $steps)
                ->where('s.outcome', 'approved')->whereRaw("not {$hasLater}"),
            'returned' => fn () => $branch("'returned'", 's.decided_at', 'time(s.decided_at)', 3, ['s.decided_by_name', 's.on_behalf_of_name', 's.note'], $steps)
                ->where('s.outcome', 'returned'),
            'rejected' => fn () => $branch("'rejected'", 's.decided_at', 'time(s.decided_at)', 3, ['s.decided_by_name', 's.on_behalf_of_name', 's.note'], $steps)
                ->where('s.outcome', 'rejected'),
            'taken_back' => fn () => $branch("'taken_back'", 'ar.decided_at', 'time(ar.decided_at)', 3, ['ar.decided_by_name'], $requests)
                ->where('ar.status', 'taken_back'),
            'contract' => fn () => $branch("'contract'", 't.contract_generated_at', 'time(t.contract_generated_at)', 4, ['t.contract_generated_by'])
                ->whereNotNull('t.contract_generated_at'),
            'transferred' => fn () => $branch("'transferred'", 't.completed_at', "time('23:59:59')", 5, ['t.completed_by'])
                ->where('t.status', 'completed'),
            'cancelled' => fn () => $branch("'cancelled'", 't.cancelled_at', 'time(t.cancelled_at)', 5, ['t.cancelled_by', 't.cancel_reason'])
                ->where('t.status', 'cancelled'),
        ];

        return collect(isset($branches[$event]) ? [$branches[$event]] : $branches)->map(fn (callable $rows) => $rows())
            ->reduce(fn (?QueryBuilder $union, QueryBuilder $query) => $union ? $union->unionAll($query) : $query);
    }
}
