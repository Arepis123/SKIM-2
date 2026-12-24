<?php

namespace App\Models;

use App\Models\Concerns\CanBeMarkedDone;
use App\Models\Concerns\GoesForApproval;
use App\Models\Concerns\HasPaymentAdvices;
use App\Notifications\VdrBatchNotice;
use App\Support\AdvisedWork;
use App\Support\OutsourceContract;
use App\Support\StatusLists;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use LogicException;

/**
 * A VDR batch: one application for a group of workers from one country, under a workorder's quota.
 * A batch starts as a draft, where staff can still add or take out workers. Two statuses are then ticked on its page
 * (TICKS), each by its status list's members: Received, from when its workers no longer change, and Processed, whose
 * ticker is its person in charge. Processed sends it for approval: it goes through the VDR batch steps in Configuration >
 * Approval Steps, each decided in Notifications (ApprovalRequest). An approver may return it for correction, and whoever
 * ticked Processed may take it back: it is a draft again with neither ticked, and ticking both again sends it for a new
 * round from the first step.
 * Once approved it is submitted to FWCMS under one of CLAB's quotas (each worker uses a place in it too), the
 * Calling Visa is approved, the workers arrive (or do not: PTM), are handed over to the contractor (becoming
 * workers in Labour) and get their work permits (PLKS). Until the workers arrive, staff can close the batch.
 * Batch numbers run across all workorders. A replacement batch replaces workers who did not turn up, and uses quota
 * places like any other batch.
 *
 * Outsource (the workorder's worker type): the workers who came go to the contractor on CLAB's contract (usually a year)
 * (OutsourceContract), as in an outsource local transfer. Staff generate it once the workers arrive and print it for
 * both parties to sign; the handover needs it. The year runs from the handover date, and the workers must be back
 * with CLAB when it ends.
 */
class VdrBatch extends Model
{
    use CanBeMarkedDone, GoesForApproval, HasPaymentAdvices;

    protected $guarded = [];

    /** The module it is in (User::MODULES). */
    public const MODULE = 'vdr';

    /** The first batch's running number. */
    private const FIRST_NO = 541;

    public const STAGES = [
        'draft' => ['label' => 'Draft', 'color' => 'zinc'],
        'received' => ['label' => 'Received', 'color' => 'yellow'],
        'in_approval' => ['label' => 'In approval', 'color' => 'amber'],
        'approved' => ['label' => 'Approved', 'color' => 'teal'],
        'submitted' => ['label' => 'Submitted to FWCMS', 'color' => 'blue'],
        'visa_approved' => ['label' => 'Calling Visa approved', 'color' => 'sky'],
        'arrived' => ['label' => 'Arrived', 'color' => 'violet'],
        'handed_over' => ['label' => 'Handed over', 'color' => 'indigo'],
        'completed' => ['label' => 'Completed', 'color' => 'green'],
        'rejected' => ['label' => 'Rejected by FWCMS', 'color' => 'red'],
        'closed' => ['label' => 'Closed', 'color' => 'zinc'],
    ];

    /**
     * The statuses ticked on the batch page before its approval, in order, by the stage each is ticked at: the status
     * (its list's members tick it: StatusLists), its name and its button.
     */
    public const TICKS = [
        'draft' => ['tick' => 'received', 'label' => 'Received by Operation', 'action' => 'Mark as received'],
        'received' => ['tick' => 'processed', 'label' => 'Processed by Operation Assistant', 'action' => 'Mark as processed'],
    ];

    /** Stages a batch ends in. */
    public const ENDED_STAGES = ['completed', 'rejected', 'closed'];

    /**
     * Once approved: what staff record next at each stage, in a modal on the batch page, or on a page of
     * its own ("page", a RecordStage stage) when every worker has an entry. 'text' is the one line shown; 'info' the
     * points behind it, in an Info tooltip.
     */
    public const NEXT_ACTIONS = [
        'approved' => ['action' => 'Submit to FWCMS', 'icon' => 'send', 'page' => 'fwcms',
            'text' => "Submit it to FWCMS under one of CLAB's quotas.",
            'info' => ["Record each worker's FWCMS reference."]],
        'submitted' => ['action' => 'Record Calling Visa', 'icon' => 'stamp', 'page' => 'calling-visa',
            'text' => "Record each worker's CV receipt once FWCMS approve the Calling Visa.",
            'info' => ['If FWCMS reject the batch, record that instead.']],
        'visa_approved' => ['action' => 'Record arrival', 'icon' => 'plane-landing', 'modal' => 'batch-arrival',
            'text' => 'On the arrival date, record who came.',
            'info' => ['A worker who did not turn up is PTM, and the place stays used.']],
        'arrived' => ['action' => 'Hand over', 'icon' => 'handshake', 'modal' => 'batch-handover',
            'text' => 'Hand the workers over to the contractor.',
            'info' => ['They are added to Labour, and their work permits (PLKS) are applied for.']],
        'handed_over' => ['action' => 'Record PLKS', 'icon' => 'id-card', 'page' => 'plks',
            'text' => "Record each worker's work permit (PLKS) once Immigration issue it.",
            'info' => ['The batch is then complete.']],
    ];

    /** Stages a batch can be closed at: before its workers arrive (in approval, it is returned or taken back first). */
    public const CLOSABLE_STAGES = ['draft', 'received', 'approved', 'submitted', 'visa_approved'];

    /** Letters printed for a batch, each once the batch has got far enough (see hasLetter()). */
    public const LETTERS = [
        'lampiran-a' => ['label' => 'Lampiran A', 'icon' => 'file-text', 'description' => 'The workers applied for, for FWCMS'],
        'insurance' => ['label' => 'Insurance Purchase', 'icon' => 'shield-check', 'description' => "The workers' insurance, before they arrive"],
        'handover' => ['label' => 'Handover Letter', 'icon' => 'handshake', 'description' => 'Signed by CLAB and the contractor at handover'],
        'pengesahan' => ['label' => 'Surat Pengesahan', 'icon' => 'badge-check', 'description' => "Confirms the workers' placement, for their PLKS"],
        'contract' => ['label' => 'Outsource contract', 'icon' => 'file-text', 'description' => "CLAB's contract (usually a year) placing outsourced workers with the contractor"],
    ];

    /** An outsource batch's step before the handover, once its workers arrive (see nextAction()). */
    public const CONTRACT_ACTION = ['action' => 'Generate contract', 'icon' => 'file-text', 'modal' => 'batch-contract',
        'text' => "Generate CLAB's contract and print it for both parties to sign.",
        'info' => ["Outsource workers go to the contractor on CLAB's contract, usually for a year.", 'Then hand the workers over.']];

    /** CLAB branches that receive batches. */
    public const BRANCHES = ['KL' => 'Kuala Lumpur', 'JB' => 'Johor Bahru', 'PG' => 'Pulau Pinang', 'KTN' => 'Kuantan'];

    protected function casts(): array
    {
        return [
            'submitted_at' => 'date', 'replacement_at' => 'date', 'closed_at' => 'date', 'is_replacement' => 'boolean',
            'fwcms_submitted_at' => 'date', 'visa_approved_at' => 'date', 'arrived_at' => 'date', 'handed_over_at' => 'date',
            'completed_at' => 'date', 'rejected_at' => 'date',
            'received_at' => 'datetime', 'processed_at' => 'datetime', 'sent_back_at' => 'datetime',
            'contract_starts_at' => 'date', 'contract_ends_at' => 'date', 'contract_generated_at' => 'datetime',
        ];
    }

    public function workorder(): BelongsTo
    {
        return $this->belongsTo(VdrWorkorder::class, 'vdr_workorder_id');
    }

    public function workers(): HasMany
    {
        return $this->hasMany(VdrBatchWorker::class)->orderBy('id');
    }

    /** The CLAB quota the batch was submitted to FWCMS under. */
    public function clabQuota(): BelongsTo
    {
        return $this->belongsTo(VdrQuota::class, 'clab_quota_id');
    }

    /** The tracking log, newest first. */
    public function logs(): HasMany
    {
        return $this->hasMany(VdrLog::class)->latest('logged_at')->latest('id');
    }

    /** The batch's own documents (biodata, receipts, e-visa notes…), newest first. */
    public function documents(): HasMany
    {
        return $this->hasMany(VdrDocument::class)->latest('uploaded_at')->latest('id');
    }

    /** The batch number, as an approval request's reference ("VDR batch 569"). */
    protected function referenceNo(): Attribute
    {
        return Attribute::get(fn () => (string) $this->batch_no);
    }

    public static function nextBatchNo(): int
    {
        return max((static::max('batch_no') ?? 0) + 1, self::FIRST_NO);
    }

    public function scopeInProgress(Builder $query): Builder
    {
        return $query->whereNotIn('status', self::ENDED_STAGES);
    }

    /** For the Management dashboard (as the other operations): batches still being worked on. */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->inProgress();
    }

    /** Drafts that can be received as they stand (tickProblem): with workers, and a quota still valid. */
    public function scopeReadyToReceive(Builder $query): Builder
    {
        return $query->where($query->qualifyColumn('status'), 'draft')->whereHas('workers')
            ->whereHas('workorder.quota', fn (Builder $quota) => $quota->whereDate('expires_at', '>=', today()->toDateString()));
    }

    /** Batches waiting for a status $user ticks: drafts ready to be received, and received ones to be processed (TICKS). */
    public function scopeWaitingFor(Builder $query, User $user): Builder
    {
        $receives = StatusLists::allows('vdr.received', $user);
        $processes = StatusLists::allows('vdr.processed', $user);

        return $query->where(fn (Builder $q) => $q->whereRaw('1 = 0')
            ->when($receives, fn (Builder $q) => $q->orWhere(fn (Builder $q) => $q->readyToReceive()))
            ->when($processes, fn (Builder $q) => $q->orWhere($q->qualifyColumn('status'), 'received')));
    }

    /** Batches waiting at an approval step for $user to decide it, in Notifications. */
    public function scopeWaitingForDecisionBy(Builder $query, User $user): Builder
    {
        return $query->where($query->qualifyColumn('status'), 'in_approval')
            ->whereHas('approvalRequests', fn (Builder $request) => $request->waitingForDecisionBy($user));
    }

    /** @return list<string> the stages still being worked on, in order */
    public static function openStages(): array
    {
        return array_values(array_diff(array_keys(self::STAGES), self::ENDED_STAGES));
    }

    /** In approval, by the step it waits at: "Pending HOU Operation". */
    public function stageLabel(): string
    {
        $step = $this->status === 'in_approval' ? $this->approvalRequest?->currentStep() : null;

        return $step?->waitingLabel() ?? self::STAGES[$this->status]['label'] ?? ucfirst($this->status);
    }

    public function stageColor(): string
    {
        return self::STAGES[$this->status]['color'] ?? 'zinc';
    }

    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }

    /** Workers can be added or taken out only while the batch is a draft. */
    public function canChangeWorkers(): bool
    {
        return $this->isDraft();
    }

    public function branchLabel(): string
    {
        return self::BRANCHES[$this->branch] ?? $this->branch;
    }

    /** Apply for these candidates in this batch: each becomes a batch worker and uses a quota place. */
    public function addWorkers(iterable $biodata): void
    {
        foreach ($biodata as $candidate) {
            $this->workers()->create([
                'vdr_biodata_id' => $candidate->id,
                'name' => $candidate->name,
                'passport_no' => $candidate->passport_no,
                'nationality' => $candidate->nationality,
                'recruiter_id' => $candidate->recruiter_id,
                'biodata_type' => $candidate->type,
            ]);
        }
    }

    /**
     * The workorder's quota as it stood at this batch: approved, used by earlier batches, in this batch, and left after it.
     *
     * @return array{approved: int, before: int, this: int, left: int}
     */
    public function quotaSnapshot(): array
    {
        $approved = $this->workorder->quotaApproved();
        $before = VdrBatchWorker::whereHas('batch', fn ($q) => $q
            ->where('vdr_workorder_id', $this->vdr_workorder_id)
            ->where('batch_no', '<', $this->batch_no))->count();
        $inThisBatch = $this->workers->count();

        return ['approved' => $approved, 'before' => $before, 'this' => $inThisBatch, 'left' => max(0, $approved - $before - $inThisBatch)];
    }

    /**
     * How many workers came from each kind of biodata.
     *
     * @return array{own: int, clab: int}
     */
    public function biodataTypeCounts(): array
    {
        $counts = $this->workers->countBy('biodata_type');

        return ['own' => $counts['own'] ?? 0, 'clab' => $counts['clab'] ?? 0];
    }

    // ----- Once approved -----

    /** What staff record next, once it is approved (NEXT_ACTIONS), or null. */
    public function nextAction(): ?array
    {
        if ($this->status === 'arrived' && $this->workorder->isOutsource() && ! $this->hasContract()) {
            return self::CONTRACT_ACTION;
        }

        return self::NEXT_ACTIONS[$this->status] ?? null;
    }

    /** Submitted to FWCMS under a CLAB quota: each worker uses a place in it, and has their FWCMS reference. */
    public function submitToFwcms(User $by, VdrQuota $quota, array $references, CarbonInterface $on): void
    {
        abort_unless($this->status === 'approved', 400);
        abort_unless(VdrQuota::availableFor($this)->whereKey($quota->id)->exists(), 400);

        DB::transaction(function () use ($by, $quota, $references, $on) {
            foreach ($this->workers as $worker) {
                $worker->update(['fwcms_ref' => trim($references[$worker->id]), 'quota_approval_no' => $quota->approval_no]);
            }
            $this->update(['status' => 'submitted', 'clab_quota_id' => $quota->id, 'fwcms_submitted_at' => $on]);
            VdrLog::event($this, "Submitted to FWCMS under CLAB quota {$quota->approval_no}.", $by->name);
        });
    }

    /** FWCMS approved the Calling Visa: each worker's CV receipt. */
    public function recordVisa(User $by, array $receipts, CarbonInterface $on): void
    {
        abort_unless($this->status === 'submitted', 400);

        DB::transaction(function () use ($by, $receipts, $on) {
            foreach ($this->workers as $worker) {
                $worker->update(['cv_receipt_no' => trim($receipts[$worker->id])]);
            }
            $this->update(['status' => 'visa_approved', 'visa_approved_at' => $on]);
            VdrLog::event($this, 'Calling Visa approved.', $by->name);
        });
    }

    /** FWCMS rejected the batch. Its workers keep their quota places. */
    public function rejectByFwcms(User $by, string $reason, CarbonInterface $on): void
    {
        abort_unless($this->status === 'submitted', 400);
        $reason = trim($reason);

        DB::transaction(function () use ($by, $reason, $on) {
            $this->update(['status' => 'rejected', 'rejected_at' => $on, 'reject_reason' => $reason]);
            $this->endWith("Rejected by FWCMS: {$reason}", $by);
        });
    }

    /**
     * On the arrival date: the workers who came, and those who did not turn up (PTM), whose places stay used.
     * If nobody came, the batch is closed (and ticked as done).
     */
    public function recordArrival(User $by, CarbonInterface $on, array $ptmIds): void
    {
        abort_unless($this->status === 'visa_approved', 400);
        $ptmIds = array_map('intval', $ptmIds);

        DB::transaction(function () use ($by, $on, $ptmIds) {
            foreach ($this->workers as $worker) {
                $ptm = in_array($worker->id, $ptmIds, true);
                $worker->update(['is_ptm' => $ptm, 'entry_date' => $ptm ? null : $on]);
            }

            $total = $this->workers->count();
            $ptm = $this->workers->where('is_ptm', true)->count();
            $came = $total - $ptm;
            $this->update($came === 0
                ? ['status' => 'closed', 'arrived_at' => $on, 'closed_at' => $on, 'close_reason' => 'None of the workers turned up (PTM).']
                : ['status' => 'arrived', 'arrived_at' => $on]);
            $event = "Workers arrived: {$came} of {$total}".($ptm ? ", {$ptm} did not turn up (PTM)." : '.');
            if ($came === 0) {
                $this->endWith($event, $by);
            } else {
                VdrLog::event($this, $event, $by->name);
            }
        });
    }

    /**
     * Hand the workers who came over to the contractor: each becomes a worker in Labour of the workorder's type
     * (Normal or Outsource), with their biodata and VDR application (VdrBatchWorker::labourAttributes), employed by
     * the contractor from today, and their work permit (PLKS) is applied for.
     */
    public function handOver(User $by, CarbonInterface $on): void
    {
        abort_unless($this->status === 'arrived', 400);
        abort_if($this->workorder->isOutsource() && ! $this->hasContract(), 400);
        $contractor = $this->workorder->contractor;
        // Outsourced workers are on the contract from the handover date, then go back to CLAB
        $contractEnd = $this->workorder->isOutsource() ? OutsourceContract::end($on, $this->contractMonths()) : null;

        DB::transaction(function () use ($by, $on, $contractor, $contractEnd) {
            $arrived = $this->loadMissing('workers.biodata', 'workers.batch')->workers->where('is_ptm', false);
            foreach ($arrived as $worker) {
                $labour = Worker::create([
                    'contractor_id' => $contractor->id,
                    'type' => $this->workorder->worker_type,
                    'status' => 'active',
                    'substatus' => 'Hired',
                    'contract_expires_at' => $contractEnd,
                ] + $worker->labourAttributes());
                $labour->setTrades($worker->labourTrades());
                $labour->employments()->create(['contractor_id' => $contractor->id, 'started_at' => $on]);
                $worker->update(['worker_id' => $labour->id]);
                if ($contractEnd) {
                    WorkerContract::startFor([$labour], $contractor->id, $on, $this->contractMonths(), ['vdr_batch_id' => $this->id], $by->name);
                }
            }
            $contractor->update(['workers' => $contractor->workerRecords()->count()]);

            $this->update(['status' => 'handed_over', 'handed_over_at' => $on]
                + ($contractEnd ? ['contract_starts_at' => $on, 'contract_ends_at' => $contractEnd] : []));
            $count = $arrived->count();
            VdrLog::event($this, "Handed over to the contractor: {$count} ".str('worker')->plural($count).' added to Labour. PLKS applied for.'
                .($contractEnd ? " On contract for {$this->contractPeriodLabel()}, due back with CLAB by {$contractEnd->format('d M Y')}." : ''), $by->name);
        });
    }

    // ----- Outsource contract -----

    /** Staff generate the contract once an outsource batch's workers arrive, before the handover. */
    public function canGenerateContract(): bool
    {
        return $this->workorder->isOutsource() && $this->status === 'arrived';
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

    /** Record the contract, planned to start on $startsOn for $months months (the handover date sets the final dates). */
    public function generateContract(User $by, CarbonInterface $startsOn, int $months = OutsourceContract::MONTHS): void
    {
        abort_unless($this->canGenerateContract(), 400);

        $this->update([
            'contract_months' => $months,
            'contract_starts_at' => $startsOn,
            'contract_ends_at' => OutsourceContract::end($startsOn, $months),
            'contract_generated_at' => now(),
            'contract_generated_by' => $by->name,
        ]);
        VdrLog::event($this, "Contract generated: {$this->contractPeriodLabel()} with {$this->workorder->contractor->name}, planned from {$startsOn->format('d M Y')}.", $by->name);
    }

    /**
     * Outsourced workers still on this batch's contract: handed over, and still active with the contractor.
     *
     * @return Collection<int, Worker>
     */
    public function workersOnContract(): Collection
    {
        if (! $this->hasContract() || ! $this->handed_over_at) {
            return new Collection;
        }

        $contractorId = $this->workorder->contractor_id;

        // A worker who did not turn up (PTM) never joined Labour
        return Collection::make($this->workers->map->labourWorker
            ->filter(fn (?Worker $worker) => $worker && $worker->contractor_id === $contractorId && $worker->status === 'active')
            ->values()->all());
    }

    /** When the workers must be back with CLAB, while any of them is still on the contract. */
    public function returnDueAt(): ?CarbonInterface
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

    /** Outsource batches whose workers are due back with CLAB within 60 days, or overdue, and still placed. */
    public function scopeDueBackToClab(Builder $query): Builder
    {
        return $query->whereNotNull('vdr_batches.contract_generated_at')
            ->whereNotNull('vdr_batches.handed_over_at')
            ->whereDate('vdr_batches.contract_ends_at', '<=', today()->addDays(60))
            ->whereHas('workers.labourWorker', fn ($q) => $q->where('workers.status', 'active')
                ->whereRaw('workers.contractor_id = (select contractor_id from vdr_workorders where vdr_workorders.id = vdr_batches.vdr_workorder_id)'));
    }

    /**
     * Immigration issued the work permits (PLKS): each is recorded on the worker in Labour, and the batch is complete.
     *
     * @param  array<int, array{permit_no: string, expires_at: string}>  $permits  by batch worker ID
     */
    public function recordPermits(User $by, array $permits, CarbonInterface $on): void
    {
        abort_unless($this->status === 'handed_over', 400);

        DB::transaction(function () use ($by, $permits, $on) {
            $handedOver = $this->workers->whereNotNull('worker_id');
            foreach ($handedOver as $worker) {
                Worker::replacing("VDR batch {$this->batch_no}", fn () => $worker->labourWorker?->update(['permit_no' => trim($permits[$worker->id]['permit_no']), 'permit_expires_at' => $permits[$worker->id]['expires_at']]));
            }
            $this->update(['status' => 'completed', 'completed_at' => $on]);
            $count = $handedOver->count();
            $this->endWith("PLKS issued for {$count} ".str('worker')->plural($count).'. Batch completed.', $by);
        });
    }

    public function canClose(): bool
    {
        return in_array($this->status, self::CLOSABLE_STAGES, true);
    }

    /** Closed before the workers arrive. Its workers keep their quota places. */
    public function close(User $by, string $reason, CarbonInterface $on): void
    {
        abort_unless($this->canClose(), 400);
        $reason = trim($reason);

        DB::transaction(function () use ($by, $reason, $on) {
            $this->update(['status' => 'closed', 'closed_at' => $on, 'close_reason' => $reason]);
            $this->endWith("Batch closed: {$reason}", $by);
            $this->closeNotices();
        });
    }

    /** The step that ends the batch: kept on the tracking log, and the batch is ticked as done (CanBeMarkedDone). */
    private function endWith(string $event, User $by): void
    {
        VdrLog::event($this, $event, $by->name);
        $this->closeOff($by, $event);
    }

    /** Whether the batch has got far enough for a letter (LETTERS): the dates show what it reached, even once closed. */
    public function hasLetter(string $letter): bool
    {
        return match ($letter) {
            'lampiran-a' => $this->status === 'approved' || (bool) $this->fwcms_submitted_at,
            'insurance' => (bool) $this->visa_approved_at,
            'handover', 'pengesahan' => (bool) $this->handed_over_at,
            'contract' => $this->hasContract(),
            default => false,
        };
    }

    // ----- Received and Processed -----

    /** The status waiting to be ticked now (TICKS), or null: it is in approval already, or past it. */
    public function nextTick(): ?array
    {
        return self::TICKS[$this->status] ?? null;
    }

    /** Whether $user may tick the status waiting now: on its status list, or a Super Admin (StatusLists). */
    public function canTick(User $user): bool
    {
        $next = $this->nextTick();

        return $next !== null && StatusLists::allows("vdr.{$next['tick']}", $user);
    }

    /** Why it can't be received or processed as it stands, or null: it needs workers, and a quota still valid. */
    public function tickProblem(): ?string
    {
        $quota = $this->workorder->quota;

        return match (true) {
            $this->workers()->doesntExist() => 'Add at least one worker first.',
            ! $quota => 'The workorder has no quota approval.',
            default => $this->quotaExpired(),
        };
    }

    /**
     * Received by $by: its workers no longer change, and those who tick Processed are told.
     *
     * @return ?string why it wasn't (someone was first, or it can't be as it stands), or null once it is
     */
    public function markReceived(User $by): ?string
    {
        return $this->tick('received', $by, function (self $batch) use ($by): void {
            $batch->update(['status' => 'received', 'received_at' => now(), 'received_by_id' => $by->id, 'received_by' => $by->name] + self::NOT_SENT_BACK);
            $batch->logEvent('Received by Operation.', $by->name);
            $batch->closeNotices();
            $batch->notifyStaff(StatusLists::members('vdr.processed'), "{$batch->approvalName()} is waiting for you: ".self::TICKS['received']['label'],
                "{$batch->summaryLine()} Received by {$by->name}.", 'amber', $by);
        });
    }

    /**
     * Processed by $by, its person in charge from now on: it is sent for approval, in their name.
     *
     * @return ?string why it wasn't (someone was first, or it can't be as it stands), or null once it is
     */
    public function markProcessed(User $by): ?string
    {
        return $this->tick('processed', $by, function (self $batch) use ($by): void {
            $batch->update(['status' => 'in_approval', 'processed_at' => now(), 'processed_by_id' => $by->id, 'processed_by' => $by->name, 'person_in_charge' => $by->name]);
            $request = ApprovalRequest::send($batch, $by);
            $batch->logEvent('Processed by Operation Assistant. Sent for approval'.($request->round > 1 ? " again (round {$request->round})." : '.'), $by->name);
            $batch->closeNotices();
        });
    }

    /** Whether $user may send a received batch back to its draft, for its workers to change: they tick Received or Processed. */
    public function canSendBack(User $user): bool
    {
        return $this->status === 'received' && (StatusLists::allows('vdr.processed', $user) || StatusLists::allows('vdr.received', $user));
    }

    /**
     * Received, but something in it must be put right before it is processed: $by sends it back to its draft, saying what.
     * Operation are told.
     *
     * @return ?string why it wasn't (someone was first), or null once it is
     */
    public function sendBack(User $by, string $reason): ?string
    {
        $reason = trim($reason);

        return $this->movedOn(ApprovalRequest::locking($this, function (self $batch) use ($by, $reason): ?string {
            if ($batch->status !== 'received') {
                return $batch->isNow();
            }
            abort_unless($batch->canSendBack($by), 403);

            $batch->backToDraft();
            $batch->update(['sent_back_at' => now(), 'sent_back_by' => $by->name, 'sent_back_reason' => $reason]);
            $batch->logEvent("Sent back to draft: {$reason}", $by->name);
            $batch->closeNotices();
            $batch->notifyStaff($batch->operation(), "{$batch->approvalName()} sent back to draft", str("Sent back by {$by->name}: {$reason}")->finish('.').' Put it right, then tick Received again.', 'orange', $by);

            return null;
        }));
    }

    private const NOT_SENT_BACK = ['sent_back_at' => null, 'sent_back_by' => null, 'sent_back_reason' => null];

    /**
     * $status is ticked by $by, under the lock (ApprovalRequest::locking), if it is still the one waiting and nothing
     * is in its way; $then does it on the batch read there.
     */
    private function tick(string $status, User $by, callable $then): ?string
    {
        abort_unless(StatusLists::allows("vdr.{$status}", $by), 403);

        return $this->movedOn(ApprovalRequest::locking($this, function (self $batch) use ($status, $then): ?string {
            if (($batch->nextTick()['tick'] ?? null) !== $status) {
                return $batch->isNow();
            }
            if ($problem = $batch->tickProblem()) {
                return $problem;
            }
            $then($batch);

            return null;
        }));
    }

    /** Someone else was first: "Batch 569 is “Received” now." */
    private function isNow(): string
    {
        return "{$this->approvalName()} is “{$this->stageLabel()}” now.";
    }

    /** This batch as it stands after what was done on it under the lock, and $why it wasn't, if so. */
    private function movedOn(?string $why): ?string
    {
        $this->refresh();

        return $why;
    }

    /** "The quota approval expired on 3 Mar 2026.", or null while it is valid. */
    private function quotaExpired(): ?string
    {
        $quota = $this->workorder->quota;

        return $quota?->isExpired() ? 'The quota approval expired on '.$quota->expires_at->format('d M Y').'.' : null;
    }

    // ----- Approval (GoesForApproval) -----

    /** Why it can't be approved as it stands, or null: checked again before each step, as its quota may have expired since. */
    public function approvalCheck(): ?string
    {
        return $this->status === 'in_approval' ? $this->quotaExpired() : 'The batch is no longer waiting for approval.';
    }

    /** What was decided at a step goes into its tracking log; returned for correction, Operation are told as well as its sender. */
    public function stepDecided(ApprovalRequestStep $step): void
    {
        $this->logEvent($step->decisionLabel().($step->note ? ($step->outcome === 'approved' ? '. ' : ': ').$step->note : '.'), (string) $step->deciderLabel());

        if ($step->outcome === 'returned') {
            $this->notifyStaff($this->operation(), "{$this->approvalName()} returned for correction",
                str("Returned by {$step->deciderLabel()}: {$step->note}")->finish('.').' It is a draft again: '.$this->howToSendAgain().'.', 'red', $step->decided_by_id, $step->request->requested_by);
        }
    }

    /** Approved at its last step: staff submit it to FWCMS next. Operation are told; whoever sent it hears from the request itself. */
    public function approvedByAll(User $by, ?string $note): void
    {
        $this->update(['status' => 'approved']);
        $this->notifyStaff($this->operation(), "{$this->approvalName()} approved", "{$this->summaryLine()} Next: submit it to FWCMS.", 'green', $by, $this->processed_by_id);
    }

    /** Rejecting a batch for good comes with closing it off (its quota places, its candidates): its approvers return it until then. */
    public function rejectedInApproval(User $by, string $note): void
    {
        throw new LogicException("A VDR batch can't be rejected in approval yet: it is returned for correction.");
    }

    public function hasDraft(): bool
    {
        return true;
    }

    /** A draft again, with neither status ticked: its workers can change. Its person in charge stays until it is processed again. */
    public function backToDraft(): void
    {
        $this->update(['status' => 'draft', 'received_at' => null, 'received_by_id' => null, 'received_by' => null, 'processed_at' => null, 'processed_by_id' => null, 'processed_by' => null]);
    }

    public function takenBack(User $by): void
    {
        $this->logEvent('Taken back to draft, to change it.', $by->name);
    }

    public function howToSendAgain(): string
    {
        return 'put it right, then tick Received and Processed again';
    }

    /** "3 workers from Indonesia for Mmiit Resources (workorder 100142/05/26)." */
    public function summaryLine(): string
    {
        $count = $this->workers()->count();

        return $count.' '.str('worker')->plural($count).' from '.$this->country.' for '.$this->workorder->contractor->name.' (workorder '.$this->workorder->workorder_no.').';
    }

    public function approvalName(): string
    {
        return "Batch {$this->batch_no}";
    }

    // ----- Its payment advice (HasPaymentAdvices) -----

    public function advisedWork(): AdvisedWork
    {
        return AdvisedWork::ofBatch($this);
    }

    public function advisedContractor(): Contractor
    {
        return $this->workorder->contractor;
    }

    public function advisedAs(): string
    {
        return 'batch';
    }

    /** Completed, rejected by FWCMS or closed: it is ticked as done. */
    public function hasEnded(): bool
    {
        return in_array($this->status, self::ENDED_STAGES, true);
    }

    public function doneName(): string
    {
        return $this->approvalName();
    }

    /** @return array{by: ?string, at: ?CarbonInterface, remark: ?string} */
    protected function endingStep(): array
    {
        $event = $this->logs()->where('kind', 'event')->first();

        return ['by' => $event?->attend_by, 'at' => $event?->logged_at, 'remark' => $event?->remarks];
    }

    protected function logDone(string $text, string $by): void
    {
        $this->logEvent($text, $by);
    }

    private function logEvent(string $remarks, string $by): void
    {
        VdrLog::event($this, $remarks, $by);
    }

    /**
     * Operation: those who tick Received or Processed, told when the batch comes back to them or is approved.
     *
     * @return SupportCollection<int, User>
     */
    private function operation(): SupportCollection
    {
        return StatusLists::members('vdr.received')->concat(StatusLists::members('vdr.processed'))->unique('id')->values();
    }

    /**
     * Tell $users, but for $except (who did it, or who hears otherwise).
     *
     * @param  SupportCollection<int, User>  $users
     */
    private function notifyStaff(SupportCollection $users, string $title, string $text, string $color, User|int|null ...$except): void
    {
        $skip = array_map(fn (User|int|null $user): ?int => $user instanceof User ? $user->id : $user, $except);
        Notification::send($users->reject(fn (User $user) => in_array($user->id, $skip, true))->values(), new VdrBatchNotice($this, $title, $text, $color));
    }

    /** Once someone acts, the notices about what was waiting are done with. */
    private function closeNotices(): void
    {
        DatabaseNotification::query()->where('type', VdrBatchNotice::class)->where('data->vdr_batch_id', $this->id)->whereNull('read_at')->update(['read_at' => now()]);
    }
}
