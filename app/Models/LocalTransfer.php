<?php

namespace App\Models;

use App\Models\Concerns\CanBeMarkedDone;
use App\Models\Concerns\HasOperationStages;
use App\Models\Concerns\HasTags;
use App\Notifications\LocalTransferNotice;
use App\Support\OutsourceContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification as Notifier;

/**
 * Local transfer: moving workers from one CLAB contractor to another. Staff request it, HOU Operation verify it on
 * its page, then the CEO approves it (ApprovalRequest, APPROVAL_STEPS); either may reject it, which ends it. Then staff
 * do the handover: each worker's employment with the sending contractor ends and one with the receiving contractor
 * starts. Staff may cancel it until then.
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
    use CanBeMarkedDone, HasOperationStages, HasTags;

    protected $guarded = [];

    /** The module (User::MODULES) whose staff do the approval step. */
    public const MODULE = 'local-transfer';

    /**
     * The approval of a requested transfer, in order: approval_step is the one waiting. position: the staff position
     * whose step it is (User::POSITIONS); the CEO's step is an ApprovalRequest, decided by the CEO in Notifications.
     */
    public const APPROVAL_STEPS = [
        'hou_verified' => ['label' => 'Verified by HOU Operation', 'holder' => 'HOU Operation', 'position' => 'hou_operation', 'action' => 'Verify'],
        'ceo_approved' => ['label' => 'Approved by CEO', 'holder' => 'the CEO', 'position' => null, 'action' => 'Approve'],
    ];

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
        'verified' => ['label' => 'Verified by HOU Operation', 'icon' => 'user-check', 'color' => 'sky', 'step' => 2],
        'approved' => ['label' => 'Approved', 'icon' => 'circle-check', 'color' => 'blue', 'step' => 3],
        'rejected' => ['label' => 'Rejected', 'icon' => 'circle-x', 'color' => 'red', 'step' => 3],
        'contract' => ['label' => 'Contract generated', 'icon' => 'file-text', 'color' => 'sky', 'step' => 4],
        'transferred' => ['label' => 'Transferred', 'icon' => 'handshake', 'color' => 'green', 'step' => 5],
        'cancelled' => ['label' => 'Cancelled', 'icon' => 'undo-2', 'color' => 'zinc', 'step' => 5],
    ];

    /** Marked as done for audit, or undone by a Super Admin (CanBeMarkedDone): on the transfer's own Activity tab. */
    /** Transferred, rejected or cancelled: the end of it, which ticks it as done (CanBeMarkedDone). */
    public const ENDED_STAGES = ['completed', 'rejected', 'cancelled'];

    private const DONE_EVENTS = [
        'done' => ['label' => 'Marked as done', 'icon' => 'lock', 'color' => 'green', 'step' => 6],
        'undone' => ['label' => 'Done undone', 'icon' => 'lock-open', 'color' => 'amber', 'step' => 6],
    ];

    protected function casts(): array
    {
        return [
            'submitted_at' => 'date', 'completed_at' => 'date', 'cancelled_at' => 'datetime', 'hou_at' => 'datetime',
            'contract_starts_at' => 'date', 'contract_ends_at' => 'date', 'contract_generated_at' => 'datetime',
        ];
    }

    public function approvalRequest(): MorphOne
    {
        return $this->morphOne(ApprovalRequest::class, 'subject')->latestOfMany();
    }

    /** Who asked for it: the CEO's decision goes back to them. */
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

    // ----- Approval: HOU Operation, then the CEO -----

    /** While requested, who it is waiting for: "Waiting for HOU Operation", "Waiting for the CEO". */
    public function stageLabel(): string
    {
        if ($this->status === 'requested' && isset(self::APPROVAL_STEPS[$this->approval_step])) {
            return 'Waiting for '.self::APPROVAL_STEPS[$this->approval_step]['holder'];
        }

        return static::STAGES[$this->status]['label'] ?? ucfirst($this->status);
    }

    /** HOU Operation's step is waiting. */
    public function isWaitingForHou(): bool
    {
        return $this->status === 'requested' && $this->approval_step === 'hou_verified';
    }

    /** Whether $user can verify or reject it now: HOU Operation (who may change Local Transfer, not view only), or Super Admin. */
    public function canActOnStep(User $user): bool
    {
        return $this->isWaitingForHou()
            && ($user->isSuperAdmin() || ($user->position === 'hou_operation' && $user->canEdit(self::MODULE)));
    }

    /** Transfers waiting for $user's step. */
    public function scopeWaitingFor(Builder $query, User $user): Builder
    {
        $mine = $user->isSuperAdmin() || ($user->position === 'hou_operation' && $user->canEdit(self::MODULE));

        return $query->where('local_transfers.status', 'requested')->where('local_transfers.approval_step', 'hou_verified')
            ->when(! $mine, fn (Builder $q) => $q->whereRaw('1 = 0'));
    }

    /** Just asked for: HOU Operation are told it is waiting for them. */
    public function sendToHou(User $by): void
    {
        $users = User::inPosition('hou_operation', self::MODULE)->whereKeyNot($by->id)->get();
        Notifier::send($users, new LocalTransferNotice($this, "Transfer {$this->reference_no} is waiting for you: verify it",
            $this->summaryLine().' Requested by '.$by->name.'.'));
    }

    /** HOU Operation verified it: on to the CEO, asked on behalf of whoever requested it. */
    public function verify(User $by, ?string $note = null): void
    {
        abort_unless($this->canActOnStep($by), 403);

        DB::transaction(fn () => $this->recordHou('verified', $by, $note, ['approval_step' => 'ceo_approved']));

        $this->closeNotices();
        ApprovalRequest::submit($this, $this->requestedBy ?? $by);
    }

    /** HOU Operation rejected it: it ends here (ticked as done), and whoever requested it is told why. */
    public function rejectAtStep(User $by, string $reason): void
    {
        abort_unless($this->canActOnStep($by), 403);

        DB::transaction(function () use ($by, $reason) {
            $this->recordHou('rejected', $by, $reason, ['status' => 'rejected', 'approval_step' => null]);
            $this->closeOff($by, $this->endingRemark());
        });

        $this->closeNotices();
        if ($this->requestedBy && ! $this->requestedBy->is($by)) {
            $this->requestedBy->notify(new LocalTransferNotice($this, "Transfer {$this->reference_no} rejected by HOU Operation",
                'Rejected by '.$by->name.': '.trim($reason), 'red'));
        }
    }

    /** The CEO decided (called by ApprovalRequest, before the request records it). A rejection ends it: ticked as done. */
    public function ceoDecided(User $by, string $status, ?string $note): void
    {
        $this->update(['status' => $status, 'approval_step' => null]);
        if ($status === 'rejected') {
            $this->closeOff($by, $this->endingRemark($note));
        }
    }

    /**
     * The Approval tab: each step in order and where it stands, as on VDR and Renewal. A transfer asked for before HOU
     * Operation verified transfers has no HOU step on record. Needs approvalRequest.decider.
     *
     * @return array<string, array{label: string, status: string, color: string, by: ?string, at: ?Carbon, comment: ?string}>
     */
    public function approvalRows(): array
    {
        $request = $this->approvalRequest;
        $ended = in_array($this->status, ['rejected', 'cancelled'], true);
        $pastHou = $request !== null || in_array($this->status, ['approved', 'completed'], true);
        $cancelledAtHou = $this->status === 'cancelled' && $this->hou_outcome === null && ! $pastHou;

        [$houStatus, $houColor] = match (true) {
            $this->hou_outcome === 'verified' => ['Done', 'green'],
            $this->hou_outcome === 'rejected' => ['Rejected', 'red'],
            $this->isWaitingForHou() => ['Waiting', 'amber'],
            $cancelledAtHou => ['Cancelled', 'zinc'],
            $pastHou => ['Not on record', 'zinc'],
            $ended => ['Not reached', 'zinc'],
            default => ['Not yet', 'zinc'],
        };

        [$ceoStatus, $ceoColor] = match (true) {
            $request?->status === 'approved' => ['Done', 'green'],
            $request?->status === 'rejected' => ['Rejected', 'red'],
            $request?->status === 'pending' => ['Waiting', 'amber'],
            $request?->status === 'withdrawn' => ['Cancelled', 'zinc'],
            $request === null && $pastHou => ['Not on record', 'zinc'],
            $ended => ['Not reached', 'zinc'],
            default => ['Not yet', 'zinc'],
        };
        $ceoDecided = in_array($request?->status, ['approved', 'rejected'], true);

        return [
            'hou_verified' => [
                'label' => self::APPROVAL_STEPS['hou_verified']['label'], 'status' => $houStatus, 'color' => $houColor,
                'by' => $this->hou_by ?? ($houStatus === 'Waiting' ? 'HOU Operation' : null),
                'at' => $this->hou_at,
                'comment' => $this->hou_note ?? ($houStatus === 'Not on record' && $request ? 'Sent for approval before this step was added.' : null),
            ],
            'ceo_approved' => [
                'label' => self::APPROVAL_STEPS['ceo_approved']['label'], 'status' => $ceoStatus, 'color' => $ceoColor,
                'by' => $ceoDecided ? ($request->decider?->name ?? 'The CEO') : ($ceoStatus === 'Waiting' ? 'The CEO' : null),
                'at' => $ceoDecided ? $request->decided_at : null,
                'comment' => $ceoDecided ? $request->decision_note : null,
            ],
        ];
    }

    /** "2 normal workers from Bina Jaya Sdn. Bhd. to Mega Bina Sdn. Bhd." Needs fromContractor and toContractor. */
    public function summaryLine(): string
    {
        return $this->workersLabel().' ('.mb_strtolower($this->workerTypeLabel()).') from '.$this->fromContractor->name.' to '.$this->toContractor->name.'.';
    }

    private function recordHou(string $outcome, User $by, ?string $note, array $changes): void
    {
        $this->update($changes + [
            'hou_outcome' => $outcome, 'hou_user_id' => $by->id, 'hou_by' => $by->name, 'hou_at' => now(), 'hou_note' => trim((string) $note) ?: null,
        ]);
    }

    /** Once HOU Operation act, or it is cancelled, the notices that it was waiting for them are done with. */
    private function closeNotices(): void
    {
        DatabaseNotification::query()->where('type', LocalTransferNotice::class)->where('data->local_transfer_id', $this->id)
            ->whereNull('read_at')->update(['read_at' => now()]);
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
            $this->hou_outcome === 'rejected' => ['by' => User::find($this->hou_user_id) ?? $this->hou_by, 'at' => $this->hou_at],
            default => ['by' => $request?->decider, 'at' => $request?->decided_at],
        } + ['remark' => $this->endingRemark()];
    }

    /** What the step that ended it said, for its done mark. $ceoNote: the CEO's note, while the request is being decided. */
    private function endingRemark(?string $ceoNote = null): string
    {
        $ceoNote ??= $this->approvalRequest?->decision_note;

        return match (true) {
            $this->status === 'completed' => $this->workersLabel().($this->isReturn() ? ' returned to CLAB.' : str(" handed over to {$this->toContractor->name}")->finish('.')),
            $this->status === 'cancelled' => "Cancelled: {$this->cancel_reason}",
            $this->hou_outcome === 'rejected' => "Rejected by HOU Operation: {$this->hou_note}",
            default => 'Rejected by the CEO'.($ceoNote ? ": {$ceoNote}" : '.'),
        };
    }

    /** Waiting for HOU Operation or the CEO, or approved and waiting for handover. */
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
            if ($worker->contractor_id !== $this->from_contractor_id) {
                return "{$worker->name} is no longer with the sending contractor.";
            }
            if ($worker->status !== 'active') {
                return "{$worker->name} is no longer active.";
            }
            if ($worker->type !== $this->worker_type) {
                return "{$worker->name} is no longer a ".mb_strtolower($this->workerTypeLabel()).' worker.';
            }
            if (! $this->isReturn() && $worker->workLimitTone() === 'over') {
                return "{$worker->name} is past the 13-year limit and can only go back to CLAB.";
            }
        }

        return null;
    }

    /** The earliest handover date: the day the CEO approved it. */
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
                WorkerContract::startFor($this->workers, $this->to_contractor_id, $this->contract_no, $on, $this->contractMonths(), ['local_transfer_id' => $this->id], $by);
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

    /** Staff generate the contract once the CEO approves an outsource transfer to a contractor, before the handover. */
    public function canGenerateContract(): bool
    {
        return $this->needsContract() && $this->status === 'approved';
    }

    public function hasContract(): bool
    {
        return $this->contract_no !== null;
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

    /** "OSC-2612-00004": the next contract number for the month, shared with VDR batches' contracts. */
    public static function nextContractNo(?Carbon $on = null): string
    {
        return OutsourceContract::nextNo($on);
    }

    /** Record the contract, planned to start on $startsOn for $months months (the handover date sets the final dates). */
    public function generateContract(Carbon $startsOn, string $by, int $months = OutsourceContract::MONTHS): void
    {
        $this->update([
            'contract_no' => $this->contract_no ?? self::nextContractNo(),
            'contract_months' => $months,
            'contract_starts_at' => $startsOn,
            'contract_ends_at' => self::contractEnd($startsOn, $months),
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
        if (! $this->needsContract() || $this->status !== 'completed') {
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

    /** Called off before the handover (ticked as done). A request still waiting for the CEO is withdrawn. */
    public function cancel(string $reason, string $by): void
    {
        DB::transaction(function () use ($reason, $by) {
            $this->update(['status' => 'cancelled', 'approval_step' => null, 'cancelled_at' => now(), 'cancelled_by' => $by, 'cancel_reason' => $reason]);
            $this->approvalRequest?->withdraw();
            $this->closeOff($by, $this->endingRemark());
        });
        $this->closeNotices();
    }

    /**
     * What has happened to the transfer, oldest first: the request, HOU Operation's step, the CEO's decision, the
     * contract (outsource), then handed over or cancelled. Needs requestedBy, fromContractor, toContractor and
     * approvalRequest (with requester and decider) loaded.
     *
     * @return array<int, array{type: string, at: Carbon, timed: bool, by: ?string, text: ?string, label: string, icon: string, color: string, step: int, transfer: LocalTransfer}>
     */
    public function activity(): array
    {
        $request = $this->approvalRequest;
        // Asked for before HOU Operation had a step: the request to Management was sent there and then.
        $requestedAt = match (true) {
            $request && $this->hou_outcome === null => $request->requested_at,
            $this->requested_by_id !== null => $this->created_at,
            default => null,
        };
        $events = [[
            'type' => 'requested',
            'at' => $requestedAt ?? $this->submitted_at,
            'timed' => $requestedAt !== null,
            'by' => $this->requestedBy?->name ?? $request?->requester?->name,
            'text' => $this->workersLabel().($this->reason ? ' · '.$this->reason : ''),
        ]];

        if ($this->hou_outcome) {
            $events[] = ['type' => $this->hou_outcome, 'at' => $this->hou_at, 'timed' => true, 'by' => $this->hou_by, 'text' => $this->hou_note];
        }

        if ($request && in_array($request->status, ['approved', 'rejected'], true)) {
            $events[] = ['type' => $request->status, 'at' => $request->decided_at, 'timed' => true, 'by' => $request->decider?->name, 'text' => $request->decision_note];
        }

        if ($this->contract_generated_at) {
            $events[] = ['type' => 'contract', 'at' => $this->contract_generated_at, 'timed' => true, 'by' => $this->contract_generated_by, 'text' => "{$this->contract_no}, {$this->contractPeriodLabel()} with {$this->toContractor->name}"];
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
     * contractor, the person and the event's note. Each kind of event joins only the tables it reads: the latest
     * approval request for the request and the decision, the contractors and people only to search them.
     */
    public static function eventRows(string $event = '', string $term = ''): QueryBuilder
    {
        $latestRequests = ApprovalRequest::where('subject_type', 'local_transfer')
            ->selectRaw('subject_id, max(id) as id')->groupBy('subject_id')->toBase();
        $searching = $term !== '';

        $branch = function (string $type, string $day, string $time, int $step, array $searchable, bool $fromRequest = false) use ($latestRequests, $term, $searching): QueryBuilder {
            $query = DB::table('local_transfers as t')
                ->when($fromRequest, fn (QueryBuilder $q) => $q
                    ->leftJoinSub($latestRequests, 'latest', 'latest.subject_id', '=', 't.id')
                    ->leftJoin('approval_requests as ar', 'ar.id', '=', 'latest.id'))
                ->selectRaw("t.id as transfer_id, {$type} as type, date({$day}) as day, {$time} as time, {$step} as step");

            if ($searching) {
                $query->join('contractors as fc', 'fc.id', '=', 't.from_contractor_id')
                    ->join('contractors as tc', 'tc.id', '=', 't.to_contractor_id')
                    ->where(fn (QueryBuilder $q) => collect(['t.reference_no', 'fc.name', 'tc.name', ...$searchable])
                        ->each(fn (string $column) => $q->orWhere($column, 'like', "%{$term}%")));
            }

            return $query;
        };

        // As activity(): asked for before HOU Operation had a step, the request to Management was sent there and then.
        $requestedAt = 'case when ar.id is not null and t.hou_outcome is null then ar.requested_at when t.requested_by_id is not null then t.created_at end';

        $branches = [
            'requested' => fn () => $branch("'requested'", "coalesce({$requestedAt}, t.submitted_at)",
                "coalesce(time({$requestedAt}), time('00:00:00'))", 1, ['requester.name', 't.reason'], fromRequest: true)
                ->when($searching, fn (QueryBuilder $q) => $q->leftJoin('users as requester', 'requester.id', '=', DB::raw('coalesce(t.requested_by_id, ar.requested_by)'))),
            'hou' => fn () => $branch('t.hou_outcome', 't.hou_at', 'time(t.hou_at)', 2, ['t.hou_by', 't.hou_note'])
                ->whereIn('t.hou_outcome', in_array($event, ['verified', 'rejected'], true) ? [$event] : ['verified', 'rejected']),
            'decided' => fn () => $branch('ar.status', 'ar.decided_at', 'time(ar.decided_at)', 3, ['decider.name', 'ar.decision_note'], fromRequest: true)
                ->when($searching, fn (QueryBuilder $q) => $q->leftJoin('users as decider', 'decider.id', '=', 'ar.decided_by'))
                ->whereIn('ar.status', in_array($event, ['approved', 'rejected'], true) ? [$event] : ['approved', 'rejected']),
            'contract' => fn () => $branch("'contract'", 't.contract_generated_at', 'time(t.contract_generated_at)', 4, ['t.contract_generated_by', 't.contract_no'])
                ->whereNotNull('t.contract_generated_at'),
            'transferred' => fn () => $branch("'transferred'", 't.completed_at', "time('23:59:59')", 5, ['t.completed_by'])
                ->where('t.status', 'completed'),
            'cancelled' => fn () => $branch("'cancelled'", 't.cancelled_at', 'time(t.cancelled_at)', 5, ['t.cancelled_by', 't.cancel_reason'])
                ->where('t.status', 'cancelled'),
        ];

        $wanted = match (true) {
            ! isset(self::EVENTS[$event]) => array_keys($branches),
            $event === 'approved' => ['decided'],
            $event === 'verified' => ['hou'],
            $event === 'rejected' => ['hou', 'decided'],
            default => [$event],
        };

        return collect($wanted)->map(fn (string $key) => $branches[$key]())
            ->reduce(fn (?QueryBuilder $union, QueryBuilder $query) => $union ? $union->unionAll($query) : $query);
    }
}
