<?php

namespace App\Models;

use App\Models\Concerns\CanBeMarkedDone;
use App\Models\Concerns\HasApprovalChain;
use App\Notifications\VdrBatchNotice;
use App\Support\OutsourceContract;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;

/**
 * A VDR batch: one application for a group of workers from one country, under a workorder's quota.
 * A batch starts as a draft, where staff can still add or take out workers. It then goes through CLAB's
 * approval chain (APPROVAL_STEPS), one step after another: each staff position does its step on the batch
 * page, and the CEO's step is an ApprovalRequest that Management decide. Any step can send the batch back
 * to Operation, which makes it a draft again; sending it again starts a new round from the first step.
 * Once approved it is submitted to FWCMS under one of CLAB's quotas (each worker uses a place in it too), the
 * Calling Visa is approved, the workers arrive (or do not: PTM), are handed over to the contractor (becoming
 * workers in Labour) and get their work permits (PLKS). Until the workers arrive, staff can close the batch.
 * The approval chain is HasApprovalChain's. Batch numbers run across all workorders. A replacement batch
 * replaces workers who did not turn up, and uses quota places like any other batch.
 *
 * Outsource (the workorder's worker type): the workers who came go to the contractor on CLAB's contract (usually a year)
 * (OutsourceContract), as in an outsource local transfer. Staff generate it once the workers arrive and print it for
 * both parties to sign; the handover needs it. The year runs from the handover date, and the workers must be back
 * with CLAB when it ends.
 */
class VdrBatch extends Model
{
    use CanBeMarkedDone, HasApprovalChain;

    protected $guarded = [];

    /** The first batch's running number. */
    private const FIRST_NO = 541;

    public const STAGES = [
        'draft' => ['label' => 'Draft', 'color' => 'zinc'],
        'in_approval' => ['label' => 'In approval', 'color' => 'amber'],
        'approved' => ['label' => 'Approved, to submit to FWCMS', 'color' => 'teal'],
        'submitted' => ['label' => 'Submitted to FWCMS', 'color' => 'blue'],
        'visa_approved' => ['label' => 'Calling Visa approved', 'color' => 'sky'],
        'arrived' => ['label' => 'Arrived, to hand over', 'color' => 'violet'],
        'handed_over' => ['label' => 'Handed over, PLKS in progress', 'color' => 'indigo'],
        'completed' => ['label' => 'Completed', 'color' => 'green'],
        'rejected' => ['label' => 'Rejected by FWCMS', 'color' => 'red'],
        'closed' => ['label' => 'Closed', 'color' => 'zinc'],
    ];

    /** The module (User::MODULES) whose staff do the approval chain's steps. */
    public const MODULE = 'vdr';

    /**
     * CLAB's approval chain, in order. position: the staff position whose step it is (User::POSITIONS);
     * the CEO's step is Management's, asked for with an ApprovalRequest once Finance have verified.
     */
    public const APPROVAL_STEPS = [
        'received' => ['label' => 'Received by Operation', 'holder' => 'Operation', 'position' => 'operation', 'action' => 'Receive'],
        'processed' => ['label' => 'Processed by Operation Assistant', 'holder' => 'Operation Assistant', 'position' => 'operation_assistant', 'action' => 'Mark as processed'],
        'hou_verified' => ['label' => 'Verified by HOU Operation', 'holder' => 'HOU Operation', 'position' => 'hou_operation', 'action' => 'Verify'],
        'finance_verified' => ['label' => 'Verified by Finance', 'holder' => 'Finance', 'position' => 'finance', 'action' => 'Verify'],
        'ceo_approved' => ['label' => 'Approved by CEO', 'holder' => 'the CEO', 'position' => null, 'action' => 'Approve'],
    ];

    /** Stages a batch ends in. */
    public const ENDED_STAGES = ['completed', 'rejected', 'closed'];

    /**
     * After the CEO's approval: what staff record next at each stage, in a modal on the batch page, or on a page of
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

    /** Stages a batch can be closed at: before its workers arrive (in approval, a step returns it first). */
    public const CLOSABLE_STAGES = ['draft', 'approved', 'submitted', 'visa_approved'];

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

    /** Every step done or returned, in every round, oldest first. */
    public function approvalSteps(): HasMany
    {
        return $this->hasMany(VdrApprovalStep::class)->orderBy('acted_at')->orderBy('id');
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

    /** The CEO's step: the latest request to Management. */
    public function approvalRequest(): MorphOne
    {
        return $this->morphOne(ApprovalRequest::class, 'subject')->latestOfMany();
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

    /** @return list<string> the stages still being worked on, in order */
    public static function openStages(): array
    {
        return array_values(array_diff(array_keys(self::STAGES), self::ENDED_STAGES));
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

    // ----- After the CEO's approval -----

    /** What staff record next, at a stage after the CEO's approval (NEXT_ACTIONS), or null. */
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
                $labour->employments()->create(['contractor_id' => $contractor->id, 'started_at' => $on]);
                $worker->update(['worker_id' => $labour->id]);
                if ($contractEnd) {
                    WorkerContract::startFor([$labour], $contractor->id, $this->contract_no, $on, $this->contractMonths(), ['vdr_batch_id' => $this->id], $by->name);
                }
            }
            $contractor->update(['workers' => $contractor->workerRecords()->count()]);

            $this->update(['status' => 'handed_over', 'handed_over_at' => $on]
                + ($contractEnd ? ['contract_starts_at' => $on, 'contract_ends_at' => $contractEnd] : []));
            $count = $arrived->count();
            VdrLog::event($this, "Handed over to the contractor: {$count} ".str('worker')->plural($count).' added to Labour. PLKS applied for.'
                .($contractEnd ? " On contract {$this->contract_no}, due back with CLAB by {$contractEnd->format('d M Y')}." : ''), $by->name);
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

    /** Record the contract, planned to start on $startsOn for $months months (the handover date sets the final dates). */
    public function generateContract(User $by, CarbonInterface $startsOn, int $months = OutsourceContract::MONTHS): void
    {
        abort_unless($this->canGenerateContract(), 400);

        $this->update([
            'contract_no' => $this->contract_no ?? OutsourceContract::nextNo(),
            'contract_months' => $months,
            'contract_starts_at' => $startsOn,
            'contract_ends_at' => OutsourceContract::end($startsOn, $months),
            'contract_generated_at' => now(),
            'contract_generated_by' => $by->name,
        ]);
        VdrLog::event($this, "Contract {$this->contract_no} generated: {$this->contractPeriodLabel()} with {$this->workorder->contractor->name}, planned from {$startsOn->format('d M Y')}.", $by->name);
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
        return $query->whereNotNull('vdr_batches.contract_no')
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
                $worker->labourWorker?->update(['permit_no' => trim($permits[$worker->id]['permit_no']), 'permit_expires_at' => $permits[$worker->id]['expires_at']]);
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

    // ----- Approval chain (HasApprovalChain) -----

    /** Processed by the Operation Assistant: whoever processed it is its person in charge. */
    protected function stepDone(string $step, User $by): void
    {
        if ($step === 'processed') {
            $this->update(['person_in_charge' => $by->name]);
        }
    }

    /** Why the draft can't be sent for approval, or null. */
    public function sendProblem(): ?string
    {
        $quota = $this->workorder->quota;

        return match (true) {
            ! $this->isDraft() => 'Only a draft can be sent for approval.',
            $this->workers()->doesntExist() => 'Add at least one worker first.',
            ! $quota || $quota->isExpired() => 'The quota approval expired on '.$quota?->expires_at->format('d M Y').'.',
            default => null,
        };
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

    protected function approvedNext(): string
    {
        return 'Next: submit it to FWCMS.';
    }

    protected function logEvent(string $remarks, string $by): void
    {
        VdrLog::event($this, $remarks, $by);
    }

    protected function approvalNotice(string $title, string $text, string $color): Notification
    {
        return new VdrBatchNotice($this, $title, $text, $color);
    }

    protected function noticesAboutThis(): Builder
    {
        return DatabaseNotification::query()->where('type', VdrBatchNotice::class)->where('data->vdr_batch_id', $this->id);
    }
}
