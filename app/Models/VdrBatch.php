<?php

namespace App\Models;

use App\Models\Concerns\CanBeMarkedDone;
use App\Models\Concerns\ClosesOffRejection;
use App\Models\Concerns\HasPaymentAdvices;
use App\Notifications\VdrBatchNotice;
use App\Support\AdvisedWork;
use App\Support\OutsourceContract;
use App\Support\StatusLists;
use App\Support\VdrBiodata;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification as Notifier;

/**
 * A VDR batch: one application for a group of workers from one country, under a workorder's quota.
 * A batch starts as a draft, where staff can still add or take out workers. Two statuses are then ticked on its page
 * (TICKS), each by its status list's members: Received, from when its workers no longer change, and Processed, whose
 * ticker is its person in charge. Processed sends it for approval: it goes through the VDR batch steps in Configuration >
 * Approval Steps, each decided in Notifications (ApprovalRequest). An approver may return it for correction, and whoever
 * ticked Processed may take it back: it is a draft again with neither ticked, and ticking both again sends it for a new
 * round from the first step. Rejected for good, it waits for whoever ticked Processed to choose whether its quota places
 * go back, and then ends (ClosesOffRejection).
 * Once approved it is submitted to FWCMS under one of CLAB's quotas (each worker uses a place in it too). From then on
 * each worker goes on alone, with their own dates (VdrBatchWorker::stage()): they get a visa, their Calling Visa (CV) or
 * their eVisa, whichever is printed first; arrive, or do not (PTM); are handed over to the contractor (becoming a worker
 * in Labour); are submitted to Immigration (JIM) and get their first work permit (PLKS); and then their CIDB green card.
 * CLAB pays for their FOMEMA, their PLKS and their green card on payment requests, asked for in VDR > Payment Requests
 * (PaymentRequest::askForVdr()): the PLKS and the green card wait for theirs.
 * The others wait at their own stage meanwhile (pendingSteps()). The batch's status is that of its furthest worker, its
 * dates are the first of each, and it ends once no worker is waited for (moveOn()): as CLAB's PLKS workorder did, with
 * the last PLKS and green card received. Until the first one arrives, staff can close the batch.
 * Batch numbers run across all workorders. A replacement batch replaces workers who did not turn up, and uses quota
 * places like any other batch.
 *
 * Outsource (the workorder's worker type): the workers come on an eVisa, and go to the contractor on CLAB's contract
 * (usually a year) (OutsourceContract), as in an outsource local transfer. Staff generate it once workers arrive and
 * print it for both parties to sign; the handover needs it. The year runs from each one's handover date, and they must
 * be back with CLAB when it ends (WorkerContract, placedContracts()).
 */
class VdrBatch extends Model
{
    use CanBeMarkedDone, ClosesOffRejection, HasPaymentAdvices;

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
        'visa_approved' => ['label' => 'Visa approved', 'color' => 'sky'],
        'arrived' => ['label' => 'Arrived', 'color' => 'violet'],
        'handed_over' => ['label' => 'Handed over', 'color' => 'indigo'],
        'jim_submitted' => ['label' => 'Submitted to JIM', 'color' => 'purple'],
        'jim_received' => ['label' => 'Received from JIM', 'color' => 'cyan'],
        'approval_rejected' => ['label' => 'Rejected: to close off', 'color' => 'red'],
        'completed' => ['label' => 'Completed', 'color' => 'green'],
        'rejected_in_approval' => ['label' => 'Rejected in approval', 'color' => 'red'],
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

    /** From the first arrival until it ends. */
    public const ARRIVED_STAGES = ['arrived', 'handed_over', 'jim_submitted', 'jim_received'];

    /** Stages a batch ends in. */
    public const ENDED_STAGES = ['completed', 'rejected_in_approval', 'rejected', 'closed'];

    /**
     * Once approved: what staff record, by step (pendingSteps()), in a modal on the batch page, or on a page of its own
     * ("page", a RecordStage stage) when every worker has an entry; or what they ask Finance for, on a new payment
     * request ("pay", a PaymentRequest::PURPOSES key), "other" being what is recorded in the modal when none is needed.
     * 'text' is the one line shown; 'info' the points behind it, in an Info tooltip.
     */
    public const NEXT_ACTIONS = [
        'fwcms' => ['action' => 'Submit to FWCMS', 'icon' => 'send', 'page' => 'fwcms',
            'text' => "Submit it to FWCMS under one of CLAB's quotas.",
            'info' => ["Record each worker's FWCMS reference."]],
        'visa' => ['action' => 'Record Calling Visa', 'icon' => 'stamp', 'page' => 'calling-visa',
            'text' => "Record each worker's CV receipt once their Calling Visa is printed.",
            'info' => ['Record those printed so far, and the rest later.']],
        'arrival' => ['action' => 'Record arrival', 'icon' => 'plane-landing', 'modal' => 'batch-arrival',
            'text' => 'Record the workers who arrive, on each arrival date.',
            'info' => ['Those not ticked are still to arrive: record them on the day they come.', 'A worker who will not come is PTM, and the place stays used.']],
        'contract' => ['action' => 'Generate contract', 'icon' => 'file-text', 'modal' => 'batch-contract',
            'text' => "Generate CLAB's contract and print it for both parties to sign.",
            'info' => ["Outsource workers go to the contractor on CLAB's contract, usually for a year.", 'Then hand the workers over.']],
        'handover' => ['action' => 'Hand over', 'icon' => 'handshake', 'modal' => 'batch-handover',
            'text' => 'Hand the workers over to the contractor.',
            'info' => ['They are added to Labour. Next, submit them to JIM for their work permits (PLKS).']],
        'jim' => ['action' => 'Submit to JIM', 'icon' => 'landmark', 'modal' => 'batch-jim',
            'text' => 'Record the date the workers are submitted to Immigration (JIM) for their first work permits (PLKS).',
            'info' => ['Record those submitted so far, and the rest later.', 'If a worker has left and no PLKS will come, record that from the ⋯ menu of their row below.']],
        'plks-payment' => ['action' => 'Request PLKS payment', 'icon' => 'banknote', 'pay' => 'lanjutan',
            'text' => 'Ask Finance to pay Immigration for the first work permits (PLKS).',
            'info' => ['One request can be for the workers of several batches.', 'Each PLKS can be recorded once it is paid.']],
        'green-card-payment' => ['action' => 'Request green card payment', 'icon' => 'banknote', 'pay' => 'green_card', 'other' => 'Paid by the employer', 'modal' => 'batch-green-card',
            'text' => 'Ask Finance for the money to pay CIDB with.',
            'info' => ['One request can be for the workers of several batches.', 'Once Finance transfer the money to you, pay CIDB in CIMS and record the green cards as processed.', 'If the employer pays CIDB, record that instead: nothing is requested.']],
        'fomema-payment' => ['action' => 'Request FOMEMA payment', 'icon' => 'banknote', 'pay' => 'fomema',
            'text' => "Ask Finance to pay for the workers' FOMEMA checkup.",
            'info' => ['One request can be for the workers of several batches.', 'The next steps don\'t wait for it.', 'An appeal is requested in VDR > Payment Requests.']],
        'plks' => ['action' => 'Record PLKS', 'icon' => 'id-card', 'page' => 'plks',
            'text' => "Record each worker's work permit (PLKS) once it is received from JIM.",
            'info' => ['Record those received so far, and the rest later.', 'If a worker has left and no PLKS will come, record that from the ⋯ menu of their row below.']],
        'green-card' => ['action' => 'Record green card', 'icon' => 'credit-card', 'modal' => 'batch-green-card',
            'text' => "Record each worker's CIDB green card (GC) once it is processed, with its proforma invoice, then once it is received.",
            'info' => ['Record those ready so far, and the rest later. A green card is recorded as processed before it can be recorded as received.', 'For several batches at once, open the payment request: it records them all, with the proforma invoice and the receipt.', 'If a worker has left and no green card will come, record that from the ⋯ menu of their row below.',
                'Once no worker is waited for, the batch is complete.']],
    ];

    /** The visa step of an outsource batch: its workers come on an eVisa. */
    public const EVISA_ACTION = ['action' => 'Record eVisa', 'icon' => 'stamp', 'modal' => 'batch-evisa',
        'text' => "Record each worker's eVisa once it is submitted, then once it is printed.",
        'info' => ['Record those printed so far, and the rest later.', 'If a worker comes on a Calling Visa, record that instead, from the ⋯ menu at the top of the page.']];

    /** The visa step's last point: what to record when FWCMS refuse. The whole batch, until its first visa; a worker, after it. */
    private const REFUSED = ['batch' => 'If FWCMS reject the batch, record that instead.',
        'worker' => 'If FWCMS refuse a worker, record them as PTM, from the ⋯ menu of their row below.'];

    /** Stages a batch can be closed at: before its first worker arrives (in approval, it is returned or taken back first). */
    public const CLOSABLE_STAGES = ['draft', 'received', 'approved', 'submitted', 'visa_approved'];

    /** Letters printed for a batch, each once the batch has got far enough (see hasLetter()). */
    public const LETTERS = [
        'lampiran-a' => ['label' => 'Lampiran A', 'icon' => 'file-text', 'description' => 'The workers applied for, for FWCMS'],
        'insurance' => ['label' => 'Insurance Purchase', 'icon' => 'shield-check', 'description' => "The workers' insurance, before they arrive"],
        'handover' => ['label' => 'Handover Letter', 'icon' => 'handshake', 'description' => 'Signed by CLAB and the contractor at handover'],
        'pengesahan' => ['label' => 'Confirmation Letter', 'icon' => 'badge-check', 'description' => "Confirms the workers' placement, for their PLKS"],
        'contract' => ['label' => 'Outsource contract', 'icon' => 'file-text', 'description' => "CLAB's contract (usually a year) placing outsourced workers with the contractor"],
    ];

    /** CLAB branches that receive batches. */
    public const BRANCHES = ['KL' => 'Kuala Lumpur', 'JB' => 'Johor Bahru', 'PG' => 'Pulau Pinang', 'KTN' => 'Kuantan'];

    protected function casts(): array
    {
        return [
            'submitted_at' => 'date', 'replacement_at' => 'date', 'closed_at' => 'date', 'is_replacement' => 'boolean',
            'fwcms_submitted_at' => 'date', 'visa_approved_at' => 'date', 'arrived_at' => 'date', 'handed_over_at' => 'date',
            'completed_at' => 'date', 'rejected_at' => 'date', 'due_back_at' => 'date',
            'received_at' => 'datetime', 'processed_at' => 'datetime', 'sent_back_at' => 'datetime', 'places_released_at' => 'datetime',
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

    /** The outsource contracts its workers are still on: with the contractor, and on no later contract. The first to end first. */
    public function placedContracts(): HasMany
    {
        return $this->hasMany(WorkerContract::class)->stillPlaced()->orderBy('ends_at');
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

    /**
     * Batches waiting for $user: drafts ready to be received and received ones to be processed, when they tick those
     * statuses (TICKS), and rejected ones to close off.
     */
    public function scopeWaitingFor(Builder $query, User $user): Builder
    {
        $receives = StatusLists::allows('vdr.received', $user);
        $processes = StatusLists::allows('vdr.processed', $user);

        return $query->where(fn (Builder $q) => $q->toCloseOffBy($user)
            ->when($receives, fn (Builder $q) => $q->orWhere(fn (Builder $q) => $q->readyToReceive()))
            ->when($processes, fn (Builder $q) => $q->orWhere($q->qualifyColumn('status'), 'received')));
    }

    /** Batches waiting at an approval step for $user to decide it, in Notifications. */
    public function scopeWaitingForDecisionBy(Builder $query, User $user): Builder
    {
        return $query->where($query->qualifyColumn('status'), 'in_approval')
            ->whereHas('approvalRequests', fn (Builder $request) => $request->waitingForDecisionBy($user));
    }

    /**
     * Batches at $stage (STAGES). From FWCMS until the last green card, those with a worker waiting there: one batch can be at
     * several stages, its workers coming on different dates.
     */
    public function scopeAtStage(Builder $query, string $stage): Builder
    {
        return in_array($stage, VdrBatchWorker::STAGES, true)
            ? $query->whereIn($query->qualifyColumn('status'), VdrBatchWorker::STAGES)->whereHas('workers', fn (Builder $worker) => $worker->atStage($stage))
            : $query->where($query->qualifyColumn('status'), $stage);
    }

    /**
     * How many batches are at each stage (atStage()), of workorders of $workerType if given.
     *
     * @param  string  $count  the column counted, each value once: the batches, or their workorders
     * @return array<string, int>
     */
    public static function stageCounts(?string $workerType = null, string $count = 'vdr_batches.id'): array
    {
        $batches = fn (): Builder => static::query()->when($workerType, fn (Builder $q) => $q->whereHas('workorder', fn (Builder $q) => $q->where('worker_type', $workerType)));
        $counts = $batches()->select('status')->selectRaw("count(distinct {$count}) as total")->groupBy('status')->pluck('total', 'status')->map(fn ($total) => (int) $total)->all();
        foreach (VdrBatchWorker::STAGES as $stage) {
            $counts[$stage] = $batches()->atStage($stage)->distinct()->count($count);
        }

        return $counts;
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

    /**
     * Workers applied for in this draft, one for each of $rows, each using a quota place. Their details are cleaned and
     * checked first (VdrBiodata::cleaned(), rules()); what may have changed since is checked again here, with the batch
     * and its workorder locked, so two staff can't use the last place.
     *
     * @param  array<int, array<string, ?string>>  $rows  their details, by VdrBiodata::LABELS column
     * @param  ?string  $from  the file they are from, for the tracking log
     * @return array<int, ?string> why each wasn't added, by the row's key, or null for those who were
     */
    public function addWorkers(User $by, array $rows, ?string $from = null): array
    {
        return DB::transaction(function () use ($by, $rows, $from): array {
            if ($problem = $this->whileDraft()) {
                return array_map(fn (): string => $problem, $rows);
            }
            $workorder = VdrWorkorder::whereKey($this->vdr_workorder_id)->lockForUpdate()->firstOrFail();

            $added = [];
            $problems = array_map(function (array $details) use ($workorder, &$added): ?string {
                $problem = $workorder->quotaProblem() ?? VdrBatchWorker::passportProblem($details['passport_no'], held: true);
                if ($problem === null) {
                    $added[] = $this->workers()->create([...$details, 'nationality' => $this->country])->name;
                }

                return $problem;
            }, $rows);
            if ($added !== []) {
                VdrLog::event($this, 'Added '.count($added).' '.str('worker')->plural(count($added)).($from === null ? '' : " from {$from}").': '.implode(', ', $added).'.', $by->name);
            }

            return $problems;
        }, attempts: 3);
    }

    /**
     * $worker's details changed to $details, cleaned and checked, while the batch is a draft.
     *
     * @param  array<string, ?string>  $details
     * @return ?string why they weren't (the batch was received first, or someone else has the passport no. now), or null once they are
     */
    public function changeWorker(User $by, VdrBatchWorker $worker, array $details): ?string
    {
        return DB::transaction(function () use ($by, $worker, $details): ?string {
            $worker = $this->workers()->findOrFail($worker->id);
            $problem = $this->whileDraft()
                ?? ($details['passport_no'] === $worker->passport_no ? null : VdrBatchWorker::passportProblem($details['passport_no'], $worker, held: true));
            if ($problem !== null) {
                return $problem;
            }

            $was = "{$worker->name} ({$worker->passport_no})";
            if ($worker->fill($details)->isDirty()) {
                $worker->save();
                $now = "{$worker->name} ({$worker->passport_no})";
                VdrLog::event($this, "Details of {$was} changed".($now === $was ? '.' : ": now {$now}."), $by->name);
            }

            return null;
        }, attempts: 3);
    }

    /** The batch locked and read again: why its workers can't change now, or null while it is a draft. */
    private function whileDraft(): ?string
    {
        static::whereKey($this->id)->lockForUpdate()->first();

        return $this->refresh()->canChangeWorkers() ? null : "Batch {$this->batch_no} is no longer a draft, so its workers can't change.";
    }

    /**
     * The workorder's quota as it stood at this batch: approved, used by earlier batches, in this batch, and left after it.
     * Places given back (places_released_at) count for neither.
     *
     * @return array{approved: int, before: int, this: int, left: int}
     */
    public function quotaSnapshot(): array
    {
        $approved = $this->workorder->quotaApproved();
        $before = VdrBatchWorker::whereHas('batch', fn ($q) => $q
            ->where('vdr_workorder_id', $this->vdr_workorder_id)
            ->where('batch_no', '<', $this->batch_no)
            ->whereNull('places_released_at'))->count();
        $inThisBatch = $this->placesUsed();

        return ['approved' => $approved, 'before' => $before, 'this' => $inThisBatch, 'left' => max(0, $approved - $before - $inThisBatch)];
    }

    /** The quota places its workers use: none once they were given back (uses withCount('workers') when it was loaded). */
    public function placesUsed(): int
    {
        return $this->places_released_at ? 0 : ($this->workers_count ?? $this->workers->count());
    }

    /**
     * How many workers came from each kind of biodata.
     *
     * @return array<string, int> by VdrBiodata::TYPES key
     */
    public function biodataTypeCounts(): array
    {
        return $this->workers->countBy('biodata_type')->all();
    }

    // ----- Once approved -----

    /** With FWCMS and not ended: its workers go on one by one, each at their own stage. */
    public function isWithFwcms(): bool
    {
        return in_array($this->status, VdrBatchWorker::STAGES, true);
    }

    /**
     * What staff can record or ask for now, once it is approved: each step (NEXT_ACTIONS) with the workers waiting for it.
     * First what CLAB does itself, the contract, the handover, submitting them to JIM and asking for what it pays; then
     * what it waits for: a visa, an arrival, a PLKS, a green card. None while they all wait for a payment asked for.
     *
     * @return array<string, array{action: string, icon: string, text: string, info: list<string>, page?: string, modal?: string, pay?: string, other?: string, workers: Collection<int, VdrBatchWorker>}>
     */
    public function pendingSteps(): array
    {
        if ($this->status === 'approved') {
            return ['fwcms' => self::NEXT_ACTIONS['fwcms'] + ['workers' => $this->workers]];
        }

        $steps = [];
        foreach ([
            'contract' => $this->contractWaiting(),
            'handover' => $this->handoverWaiting(),
            'jim' => $this->jimWaiting(),
            'plks-payment' => $this->paymentWaiting('lanjutan'),
            'green-card-payment' => $this->paymentWaiting('green_card'),
            'fomema-payment' => $this->paymentWaiting('fomema', VdrBatchWorker::FOMEMA_DUE_AT),
            'visa' => $this->visaWaiting(),
            'arrival' => $this->workersAt('visa_approved'),
            'plks' => $this->plksWaiting(),
            'green-card' => $this->greenCardWaiting('processed')->concat($this->greenCardWaiting('received')),
        ] as $step => $workers) {
            if ($workers->isNotEmpty()) {
                $steps[$step] = ($step === 'visa' && $this->workorder->isOutsource() ? self::EVISA_ACTION : self::NEXT_ACTIONS[$step]) + ['workers' => $workers];
            }
        }
        if (isset($steps['visa'])) {
            $steps['visa']['info'][] = self::REFUSED[$this->status === 'submitted' ? 'batch' : 'worker'];
        }

        return $steps;
    }

    /**
     * Its workers waiting at $stage (VdrBatchWorker::STAGES), while it is with FWCMS.
     *
     * @return Collection<int, VdrBatchWorker>
     */
    private function workersAt(string $stage): Collection
    {
        return $this->isWithFwcms() ? $this->workers->filter(fn (VdrBatchWorker $worker) => $worker->stage() === $stage)->values() : new Collection;
    }

    /** Workers not here yet and not PTM: waiting for a visa, or to arrive. */
    public function toArrive(): Collection
    {
        return $this->workersAt('submitted')->concat($this->workersAt('visa_approved'))->sortBy('id')->values();
    }

    /** Whether a worker can be said not to have turned up (PTM): once the first visa is out. Before that, the batch is closed instead. */
    public function canRecordPtm(): bool
    {
        return $this->status !== 'submitted' && $this->toArrive()->isNotEmpty();
    }

    /**
     * $work, on the batch and its workers as they stand now, with the batch locked: two staff can't record the same
     * worker twice, and one who comes second is refused by the step itself.
     */
    private function recording(callable $work): void
    {
        DB::transaction(function () use ($work) {
            static::whereKey($this->id)->lockForUpdate()->first();
            $this->refresh()->load('workers');
            $work();
        });
    }

    /**
     * Those of $waiting in $ids: every one of them must still be waiting.
     *
     * @param  Collection<int, VdrBatchWorker>  $waiting
     * @param  list<int|string>  $ids  batch worker IDs
     * @return Collection<int, VdrBatchWorker>
     */
    private function chosen(Collection $waiting, array $ids): Collection
    {
        $ids = array_unique(array_map(intval(...), $ids));
        $workers = $waiting->whereIn('id', $ids)->values();
        abort_if($workers->isEmpty() || $workers->count() !== count($ids), 400);

        return $workers;
    }

    /**
     * After a step is recorded for some of its workers ($event, for the tracking log): the batch stands where its
     * furthest worker does, with the first of each date. Once no worker is waited for it ends, and is ticked as done:
     * completed as of the last green card (or PTM, or worker said to get no PLKS or green card), or closed when none of
     * them came.
     */
    private function moveOn(User $by, string $event): void
    {
        $workers = $this->workers;
        $first = fn (string $date): ?CarbonInterface => $workers->pluck($date)->filter()->min();
        $visa = $workers->map(fn (VdrBatchWorker $worker) => $worker->visaPrintedAt())->push($this->visa_approved_at)->filter()->min();
        $dates = ['visa_approved_at' => $visa, 'arrived_at' => $first('entry_date'), 'handed_over_at' => $first('handed_over_at')];
        $last = $this->lastWaitedFor();

        $status = match (true) {
            $workers->every('is_ptm', true) => 'closed',
            $workers->every(fn (VdrBatchWorker $worker) => $worker->stage() === null) => 'completed',
            $first('plks_printed_at') !== null => 'jim_received',
            $first('jim_submitted_at') !== null => 'jim_submitted',
            $dates['handed_over_at'] !== null => 'handed_over',
            $dates['arrived_at'] !== null => 'arrived',
            $visa !== null => 'visa_approved',
            default => 'submitted',
        };
        $this->update(['status' => $status] + $dates + [
            'completed_at' => $status === 'completed' ? $last : null,
            'closed_at' => $status === 'closed' ? $last : null,
            'close_reason' => $status === 'closed' ? 'None of the workers turned up (PTM).' : null,
        ]);

        match ($status) {
            'completed' => $this->endWith("{$event} Batch completed.", $by),
            'closed' => $this->endWith("{$event} None of the workers turned up: batch closed.", $by),
            default => VdrLog::event($this, $event, $by->name),
        };
    }

    /** Submitted to FWCMS under a CLAB quota: each worker uses a place in it, and has their FWCMS reference. */
    public function submitToFwcms(User $by, VdrQuota $quota, array $references, CarbonInterface $on): void
    {
        $this->recording(function () use ($by, $quota, $references, $on) {
            abort_unless($this->status === 'approved', 400);
            abort_unless(VdrQuota::availableFor($this)->whereKey($quota->id)->exists(), 400);

            foreach ($this->workers as $worker) {
                $worker->update(['fwcms_ref' => trim($references[$worker->id]), 'quota_approval_no' => $quota->approval_no]);
            }
            $this->update(['status' => 'submitted', 'clab_quota_id' => $quota->id, 'fwcms_submitted_at' => $on]);
            VdrLog::event($this, "Submitted to FWCMS under CLAB quota {$quota->approval_no}.", $by->name);
        });
    }

    /** Workers not here yet whose Calling Visa (CV) has not been printed: one who came on an eVisa needs none. */
    public function cvWaiting(): Collection
    {
        return $this->toArrive()->whereNull('cv_printed_at')->values();
    }

    /**
     * Calling Visas printed on $on: each worker's CV receipt, which workers may share. The first visa approves the
     * batch's; those still waiting are recorded later.
     *
     * @param  array<int, string>  $receipts  by batch worker ID, for those printed
     */
    public function recordVisa(User $by, array $receipts, CarbonInterface $on): void
    {
        $this->recording(function () use ($by, $receipts, $on) {
            $printed = $this->chosen($this->cvWaiting(), array_keys($receipts));
            $first = $this->status === 'submitted';
            $waited = $this->visaWaiting()->count();
            foreach ($printed as $worker) {
                $worker->update(['cv_receipt_no' => trim($receipts[$worker->id]), 'cv_printed_at' => $on]);
            }
            $this->moveOn($by, $first && $this->visaWaiting()->isEmpty() ? 'Calling Visa approved.'
                : ($first ? 'Calling Visa approved. ' : '').'CVs printed'.$this->visasSoFar($printed->count(), $waited));
        });
    }

    /** Workers still waiting for a visa, a Calling Visa or an eVisa. */
    public function visaWaiting(): Collection
    {
        return $this->workersAt('submitted');
    }

    /** " for 2 workers: 2 of 3 have a visa so far.", of either kind, once $now were printed. Before it, $waited had none. */
    private function visasSoFar(int $now, int $waited): string
    {
        $all = $this->workers->where('is_ptm', false)->count();
        $have = $all - $this->visaWaiting()->count();

        return " for {$now} ".str('worker')->plural($now).match (true) {
            $waited === 0, $now === $all => '.',
            $have === $all => ': all have a visa now.',
            default => ": {$have} of {$all} ".($have === 1 ? 'has' : 'have').' a visa so far.',
        };
    }

    /** Workers whose eVisa can be submitted now (not PTM nor gone, none submitted yet), or whose submitted one is not printed yet. */
    public function evisaWaiting(string $step): Collection
    {
        if (! $this->isWithFwcms()) {
            return new Collection;
        }
        $workers = $this->workers->where('is_ptm', false)->whereNull('no_plks_at')->whereNull('no_green_card_at');

        return ($step === 'submitted'
            ? $workers->whereNull('evisa_submitted_at')
            : $workers->whereNotNull('evisa_submitted_at')->whereNull('evisa_printed_at'))->values();
    }

    /**
     * The eVisas of $workerIds submitted, or printed, on $on. The first visa printed approves the batch's.
     *
     * @param  'submitted'|'printed'  $step
     * @param  list<int>  $workerIds
     */
    public function recordEvisa(User $by, string $step, array $workerIds, CarbonInterface $on): void
    {
        $this->recording(function () use ($by, $step, $workerIds, $on) {
            $workers = $this->chosen($this->evisaWaiting($step), $workerIds);
            $first = $step === 'printed' && $this->status === 'submitted';
            $waited = $this->visaWaiting()->count();
            $workers->each->update(["evisa_{$step}_at" => $on]);

            if ($step === 'printed' && $waited > 0) {
                $this->moveOn($by, ($first ? 'Visa approved. ' : '').'eVisas printed'.$this->visasSoFar($workers->count(), $waited));

                return;
            }
            // An outsource worker who came on a Calling Visa needs no eVisa
            $toCome = $this->evisaWaiting($step)->reject(fn (VdrBatchWorker $worker) => $this->workorder->isOutsource() && $worker->cv_printed_at !== null)->count();
            $done = $this->workers->whereNotNull("evisa_{$step}_at")->count();
            $this->moveOn($by, "eVisas {$step}".($this->progress($workers->count(), $done, $done + $toCome) ?? ': all of them now.'));
        });
    }

    /** " for 3 workers: 5 of 8 so far." for the tracking log, or null once $total of $all are done. */
    private function progress(int $now, int $total, int $all): ?string
    {
        return $total < $all ? " for {$now} ".str('worker')->plural($now).": {$total} of {$all} so far." : null;
    }

    /** "2 workers", by name up to three: "Agus Alwi and Budi Santoso". */
    private function named(SupportCollection $workers): string
    {
        return $workers->count() <= 3 ? $workers->pluck('name')->join(', ', ' and ') : $workers->count().' workers';
    }

    /** FWCMS rejected the batch. Its workers keep their quota places. */
    public function rejectByFwcms(User $by, string $reason, CarbonInterface $on): void
    {
        $reason = trim($reason);

        $this->recording(function () use ($by, $reason, $on) {
            abort_unless($this->status === 'submitted', 400);
            $this->update(['status' => 'rejected', 'rejected_at' => $on, 'reject_reason' => $reason]);
            $this->endWith("Rejected by FWCMS: {$reason}", $by);
        });
    }

    /** The kinds of visa, each with what is recorded of it. */
    public const VISAS = [
        'cv' => ['name' => 'Calling Visa', 'columns' => ['cv_receipt_no', 'cv_printed_at']],
        'evisa' => ['name' => 'eVisa', 'columns' => ['evisa_submitted_at', 'evisa_printed_at']],
    ];

    /** A visa (a VISAS key) recorded for the wrong worker, or with a wrong receipt or date, can be taken back until they arrive. */
    public function canUndoVisa(VdrBatchWorker $worker, string $kind): bool
    {
        return $this->isWithFwcms() && in_array($worker->stage(), ['submitted', 'visa_approved'], true)
            && array_filter($worker->only(self::VISAS[$kind]['columns'])) !== [];
    }

    /** $worker's visa of this $kind is to be recorded again. The batch's visa date is the first of those left. */
    public function undoVisa(User $by, VdrBatchWorker $worker, string $kind): void
    {
        $this->recording(function () use ($by, $worker, $kind) {
            $worker = $this->workers->findOrFail($worker->id);
            abort_unless($this->canUndoVisa($worker, $kind), 400);
            $worker->update(array_fill_keys(self::VISAS[$kind]['columns'], null));
            $this->visa_approved_at = null;
            $this->moveOn($by, self::VISAS[$kind]['name']." of {$worker->name} undone, to be recorded again.");
        });
    }

    /** Workers with a visa who are still to arrive. */
    public function arrivalWaiting(): Collection
    {
        return $this->workersAt('visa_approved');
    }

    /**
     * The workers in $ids arrived on $on. Those not in it are still to arrive, on a later date.
     *
     * @param  list<int|string>  $ids  batch worker IDs
     */
    public function recordArrival(User $by, CarbonInterface $on, array $ids): void
    {
        $this->recording(function () use ($by, $on, $ids) {
            $workers = $this->chosen($this->arrivalWaiting(), $ids);
            $workers->each->update(['entry_date' => $on]);

            // "2 workers arrived on 20 Nov 2026: 3 of 4 so far, 1 still to arrive."
            $came = $this->workers->whereNotNull('entry_date')->count();
            $ptm = $this->workers->where('is_ptm', true)->count();
            $left = $this->workers->count() - $came - $ptm;
            $this->moveOn($by, $workers->count().' '.str('worker')->plural($workers->count())." arrived on {$on->format('d M Y')}: {$came} of {$this->workers->count()}"
                .($left ? ' so far' : '').($ptm ? ", {$ptm} did not turn up (PTM)" : '').($left ? ", {$left} still to arrive." : '.'));
        });
    }

    /**
     * The workers in $ids will not come (PTM), as of $on: their places stay used. If none of the batch's workers came, it
     * is closed; if no other is waited for, it is complete.
     *
     * @param  list<int|string>  $ids  batch worker IDs
     */
    public function recordPtm(User $by, CarbonInterface $on, array $ids): void
    {
        $this->recording(function () use ($by, $on, $ids) {
            abort_unless($this->canRecordPtm(), 400);
            $workers = $this->chosen($this->toArrive(), $ids);
            $workers->each->update(['is_ptm' => true, 'ptm_at' => $on]);
            $this->moveOn($by, "Did not turn up (PTM): {$this->named($workers)}.");
        });
    }

    /**
     * Whether $worker, said not to have turned up, can be put back as still to arrive: while the batch is open, or when it
     * ended with them and a Super Admin undid its tick.
     */
    public function canUndoPtm(VdrBatchWorker $worker): bool
    {
        return $worker->is_ptm && ! $this->isDone()
            && ($this->isWithFwcms() || $this->status === 'completed' || ($this->status === 'closed' && $this->workers->every('is_ptm', true)));
    }

    /** $worker turned up after all, or was ticked by mistake: they are still to arrive again. */
    public function undoPtm(User $by, VdrBatchWorker $worker): void
    {
        $this->recording(function () use ($by, $worker) {
            $worker = $this->workers->findOrFail($worker->id);
            abort_unless($this->canUndoPtm($worker), 400);
            $worker->update(['is_ptm' => false, 'ptm_at' => null]);
            $this->moveOn($by, "PTM undone: {$worker->name} is still to arrive.");
        });
    }

    /** An arrival can be taken back until the handover: recorded by mistake, or of a worker who left before it. */
    public function canUndoArrival(VdrBatchWorker $worker): bool
    {
        return $this->isWithFwcms() && $worker->stage() === 'arrived';
    }

    /** $worker is still to arrive again, unless an open payment request would still pay for them (VdrBatchWorker::openPaymentProblem()). A contract made for them (outsource) no longer holds: a new one is made once they come. */
    public function undoArrival(User $by, VdrBatchWorker $worker): void
    {
        $this->recording(function () use ($by, $worker) {
            $worker = $this->workers->findOrFail($worker->id);
            abort_unless($this->canUndoArrival($worker) && $worker->openPaymentProblem() === null, 400);
            $hadContract = $worker->hasContract();
            $worker->update(['entry_date' => null, 'contract_months' => null, 'contract_starts_at' => null, 'contract_generated_at' => null, 'contract_generated_by' => null]);
            $this->moveOn($by, "Arrival undone: {$worker->name} is still to arrive.".($hadContract ? ' The contract made for them is taken back.' : ''));
        });
    }

    /** Workers who arrived and can be handed over: outsourced, once their contract is made. */
    public function handoverWaiting(): Collection
    {
        $arrived = $this->workersAt('arrived');

        return $this->workorder->isOutsource() ? $arrived->filter(fn (VdrBatchWorker $worker) => $worker->hasContract())->values() : $arrived;
    }

    /**
     * Why one of $workers can't be handed over yet, or null: their old record in Labour says they have not left, made
     * active again since they were applied for, say. They would have two workers there at once.
     *
     * @param  SupportCollection<int, VdrBatchWorker>  $workers
     */
    public function handoverProblem(SupportCollection $workers): ?string
    {
        $notLeft = Worker::notLeft($workers->pluck('passport_no')->all());
        foreach ($workers as $worker) {
            $record = $notLeft->first(fn (array $record) => $record['passport_no'] === Worker::cleanPassportNo($worker->passport_no) && $record['nationality'] === $worker->nationality);
            if ($record) {
                return "{$worker->name} can't be handed over yet: in Labour they are still {$record['still']}. Put that record right first, or untick them.";
            }
        }

        return null;
    }

    /**
     * Hand the workers in $ids over to the contractor: each becomes a worker in Labour of the workorder's type (Normal or
     * Outsource), with their biodata and VDR application (VdrBatchWorker::labourAttributes), employed by the contractor
     * from that day. Next they are submitted to JIM. Those not in it are handed over later.
     *
     * @param  list<int|string>  $ids  batch worker IDs
     */
    public function handOver(User $by, CarbonInterface $on, array $ids): void
    {
        $this->recording(function () use ($by, $on, $ids) {
            $workers = $this->chosen($this->handoverWaiting(), $ids)->load('batch');
            abort_if($this->handoverProblem($workers) !== null, 400);
            $contractor = $this->workorder->contractor;
            $outsource = $this->workorder->isOutsource();

            foreach ($workers as $worker) {
                // Outsourced workers are on the contract from the handover date, then go back to CLAB
                $contractEnd = $outsource ? OutsourceContract::end($on, $worker->contract_months) : null;
                $labour = Worker::create([
                    'contractor_id' => $contractor->id,
                    'type' => $this->workorder->worker_type,
                    'status' => 'active',
                    'substatus' => 'Hired',
                    'contract_expires_at' => $contractEnd,
                ] + $worker->labourAttributes());
                $labour->setTrades($worker->labourTrades());
                $labour->employments()->create(['contractor_id' => $contractor->id, 'started_at' => $on]);
                $labour->takeOverFromOldRecords($this, $on);
                $worker->update(['worker_id' => $labour->id, 'handed_over_at' => $on] + ($contractEnd ? ['contract_starts_at' => $on] : []));
                PaymentRequestWorker::where('vdr_batch_worker_id', $worker->id)->update(['worker_id' => $labour->id]);
                if ($contractEnd) {
                    WorkerContract::startFor([$labour], $contractor->id, $on, $worker->contract_months, ['vdr_batch_id' => $this->id], $by->name);
                }
            }
            $contractor->update(['workers' => $contractor->workerRecords()->count()]);

            $count = $workers->count();
            $periods = $outsource ? $workers->unique('contract_months')->map(fn (VdrBatchWorker $worker) => OutsourceContract::periodLabel($worker->contract_months)
                .", due back with CLAB by {$worker->contractEndsAt()->format('d M Y')}")->join('; ') : '';
            $this->moveOn($by, "Handed over to the contractor: {$count} ".str('worker')->plural($count).' added to Labour.'
                .($periods !== '' ? " On contract for {$periods}." : ''));
        });
    }

    // ----- Outsource contract -----

    /** Outsourced workers who arrived and have no contract yet: staff generate it before their handover. */
    public function contractWaiting(): Collection
    {
        return $this->workorder->isOutsource()
            ? $this->workersAt('arrived')->reject(fn (VdrBatchWorker $worker) => $worker->hasContract())->values()
            : new Collection;
    }

    /**
     * Record the contract of the workers in $ids, planned to start on $startsOn for $months months (the handover date
     * sets the final dates).
     *
     * @param  list<int|string>  $ids  batch worker IDs
     */
    public function generateContract(User $by, CarbonInterface $startsOn, array $ids, int $months = OutsourceContract::MONTHS): void
    {
        $this->recording(function () use ($by, $startsOn, $ids, $months) {
            $workers = $this->chosen($this->contractWaiting(), $ids);
            $workers->each->update([
                'contract_months' => $months, 'contract_starts_at' => $startsOn,
                'contract_generated_at' => now(), 'contract_generated_by' => $by->name,
            ]);
            $for = $workers->count() === $this->workers->count() ? '' : " for {$this->named($workers)}";
            VdrLog::event($this, "Contract generated{$for}: ".OutsourceContract::periodLabel($months)." with {$this->workorder->contractor->name}, planned from {$startsOn->format('d M Y')}.", $by->name);
        });
    }

    /** When the first of the workers still on the contract must be back with CLAB. */
    public function returnDueAt(): ?CarbonInterface
    {
        return $this->placedContracts->first()?->ends_at;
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

    /** Outsource batches with workers due back with CLAB within 60 days, or overdue, and still placed. */
    public function scopeDueBackToClab(Builder $query): Builder
    {
        return $query->whereHas('placedContracts', fn (Builder $contract) => $contract->whereDate('worker_contracts.ends_at', '<=', today()->addDays(60)));
    }

    /** With due_back_at: when the first of its workers still on the contract is due back. */
    public function scopeWithDueBack(Builder $query): Builder
    {
        return $query->withMin('placedContracts as due_back_at', 'ends_at');
    }

    // ----- First work permit: JIM, PLKS and green card -----

    /** Workers handed over who are still to be submitted to JIM. */
    public function jimWaiting(): Collection
    {
        return $this->workersAt('handed_over');
    }

    /**
     * The workers in $ids were submitted to Immigration (JIM) on $on, for their first work permits (PLKS).
     *
     * @param  list<int|string>  $ids  batch worker IDs
     */
    public function submitToJim(User $by, CarbonInterface $on, array $ids): void
    {
        $this->recording(function () use ($by, $on, $ids) {
            $workers = $this->chosen($this->jimWaiting(), $ids);
            $workers->each->update(['jim_submitted_at' => $on]);
            $this->moveOn($by, "Submitted to JIM on {$on->format('d M Y')}".$this->soFar($workers->count(), 'jim_submitted_at'));
        });
    }

    /** Workers submitted to JIM and paid for, whose work permit (PLKS) has not come back yet. */
    public function plksWaiting(): Collection
    {
        return $this->workersAt('jim_submitted')->whereNotNull('plks_paid_at')->values();
    }

    /**
     * Work permits (PLKS) received from JIM on $on: each is recorded on the worker in Labour.
     *
     * @param  array<int, array{permit_no: string, expires_at: string}>  $permits  by batch worker ID, for those received
     */
    public function recordPermits(User $by, array $permits, CarbonInterface $on): void
    {
        $this->recording(function () use ($by, $permits, $on) {
            $received = $this->chosen($this->plksWaiting(), array_keys($permits));
            foreach ($received as $worker) {
                Worker::replacing("VDR batch {$this->batch_no}", fn () => $worker->labourWorker?->update(['permit_no' => trim($permits[$worker->id]['permit_no']), 'permit_expires_at' => $permits[$worker->id]['expires_at']]));
                $worker->update(['plks_printed_at' => $on]);
            }
            $this->moveOn($by, 'PLKS received from JIM'.$this->soFar($received->count(), 'plks_printed_at'));
        });
    }

    /**
     * Workers with their PLKS whose green card (GC) is still to be processed, once the money to pay CIDB is transferred;
     * or whose employer can pay CIDB instead, as no payment was asked for; or whose green card was processed and is still
     * to be received: it must be recorded as processed first (CLAB, 29 Dec 2026).
     *
     * @param  'processed'|'employer'|'received'  $step
     */
    public function greenCardWaiting(string $step): Collection
    {
        if ($step === 'employer') {
            return $this->paymentWaiting('green_card');
        }
        $this->workers->loadMissing('paymentRequests');

        return $this->workersAt('jim_received')->filter(fn (VdrBatchWorker $worker) => $step === 'received'
            ? $worker->green_card_processed_at !== null
            : $worker->isAtGreenCard() && $worker->greenCardTransferredOn() !== null)->values();
    }

    /**
     * The CIDB green cards of the workers in $ids were processed, on one $proformaInvoice (if known), with the money
     * transferred or paid by the employer; or received; on $on. The batch is complete once no worker is waited for, as of
     * the last one.
     *
     * @param  'processed'|'employer'|'received'  $step
     * @param  list<int|string>  $ids  batch worker IDs
     */
    public function recordGreenCards(User $by, string $step, CarbonInterface $on, array $ids, ?string $proformaInvoice = null): void
    {
        $proformaInvoice = $step !== 'received' && trim((string) $proformaInvoice) !== '' ? trim($proformaInvoice) : null;

        $this->recording(function () use ($by, $step, $on, $ids, $proformaInvoice) {
            $workers = $this->chosen($this->greenCardWaiting($step), $ids);
            $done = $step === 'received' ? 'received' : 'processed';
            $workers->each->update(["green_card_{$done}_at" => $on] + ($proformaInvoice ? ['proforma_invoice' => $proformaInvoice] : []) + ($step === 'employer' ? ['green_card_by_employer' => true] : []));
            $this->moveOn($by, "Green cards {$done}".($proformaInvoice ? " on proforma invoice {$proformaInvoice}" : '').$this->soFar($workers->count(), "green_card_{$done}_at")
                .($step === 'employer' ? ' Paid by the employer.' : ''));
            if ($step === 'processed') {
                $this->greenCardProofChanged($workers);
            }
        });
    }

    // ----- What CLAB pays for: payment requests (PaymentRequest) -----

    /**
     * Its workers a payment for $purpose (PaymentRequest::PURPOSES) can be asked for now, at one of $stages if given.
     *
     * @param  ?list<string>  $stages  VdrBatchWorker::STAGES
     * @return Collection<int, VdrBatchWorker>
     */
    public function paymentWaiting(string $purpose, ?array $stages = null): Collection
    {
        if (! $this->isWithFwcms()) {
            return new Collection;
        }
        $this->workers->loadMissing('paymentRequests');

        return $this->workers->filter(fn (VdrBatchWorker $worker) => $worker->canBePaidFor($purpose, $stages))->values();
    }

    /** What a new payment request from its page starts with, a PaymentRequest::PURPOSES key: what some of its workers wait for, or null when none can be asked for. */
    public function nextPayment(): ?string
    {
        return collect(['lanjutan', 'green_card', 'fomema', 'fomema_appeal'])->first(fn (string $purpose) => $this->paymentWaiting($purpose)->isNotEmpty());
    }

    /** A new payment request for $purpose (PaymentRequest::PURPOSES), with its workers ticked. */
    public function paymentPage(string $purpose): string
    {
        return PaymentRequest::pageIn(self::MODULE, 'create', ['for' => $purpose, 'batch' => $this->id]);
    }

    /** @return Builder<PaymentRequest> the payment requests its workers are on, the latest first */
    public function paymentRequests(): Builder
    {
        return PaymentRequest::whereHas('lines', fn (Builder $line) => $line->whereIn('vdr_batch_worker_id', $this->workers()->reorder()->select('id')))->latest('id');
    }

    /** Finance paid a PLKS request (PaymentRequest::markPaid): Immigration have the money, so its workers here wait for their PLKS. */
    public function lanjutanPaid(PaymentRequest $request, User $by, CarbonInterface $on): void
    {
        $this->recording(function () use ($request, $by, $on) {
            $workers = $this->workersAt('jim_submitted')->whereNull('plks_paid_at')->whereIn('id', $request->renewalWorkerIds());
            if ($workers->isNotEmpty()) {
                $workers->each->update(['plks_paid_at' => $on]);
                $this->moveOn($by, "PLKS paid ({$request->reference_no}){$this->forWhom($workers)}. Waiting for Immigration.");
            }
        });
    }

    /** @return Collection<int, VdrBatchWorker> its workers at $step of a renewal's (PaysForWorkers): gc_transferred, the money for their green cards transferred and CIDB still to pay */
    public function workersAtStep(string $step): Collection
    {
        return $step === 'gc_transferred' ? $this->greenCardWaiting('processed') : new Collection;
    }

    /** As a renewal's (PaysForWorkers::processGreenCards()): CIDB is paid in CIMS for the workers in $ids. */
    public function processGreenCards(User $by, CarbonInterface $on, ?string $proformaInvoice, bool $byEmployer, array $ids): void
    {
        $this->recordGreenCards($by, $byEmployer ? 'employer' : 'processed', $on, $ids, $proformaInvoice);
    }

    /** " for Agus Alwi and Budi Santoso", or " for 5 workers": nothing when it is every worker of the batch. */
    public function forWhom(SupportCollection $workers): string
    {
        return $workers->count() === $this->workers->count() ? '' : " for {$this->named($workers)}";
    }

    /** The proforma invoice of $workers was keyed in, or won't come: their payment requests may be complete. */
    private function greenCardProofChanged(Collection $workers): void
    {
        $workers->load('paymentRequests')->map->paymentFor('green_card')->filter()->unique('id')->each->proofAdded();
    }

    /** " for 1 worker: 1 of 2 so far.", or " for 2 workers." once all who can have $date have it: not PTM, nor left before it, nor with a green card received but never recorded as processed, as some in legacy. */
    private function soFar(int $now, string $date): string
    {
        $done = $this->workers->whereNotNull($date)->count();
        $out = $this->workers->filter(fn (VdrBatchWorker $worker) => $worker->{$date} === null && ($worker->is_ptm || $worker->no_plks_at !== null || $worker->no_green_card_at !== null || $worker->green_card_received_at !== null))->count();

        return $this->progress($now, $done, $this->workers->count() - $out) ?? " for {$done} ".str('worker')->plural($done).'.';
    }

    /** Workers waited for who can be said to get no $paper (VdrBatchWorker::NONE_TO_COME). */
    public function canGetNone(string $paper): Collection
    {
        return collect(VdrBatchWorker::NONE_TO_COME[$paper]['stages'])->reduce(fn (Collection $workers, string $stage) => $workers->concat($this->workersAt($stage)), new Collection)->sortBy('id')->values();
    }

    /**
     * $worker, handed over, left before their $paper (VdrBatchWorker::NONE_TO_COME) came, so none will, as of $on: the
     * batch no longer waits for it. Their place stays used, and their record in Labour is changed there. If no other
     * worker is waited for, the batch is complete. Not while an open payment request would still pay for them
     * (VdrBatchWorker::openPaymentProblem()).
     */
    public function recordNone(User $by, VdrBatchWorker $worker, string $paper, string $reason, CarbonInterface $on): void
    {
        $reason = trim($reason);

        $this->recording(function () use ($by, $worker, $paper, $reason, $on) {
            $none = VdrBatchWorker::NONE_TO_COME[$paper];
            $worker = $this->chosen($this->canGetNone($paper), [$worker->id])->first();
            abort_unless($worker->openPaymentProblem() === null, 400);
            $worker->update([$none['at'] => $on, $none['reason'] => $reason]);
            $this->moveOn($by, "No {$none['name']} will come for {$worker->name}: {$reason}".(preg_match('/[.!?]$/', $reason) ? '' : '.'));
            $this->greenCardProofChanged(new Collection([$worker]));
        });
    }

    /**
     * Whether $worker, said to get no $paper, can wait for it again: while the batch is open, or when it ended with them
     * and a Super Admin undid its tick.
     */
    public function canUndoNone(VdrBatchWorker $worker, string $paper): bool
    {
        return $worker->{VdrBatchWorker::NONE_TO_COME[$paper]['at']} !== null && $worker->worker_id !== null && ! $this->isDone()
            && ($this->isWithFwcms() || $this->status === 'completed');
    }

    /** $worker's $paper will come after all, or they were marked by mistake: the batch waits for it again. */
    public function undoNone(User $by, VdrBatchWorker $worker, string $paper): void
    {
        $this->recording(function () use ($by, $worker, $paper) {
            $none = VdrBatchWorker::NONE_TO_COME[$paper];
            $worker = $this->workers->findOrFail($worker->id);
            abort_unless($this->canUndoNone($worker, $paper), 400);
            $worker->update([$none['at'] => null, $none['reason'] => null]);
            $this->moveOn($by, "No {$none['name']} undone: {$worker->name}'s {$none['name']} is still to come.");
        });
    }

    public function canClose(): bool
    {
        return in_array($this->status, self::CLOSABLE_STAGES, true);
    }

    /** Closed before the first worker arrives. Its workers keep their quota places. */
    public function close(User $by, string $reason, CarbonInterface $on): void
    {
        $reason = trim($reason);

        $this->recording(function () use ($by, $reason, $on) {
            abort_unless($this->canClose(), 400);
            $this->update(['status' => 'closed', 'closed_at' => $on, 'close_reason' => $reason]);
            $this->endWith("Batch closed: {$reason}", $by);
            $this->closeNotices();
        });
    }

    // ----- Bulk Edit: what was recorded of its workers, put right -----

    /** What can be put right of its workers once they are with FWCMS: a batch worker's columns, as the page names them. */
    public const CORRECTABLE = [
        'biodata_type' => 'Biodata type', 'recruiter_id' => 'Recruiter', 'fwcms_ref' => 'FWCMS ref.', 'cv_receipt_no' => 'CV receipt', 'cv_printed_at' => 'CV printed',
        'evisa_submitted_at' => 'eVisa submitted', 'evisa_printed_at' => 'eVisa printed', 'entry_date' => 'Entry date', 'jim_submitted_at' => 'Submitted to JIM', 'plks_printed_at' => 'Received from JIM',
        'green_card_processed_at' => 'Green card processed', 'proforma_invoice' => 'Proforma invoice', 'green_card_received_at' => 'Green card received',
    ];

    /** Those a step records, with the date that says it was: until then there is nothing to put right. */
    private const RECORDED_BY = [
        'cv_receipt_no' => 'cv_printed_at', 'cv_printed_at' => 'cv_printed_at', 'evisa_submitted_at' => 'evisa_submitted_at',
        'evisa_printed_at' => 'evisa_printed_at', 'entry_date' => 'entry_date', 'jim_submitted_at' => 'jim_submitted_at', 'plks_printed_at' => 'plks_printed_at',
        'green_card_processed_at' => 'green_card_processed_at', 'proforma_invoice' => 'green_card_processed_at', 'green_card_received_at' => 'green_card_received_at',
    ];

    /** Those the worker's record in Labour got at the handover, by its column there. */
    private const COPIED_TO_LABOUR = [
        'biodata_type' => 'biodata_type', 'recruiter_id' => 'recruiter_id', 'fwcms_ref' => 'fwcms_ref', 'cv_receipt_no' => 'cv_receipt_no', 'entry_date' => 'entered_at',
    ];

    /** Whether what was recorded can be put right: from FWCMS on, and on a completed batch once a Super Admin undid its tick. */
    public function canCorrect(): bool
    {
        return ! $this->isDone() && ($this->isWithFwcms() || $this->status === 'completed');
    }

    /**
     * What can be put right for all of $workers at once: a step's date only where it is recorded for each of them.
     *
     * @param  Collection<int, VdrBatchWorker>  $workers
     * @return array<string, string> of CORRECTABLE
     */
    public function correctable(Collection $workers): array
    {
        return array_filter(self::CORRECTABLE, fn (string $column): bool => ! isset(self::RECORDED_BY[$column])
            || $workers->every(fn (VdrBatchWorker $worker): bool => $worker->{self::RECORDED_BY[$column]} !== null), ARRAY_FILTER_USE_KEY);
    }

    /**
     * What is wrong with $changes for $workers, by the column changed: a date out of order with another of a worker's.
     * Only what changes is checked, so a gap from before doesn't stop another correction.
     *
     * @param  Collection<int, VdrBatchWorker>  $workers
     * @param  array<string, string>  $changes  by CORRECTABLE column, a date as Y-m-d
     * @return array<string, string>
     */
    public function correctionProblems(Collection $workers, array $changes): array
    {
        $problems = [];
        $workers->loadMissing('paymentRequests');
        foreach ($workers as $worker) {
            $after = $worker->replicate()->fill($changes);
            $dates = [
                'submitted to FWCMS' => [$this->fwcms_submitted_at, []],
                'CV printed' => [$after->cv_printed_at, ['cv_printed_at']],
                'eVisa submitted' => [$after->evisa_submitted_at, ['evisa_submitted_at']],
                'eVisa printed' => [$after->evisa_printed_at, ['evisa_printed_at']],
                'their visa' => [$after->visaPrintedAt(), ['cv_printed_at', 'evisa_printed_at']],
                'the arrival' => [$after->entry_date, ['entry_date']],
                'the contract start' => [$after->handed_over_at ? null : $after->contract_starts_at, []],
                'the handover' => [$after->handed_over_at, []],
                'submitted to JIM' => [$after->jim_submitted_at, ['jim_submitted_at']],
                'the PLKS payment' => [$after->plks_paid_at, []],
                'received from JIM' => [$after->plks_printed_at, ['plks_printed_at']],
                'the money was transferred' => [$worker->greenCardTransferredOn(), []],
                'green card processed' => [$after->green_card_processed_at, ['green_card_processed_at']],
                'green card received' => [$after->green_card_received_at, ['green_card_received_at']],
            ];
            foreach ([
                ['submitted to FWCMS', 'CV printed'], ['submitted to FWCMS', 'eVisa submitted'], ['eVisa submitted', 'eVisa printed'], ['their visa', 'the arrival'],
                ['the arrival', 'the contract start'], ['the arrival', 'the handover'], ['the handover', 'submitted to JIM'],
                ['submitted to JIM', 'the PLKS payment'], ['the PLKS payment', 'received from JIM'], ['the money was transferred', 'green card processed'],
                ['submitted to JIM', 'received from JIM'], ['received from JIM', 'green card processed'], ['received from JIM', 'green card received'], ['green card processed', 'green card received'],
            ] as [$first, $then]) {
                [$earlier, $later] = [$dates[$first][0], $dates[$then][0]];
                $changed = array_values(array_intersect([...$dates[$then][1], ...$dates[$first][1]], array_keys($changes)))[0] ?? null;
                if ($changed !== null && $earlier && $later && $earlier->gt($later)) {
                    $problems[$changed] ??= "{$worker->name}: {$then} ({$later->format('d M Y')}) can't be before {$first} ({$earlier->format('d M Y')}).";
                }
            }
        }

        return $problems;
    }

    /**
     * $changes put right for the workers in $ids. A worker's record in Labour follows where it still has what was wrong. The batch's own dates follow too, and it stays where it is: nothing is recorded or taken back.
     *
     * @param  list<int|string>  $ids  batch worker IDs
     * @param  array<string, string>  $changes  by CORRECTABLE column, a date as Y-m-d
     */
    public function correct(User $by, array $ids, array $changes): void
    {
        $this->recording(function () use ($by, $ids, $changes) {
            abort_unless($this->canCorrect() && $changes !== [], 400);
            $workers = $this->chosen($this->workers, $ids)->load('labourWorker', 'recruiter');
            abort_if(array_diff_key($changes, $this->correctable($workers)) !== [] || $this->correctionProblems($workers, $changes) !== [], 400);

            $was = collect($changes)->map(fn (string $value, string $column) => $workers->map(fn (VdrBatchWorker $worker) => self::correctionShown($column, $worker->{$column}))->unique()->values());
            foreach ($workers as $worker) {
                $this->correctWorker($worker, $changes);
            }

            $dates = [];
            if (array_intersect_key($changes, ['cv_printed_at' => true, 'evisa_printed_at' => true])) {
                $dates['visa_approved_at'] = $this->workers->map(fn (VdrBatchWorker $worker) => $worker->visaPrintedAt())->filter()->min();
            }
            if (isset($changes['entry_date'])) {
                $dates['arrived_at'] = $this->workers->pluck('entry_date')->filter()->min();
            }
            if (array_intersect_key($changes, ['plks_printed_at' => true, 'green_card_received_at' => true]) && $this->status === 'completed') {
                $dates['completed_at'] = $this->lastWaitedFor();
            }
            $this->update($dates);
            if (isset($changes['proforma_invoice'])) {
                $this->greenCardProofChanged($workers);
            }

            VdrLog::event($this, "Corrected for {$this->named($workers)}: ".collect($changes)
                ->map(fn (string $value, string $column) => self::CORRECTABLE[$column].' now '.self::correctionShown($column, $value)
                    .' (was '.($was[$column]->count() > 3 ? 'different for each' : $was[$column]->join(', ', ' or ')).')')->join('; ').'.', $by->name);
        });
    }

    /** $worker changed to $changes, with their record in Labour where it still has what was wrong. */
    private function correctWorker(VdrBatchWorker $worker, array $changes): void
    {
        $was = $worker->only(array_keys($changes));
        $worker->update($changes);
        $labour = array_filter(array_intersect_key(self::COPIED_TO_LABOUR, $changes),
            fn (string $theirs, string $column): bool => $worker->labourWorker !== null && $worker->labourWorker->{$theirs} == $was[$column], ARRAY_FILTER_USE_BOTH);
        if ($labour !== []) {
            $worker->labourWorker->update(collect($labour)->mapWithKeys(fn (string $theirs, string $column) => [$theirs => $changes[$column]])->all());
        }
    }

    /** A CORRECTABLE column's value as people read it, for the tracking log. */
    private static function correctionShown(string $column, mixed $value): string
    {
        return match (true) {
            $value === null || $value === '' => 'blank',
            $column === 'biodata_type' => VdrBiodata::TYPES[$value] ?? (string) $value,
            $column === 'recruiter_id' => Recruiter::find($value)?->name ?? (string) $value,
            $value instanceof CarbonInterface => $value->format('d M Y'),
            (self::RECORDED_BY[$column] ?? null) === $column => Carbon::parse($value)->format('d M Y'),
            default => (string) $value,
        };
    }

    /** The last date on which a worker stopped being waited for: their green card, no PLKS or green card to come, or PTM. The PLKS ended a batch until 29 Dec 2026. */
    private function lastWaitedFor(): ?CarbonInterface
    {
        return $this->workers->flatMap(fn (VdrBatchWorker $worker) => [$worker->plks_printed_at, $worker->green_card_received_at, $worker->no_plks_at, $worker->no_green_card_at, $worker->ptm_at])->filter()->max();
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
            'insurance' => $this->insured()->isNotEmpty(),
            'handover' => (bool) $this->handed_over_at,
            'pengesahan' => $this->letterParts($letter)->isNotEmpty(),
            'contract' => $this->workers->contains(fn (VdrBatchWorker $worker) => $worker->hasContract()),
            default => false,
        };
    }

    /**
     * The workers the Insurance Purchase is for: with a visa to come on, and not PTM.
     *
     * @return SupportCollection<int, VdrBatchWorker>
     */
    private function insured(): SupportCollection
    {
        return $this->workers->toBase()->filter(fn (VdrBatchWorker $worker) => ! $worker->is_ptm && $worker->visaPrintedAt() !== null);
    }

    /**
     * The papers a letter prints as, its workers' dates being different: the Insurance Purchase is one for each day visas
     * were printed on, the Handover and Confirmation Letters for each handover date, and the contract for each period,
     * planned or final; each with its workers. The latest is last. Lampiran A is one for the batch (null). The
     * Confirmation Letter asks for the workers' PLKS, so it leaves out those who will get none.
     *
     * @return ?SupportCollection<string, array{label: string, workers: SupportCollection<int, VdrBatchWorker>}>
     */
    public function letterParts(string $letter): ?SupportCollection
    {
        $workers = $this->workers->toBase();

        return match ($letter) {
            'insurance' => $this->insured()
                ->groupBy(fn (VdrBatchWorker $worker) => $worker->visaPrintedAt()->toDateString())->sortKeys()
                ->map(fn (SupportCollection $workers) => ['label' => $workers[0]->visaPrintedAt()->format('d M Y'), 'workers' => $workers]),
            'handover', 'pengesahan' => $workers->whereNotNull('handed_over_at')
                ->reject(fn (VdrBatchWorker $worker) => $letter === 'pengesahan' && $worker->no_plks_at !== null)
                ->groupBy(fn (VdrBatchWorker $worker) => $worker->handed_over_at->toDateString())->sortKeys()
                ->map(fn (SupportCollection $workers) => ['label' => $workers[0]->handed_over_at->format('d M Y'), 'workers' => $workers]),
            'contract' => $workers->filter(fn (VdrBatchWorker $worker) => $worker->hasContract())
                ->groupBy(fn (VdrBatchWorker $worker) => $worker->contractPart())->sortKeys()
                ->map(fn (SupportCollection $workers) => [
                    'label' => ($workers[0]->contract_months === OutsourceContract::MONTHS ? '' : OutsourceContract::periodLabel($workers[0]->contract_months).' ')
                        .'from '.$workers[0]->contract_starts_at->format('d M Y').($workers[0]->handed_over_at ? '' : ' (planned)'),
                    'workers' => $workers,
                ]),
            default => null,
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

    // ----- Rejected in approval (ClosesOffRejection) -----

    /** Not 'rejected': that is FWCMS's, which this batch never reached. */
    protected function rejectedStatus(): string
    {
        return 'rejected_in_approval';
    }

    /** Giving its quota places back, the one time a batch does: every other one uses its places for good. */
    public function undoChoices(): array
    {
        $count = $this->workers()->count();

        return $count === 0 ? [] : ['places' => [
            'label' => 'Give the quota places back',
            'text' => $count.' '.str('place')->plural($count).' in workorder '.$this->workorder->workorder_no.' '.($count === 1 ? 'is' : 'are').' free again, and '
                .($count === 1 ? 'its worker' : 'its workers').' can be applied for in another batch.',
            'otherwise' => 'Its workers keep their quota places, and can\'t be applied for in another batch.',
        ]];
    }

    /** Its workers stay listed on the batch, and each can be applied for again (VdrBatchWorker::passportProblem()). */
    protected function undo(array $ticked, User $by): void
    {
        if (! in_array('places', $ticked, true)) {
            return;
        }

        $count = $this->workers()->count();
        $this->update(['places_released_at' => now(), 'places_released_by' => $by->name]);
        $this->logEvent($count.' quota '.str('place')->plural($count).' given back. '.($count === 1 ? 'Its worker' : 'Its workers').' can be applied for again.', $by->name);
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

    /** Completed, rejected in approval and closed off, rejected by FWCMS or closed: it is ticked as done. */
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

    protected function logEvent(string $remarks, string $by): void
    {
        VdrLog::event($this, $remarks, $by);
    }

    /**
     * Operation: those who tick Received or Processed, told when the batch comes back to them or is approved.
     *
     * @return SupportCollection<int, User>
     */
    protected function operation(): SupportCollection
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
        Notifier::send($users->reject(fn (User $user) => in_array($user->id, $skip, true))->values(), $this->approvalNotice($title, $text, $color));
    }

    protected function approvalNotice(string $title, string $text, string $color): Notification
    {
        return new VdrBatchNotice($this, $title, $text, $color);
    }

    /** Once someone acts, the notices about what was waiting are done with. */
    protected function closeNotices(): void
    {
        DatabaseNotification::query()->where('type', VdrBatchNotice::class)->where('data->vdr_batch_id', $this->id)->whereNull('read_at')->update(['read_at' => now()]);
    }
}
