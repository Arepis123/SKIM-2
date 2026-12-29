<?php

namespace App\Models;

use App\Models\Concerns\AsksAboutRunaways;
use App\Models\Concerns\CanBeMarkedDone;
use App\Models\Concerns\HasTags;
use App\Models\Concerns\ProcessedThenApproved;
use App\Notifications\OutsourceRenewalNotice;
use App\Support\OutsourceContract;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Outsource renewal: renewing the work permits of CLAB's outsource workers, as the legacy outsource renewal workorder
 * kept it. Extension (the PLKS renewal's staff) open one for an arrival batch (ArrivalBatch), as its workers' permits
 * end on one day; a worker of another batch can join it. One renewal holds one nationality, so a batch from two
 * countries opens two. A worker who moved to another contractor stays in: the renewal is CLAB's, not a contractor's.
 *
 * CLAB does the FOMEMA medical itself: Extension register the workers on the FOMEMA portal, ask Finance to pay it for
 * them (a FOMEMA payment request, only once registered) and key in each result (FOMEMA_ACTIONS). Registering the first
 * worker moves a draft to FOMEMA started (the user, 23 Dec 2026), still a draft to change and process. An unfit worker, or one still unfit after an
 * appeal, is sent home (COM, processed in the e-CLAB portal): they leave the renewal (sendHome()).
 *
 * Operation tick Processed on it, as on a PLKS renewal, which sends it for approval (ProcessedThenApproved), even with
 * FOMEMA results still to come: those workers follow later. Its workers are Renewal In-Progress from then.
 * Once approved, each worker goes on alone, in the legacy order (WORKER_STAGES): submitted on FWCMS (FOMEMA
 * suitable only; a worker Immigration hold up is put on hold, HOLD_REASONS), the Lanjutan payment requested and paid
 * (PaymentRequest, at most RM 50,000 each, so split), Immigration's result (the ePass and a new permit, or not
 * renewed), the CIDB temporary pass, and last the ePass and the TP uploaded to e-CLAB for the contractor, or, for a
 * worker back with CLAB, kept by CLAB. The renewal's stage is its least advanced worker's, those on hold left out.
 * A renewed worker with a contractor then gets a new outsource contract (makeContracts()), whether or not the renewal
 * is done.
 */
class OutsourceRenewal extends Model
{
    use AsksAboutRunaways, CanBeMarkedDone, HasTags;
    use ProcessedThenApproved {
        undoChoices as private renewalUndoChoices;
        undoNotes as private renewalUndoNotes;
        undo as private undoRenewal;
    }

    protected $guarded = [];

    /** The module (User::MODULES) its staff open. */
    public const MODULE = 'renewal';

    /**
     * A batch is due once its permits end within this many months: the dashboard shows it, and a worker whose permit
     * ends later is left unticked when the renewal is opened. Legacy opened them 2½ to 4½ months before.
     */
    public const DUE_WITHIN_MONTHS = 5;

    /** A worker on hold this many days is followed up, as in the PLKS renewal. */
    public const HOLD_DAYS = PermitRenewal::HOLD_DAYS;

    /** Renewals to follow up (scopeFollowUp()). */
    public const FOLLOW_UPS = [
        'fomema' => 'FOMEMA result to come',
        'held' => 'Worker on hold over '.self::HOLD_DAYS.' days',
        'unpaid' => 'Payment request not paid',
        'overdue' => 'Past the permit end date',
    ];

    public const STAGES = [
        'draft' => ['label' => 'Draft', 'color' => 'zinc'],
        'fomema' => ['label' => 'FOMEMA started', 'color' => 'cyan'],
        'in_approval' => ['label' => 'In approval', 'color' => 'amber'],
        'approved' => ['label' => 'Approved', 'color' => 'teal'],
        'submitted' => ['label' => 'Submitted on FWCMS', 'color' => 'blue'],
        'paid' => ['label' => 'Paid', 'color' => 'sky'],
        'epass_received' => ['label' => 'ePass received', 'color' => 'indigo'],
        'tp_received' => ['label' => 'TP CIDB received', 'color' => 'violet'],
        'approval_rejected' => ['label' => 'Rejected: to close off', 'color' => 'red'],
        'completed' => ['label' => 'Completed', 'color' => 'green'],
        'rejected' => ['label' => 'Rejected', 'color' => 'red'],
        'closed' => ['label' => 'Closed', 'color' => 'zinc'],
    ];

    /** Why Immigration hold a worker up, as in the PLKS renewal. */
    public const HOLD_REASONS = PermitRenewal::HOLD_REASONS;

    /** Stages a renewal ends in. */
    public const ENDED_STAGES = ['completed', 'rejected', 'closed'];

    /** A worker's stages after the approval, in order (OutsourceRenewalWorker::stage). */
    public const WORKER_STAGES = ['approved', 'submitted', 'paid', 'epass_received', 'tp_received', 'completed'];

    /**
     * After the approval: what staff record next for the workers at each stage, in a modal on the renewal page or
     * on a page of its own ('page'). 'text' is the one line shown; 'info' the points behind it, in an Info tooltip.
     */
    public const NEXT_ACTIONS = [
        'approved' => ['action' => 'Submit on FWCMS', 'icon' => 'send', 'modal' => 'outsource-fwcms',
            'text' => 'Submit the workers FOMEMA found suitable on the FWCMS portal, then record the date.',
            'info' => ['A worker still waiting for FOMEMA follows once their result is in.', 'If Immigration hold a worker up (Special Pass, Senarai Syak or details to amend), put them on hold to submit later. The others don\'t wait.']],
        'submitted' => ['action' => 'Request payment', 'icon' => 'banknote', 'page' => 'outsource-renewals.payment',
            'text' => 'Ask for the Lanjutan payment, so Immigration renew the permits.',
            'info' => ['One request is at most RM 50,000: SKIM splits the workers over as many as it takes.', 'Once Finance mark a request paid, its workers wait for the ePass.']],
        'paid' => ['action' => 'Record ePass result', 'icon' => 'stamp', 'page' => 'outsource-renewals.epass',
            'text' => "Record each worker's result as the ePass comes in.",
            'info' => ['Their new permit date, or that it was not renewed.', 'A renewed permit is saved on the worker\'s record.']],
        'epass_received' => ['action' => 'Record CIDB temporary pass', 'icon' => 'inbox', 'modal' => 'outsource-tp',
            'text' => 'Record the date each TP came from CIDB CIMS.'],
        'tp_received' => ['action' => 'Upload to e-CLAB', 'icon' => 'upload', 'modal' => 'outsource-eclab',
            'text' => 'Upload the ePass and the TP to e-CLAB for the contractor, then record the date.',
            'info' => ['A worker back with CLAB needs no upload: CLAB keeps the ePass and the TP.']],
    ];

    /** A worker's FOMEMA medical (OutsourceRenewalWorker::fomema_status); none yet until registered. */
    public const FOMEMA_STATUSES = [
        'registered' => ['label' => 'Registered', 'color' => 'blue'],
        'suitable' => ['label' => 'Suitable', 'color' => 'green'],
        'unfit' => ['label' => 'Unfit', 'color' => 'red'],
        'appealed' => ['label' => 'Unfit, appealed', 'color' => 'amber'],
    ];

    /**
     * What staff record about FOMEMA for the workers ticked, and from which status (null: not registered yet). A result
     * can be put right while the worker is still before FWCMS. A worker unfit again after an appeal can't appeal twice.
     */
    public const FOMEMA_ACTIONS = [
        'registered' => ['label' => 'Registered on FOMEMA', 'from' => [null, 'registered']],
        'suitable' => ['label' => 'Result: suitable', 'from' => ['registered', 'appealed', 'suitable', 'unfit']],
        'unfit' => ['label' => 'Result: unfit', 'from' => ['registered', 'appealed', 'suitable', 'unfit']],
        'appealed' => ['label' => 'Appealed', 'from' => ['unfit']],
    ];

    /**
     * Where an outsource worker stands, from due to their new contract (journeyCounts()), in order: CLAB answers for
     * every one of them, so the dashboard follows each step and none passes their permit's end unseen.
     */
    public const JOURNEY = [
        'due' => 'Due, not in a renewal yet',
        'draft' => 'In a draft renewal',
        'fomema_started' => 'FOMEMA started, to process',
        'in_approval' => 'In approval',
        'rejected' => 'Rejected, to close off',
        'fomema' => 'Approved, FOMEMA result to come',
        'held' => 'On hold by Immigration',
        'fwcms' => 'To submit on FWCMS',
        'lanjutan' => 'Submitted, Lanjutan to pay',
        'epass' => 'Paid, waiting for the ePass',
        'tp' => 'Renewed, TP CIDB to get',
        'eclab' => 'TP in, to upload to e-CLAB',
        'contract' => 'Renewed, new contract to make',
    ];

    /** A worker not renewed yet whose permit ends within this many days, or has ended, is listed first on the dashboard. */
    public const AT_RISK_DAYS = 60;

    /** The substatus staff are offered first for a worker sent home unfit (COM). */
    public const COM_SUBSTATUS = 'Com-Unfit';

    protected function casts(): array
    {
        return ['entered_on' => 'date', 'submitted_at' => 'date', 'completed_at' => 'date', 'closed_at' => 'date', 'processed_at' => 'datetime'];
    }

    /** The documents uploaded on its Documents tab, newest first. */
    public function documents(): HasMany
    {
        return $this->hasMany(RenewalDocument::class)->latest('uploaded_at')->latest('id');
    }

    public function workers(): HasMany
    {
        return $this->hasMany(OutsourceRenewalWorker::class)->orderBy('name')->orderBy('id')->chaperone('renewal');
    }

    public function arrivalBatch(): BelongsTo
    {
        return $this->belongsTo(ArrivalBatch::class, 'arrival_batch_no', 'no');
    }

    /** Its payment requests, newest first. */
    public function paymentRequests(): HasMany
    {
        return $this->hasMany(PaymentRequest::class)->latest('id');
    }

    /** The tracking log, newest first. */
    public function logs(): HasMany
    {
        return $this->hasMany(OutsourceRenewalLog::class)->latest('logged_at')->latest('id');
    }

    /** The workorder no., as an approval request's reference. */
    protected function referenceNo(): Attribute
    {
        return Attribute::get(fn () => $this->workorder_no);
    }

    /** The next number in the one sequence of workorders that VDR and renewals share, as in legacy. */
    public static function nextWorkorderNo(CarbonInterface $submittedAt): string
    {
        return VdrWorkorder::nextWorkorderNo($submittedAt);
    }

    /** "Batch 21 · 22 Apr 2026", or "No batch" for workers picked one by one. */
    public function batchLabel(string $dateFormat = 'd M Y'): string
    {
        return $this->arrival_batch_no ? "Batch {$this->arrival_batch_no}".($this->entered_on ? ' · '.$this->entered_on->format($dateFormat) : '') : 'No batch';
    }

    public function scopeInProgress(Builder $query): Builder
    {
        return $query->whereNotIn($query->qualifyColumn('status'), self::ENDED_STAGES);
    }

    /** For the Management dashboard (as the other operations): renewals still being worked on. */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->inProgress();
    }

    /**
     * With FOMEMA started and workers still to renew: waiting for someone to tick Processed. A plain draft can be
     * processed too, but FOMEMA usually starts first, so it isn't waited for.
     */
    public function scopeReadyToProcess(Builder $query): Builder
    {
        return $query->where('outsource_renewals.status', 'fomema')->whereHas('workers', fn (Builder $w) => $w->whereNull('outcome'));
    }

    /**
     * A FOLLOW_UPS key: fomema, a worker still to go to FWCMS without a FOMEMA result; held, a worker on hold more than
     * HOLD_DAYS days; unpaid, a payment request still open, one left open when the renewal was rejected too
     * (paymentsGoOn()); overdue, a worker not done whose permit has ended.
     */
    public function scopeFollowUp(Builder $query, string $kind): Builder
    {
        $waiting = fn (Builder $w) => $w->whereNull('outcome')->where(fn (Builder $q) => $q->whereNull('stage')->orWhere('stage', 'approved'));

        return match ($kind) {
            'fomema' => $query->inProgress()->where('outsource_renewals.status', '!=', 'approval_rejected')->whereHas('workers', fn (Builder $w) => $waiting($w)
                ->where(fn (Builder $q) => $q->whereNull('fomema_status')->orWhereIn('fomema_status', ['registered', 'appealed']))),
            'held' => $query->inProgress()->whereHas('workers', fn (Builder $w) => $w->where('stage', 'approved')->whereNotNull('hold_reason')
                ->whereDate('held_at', '<', today()->subDays(self::HOLD_DAYS)->toDateString())),
            'unpaid' => $query->where(fn (Builder $q) => $q->where(fn (Builder $q) => $q->inProgress())->orWhere('outsource_renewals.status', 'rejected'))->whereHas('paymentRequests', fn (Builder $p) => $p->whereIn('status', PaymentRequest::OPEN_STAGES)),
            'overdue' => $query->inProgress()->whereHas('workers', fn (Builder $w) => $w->where(fn (Builder $q) => $q->whereNull('stage')->orWhere('stage', '!=', 'completed'))
                ->whereDate('permit_expires_at', '<', today()->toDateString())),
            default => $query,
        };
    }

    /**
     * Renewals at $stage (a STAGES key): before the approval, and once ended, the renewal's own; after it, any
     * worker's, so one held up doesn't hide the others.
     */
    public function scopeAtStage(Builder $query, string $stage): Builder
    {
        return in_array($stage, self::openWorkerStages(), true)
            ? $query->inProgress()->whereHas('workers', fn (Builder $w) => $w->where('stage', $stage))
            : $query->where('outsource_renewals.status', $stage);
    }

    /** @return array<string, int> renewals at each stage (scopeAtStage(): one with workers at two stages counts at both) */
    public static function stageCounts(): array
    {
        $own = static::query()->whereNotIn('status', self::openWorkerStages())->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $workers = OutsourceRenewalWorker::query()
            ->join('outsource_renewals', 'outsource_renewals.id', '=', 'outsource_renewal_workers.outsource_renewal_id')
            ->whereNotIn('outsource_renewals.status', self::ENDED_STAGES)->whereIn('outsource_renewal_workers.stage', self::openWorkerStages())
            ->selectRaw('outsource_renewal_workers.stage, count(distinct outsource_renewal_workers.outsource_renewal_id) as total')
            ->groupBy('outsource_renewal_workers.stage')->pluck('total', 'stage');

        return $own->merge($workers)->map(fn ($total) => (int) $total)->all();
    }

    /** @return list<string> a worker's stages after the approval, before they are done */
    public static function openWorkerStages(): array
    {
        return array_values(array_diff(self::WORKER_STAGES, self::ENDED_STAGES));
    }

    /** @return list<string> the stages still being worked on, in order */
    public static function openStages(): array
    {
        return array_values(array_diff(array_keys(self::STAGES), self::ENDED_STAGES));
    }

    // ----- Opening a renewal -----

    /**
     * Workers in a renewal still being worked on, outsource or PLKS: none of them can be in another.
     *
     * @return list<int>
     */
    public static function workerIdsInOpenRenewals(): array
    {
        $outsource = OutsourceRenewalWorker::whereNotNull('worker_id')->whereHas('renewal', fn (Builder $q) => $q->inProgress())
            ->pluck('worker_id')->map(fn ($id) => (int) $id)->all();

        return array_values(array_unique([...$outsource, ...PermitRenewal::workerIdsInOpenRenewals()]));
    }

    /**
     * Outsource workers who can be in a new renewal: not in an open one; Active unless $withInactive. Not those new from
     * VDR whose first permit is still to come: their batch records it (once it has, or a permit date is keyed in, the
     * date tells when they are due), or says that none will come.
     *
     * @return Builder<Worker>
     */
    public static function eligibleWorkers(bool $withInactive = false): Builder
    {
        return Worker::query()->where('workers.type', 'outsource')
            ->unless($withInactive, fn (Builder $q) => $q->where('workers.status', 'active'))
            ->whereNotIn('workers.id', OutsourceRenewalWorker::query()->select('worker_id')->whereNotNull('worker_id')->whereHas('renewal', fn (Builder $q) => $q->inProgress()))
            ->whereNotIn('workers.id', PermitRenewalWorker::query()->select('worker_id')->whereNotNull('worker_id')->whereHas('renewal', fn (Builder $q) => $q->inProgress()))
            ->whereNot(fn (Builder $q) => $q->whereNull('workers.permit_expires_at')
                ->whereHas('vdrBatchWorker', fn (Builder $place) => $place->whereNull(['plks_printed_at', 'no_plks_at'])->whereHas('batch', fn (Builder $batch) => $batch->inProgress())));
    }

    /** The last permit end date that makes a worker due now (DUE_WITHIN_MONTHS). */
    public static function dueBy(): CarbonInterface
    {
        return today()->addMonthsNoOverflow(self::DUE_WITHIN_MONTHS);
    }

    /** Whether $worker's permit ends soon enough to renew now, or has ended. Without a permit date, yes. */
    public static function isDue(Worker $worker): bool
    {
        return ! $worker->permit_expires_at || $worker->permit_expires_at->lte(self::dueBy());
    }

    /**
     * Outsource workers due now (isDue()) and in no open renewal: Active ones.
     *
     * @return Builder<Worker>
     */
    public static function dueWorkers(): Builder
    {
        return self::eligibleWorkers()
            ->where(fn (Builder $q) => $q->whereNull('workers.permit_expires_at')->orWhereDate('workers.permit_expires_at', '<=', self::dueBy()->toDateString()));
    }

    /**
     * The workers in renewals still being worked on who are not done yet: still to renew, or renewed and before e-CLAB.
     *
     * @return Builder<OutsourceRenewalWorker>
     */
    public static function workersOnTheWay(): Builder
    {
        return OutsourceRenewalWorker::query()
            ->whereHas('renewal', fn (Builder $q) => $q->inProgress())
            ->where(fn (Builder $q) => $q->whereNull('outsource_renewal_workers.stage')->orWhere('outsource_renewal_workers.stage', '!=', 'completed'));
    }

    /**
     * Workers renewed with a contractor (not back with CLAB) still on that renewal's permit, with no contract made for
     * them with their contractor since the ePass: their new contract is still to be made.
     *
     * @return Builder<OutsourceRenewalWorker>
     */
    public static function contractsToMake(): Builder
    {
        return OutsourceRenewalWorker::query()
            ->join('workers', 'workers.id', '=', 'outsource_renewal_workers.worker_id')
            ->where('outsource_renewal_workers.outcome', 'renewed')->where('outsource_renewal_workers.stage', 'completed')
            ->where('workers.type', 'outsource')->where('workers.status', 'active')
            ->whereRaw('date(workers.permit_expires_at) = date(outsource_renewal_workers.new_permit_expires_at)')
            ->whereNotIn('workers.contractor_id', Contractor::includingClab()->where('clab_id', Contractor::CLAB_ID)->select('id'))
            ->whereNotExists(fn ($q) => $q->from('worker_contracts')
                ->whereColumn('worker_contracts.worker_id', 'workers.id')
                ->whereColumn('worker_contracts.contractor_id', 'workers.contractor_id')
                ->whereRaw('date(worker_contracts.created_at) >= date(outsource_renewal_workers.epass_received_at)'));
    }

    /** @return array<string, int> outsource workers at each JOURNEY step */
    public static function journeyCounts(): array
    {
        $counts = array_fill_keys(array_keys(self::JOURNEY), 0);
        $counts['due'] = self::dueWorkers()->count();
        foreach (self::workersOnTheWay()->with('renewal:id,status')->get(['id', 'outsource_renewal_id', 'stage', 'hold_reason', 'fomema_status']) as $worker) {
            $counts[$worker->journeyStep()]++;
        }
        $counts['contract'] = self::contractsToMake()->count();

        return $counts;
    }

    /**
     * Arrival batches with workers due now and in no open renewal: batch no. => entry date, workers due and when their
     * permits end first. Soonest first.
     *
     * @return Collection<int, array{no: int, entered_on: CarbonInterface, due: int, ends_on: ?CarbonInterface}>
     */
    public static function dueBatches(): Collection
    {
        return self::dueWorkers()->whereNotNull('workers.arrival_batch_no')
            ->join('arrival_batches', 'arrival_batches.no', '=', 'workers.arrival_batch_no')
            ->selectRaw('workers.arrival_batch_no as no, arrival_batches.entered_on, count(*) as due, min(workers.permit_expires_at) as ends_on')
            ->groupBy('workers.arrival_batch_no', 'arrival_batches.entered_on')
            ->orderByRaw('min(workers.permit_expires_at) is null, min(workers.permit_expires_at)')->orderBy('workers.arrival_batch_no')
            ->toBase()->get()
            ->map(fn (object $row) => [
                'no' => (int) $row->no, 'entered_on' => Carbon::parse($row->entered_on), 'due' => (int) $row->due,
                'ends_on' => $row->ends_on ? Carbon::parse($row->ends_on) : null,
            ]);
    }

    // ----- New contracts for renewed workers -----

    /**
     * Why the renewed workers on $lines can't go on a contract from $startsOn for $months months, or null: one of them
     * reaches the 13-year limit before it ends.
     *
     * @param  iterable<OutsourceRenewalWorker>  $lines
     */
    public static function contractProblem(iterable $lines, CarbonInterface $startsOn, int $months): ?string
    {
        $end = OutsourceContract::end($startsOn, $months);

        foreach ($lines as $line) {
            if ($problem = $line->labourWorker?->workLimitProblem($end)) {
                return "{$line->name}: {$problem} ({$end->format('d M Y')}). Shorten the contract or leave them out.";
            }
        }

        return null;
    }

    /**
     * Make the new contracts for the renewed workers on lines $ids (all in contractsToMake()), from $startsOn for
     * $months months: one contract for each contractor, printed as one letter (WorkerContract::onRenewalLetterWith).
     * A contract a worker is still on with that contractor ends early that day; the worker's contract end follows,
     * and each renewal's log says which contract was made. Returns each contract with one of its workers' contracts
     * (contract_id) to print the letter by.
     *
     * @param  list<int|string>  $ids  renewal worker IDs
     * @return Collection<int, array{contract_id: int, contractor: string, workers: int}>
     */
    public static function makeContracts(User $by, CarbonInterface $startsOn, int $months, array $ids): Collection
    {
        $lines = self::contractsToMake()->whereIn('outsource_renewal_workers.id', $ids)
            ->select('outsource_renewal_workers.*')->with(['labourWorker.contractor', 'renewal'])->get();

        abort_if($lines->isEmpty() || $lines->count() !== count(array_unique($ids)), 400);
        abort_if($months < 1 || $months > OutsourceContract::MAX_MONTHS || self::contractProblem($lines, $startsOn, $months) !== null, 400);

        $end = OutsourceContract::end($startsOn, $months);

        return DB::transaction(fn () => $lines->groupBy(fn (OutsourceRenewalWorker $line) => $line->labourWorker->contractor_id)
            ->map(function (Collection $group, int $contractorId) use ($by, $startsOn, $months, $end) {
                $contractor = $group->first()->labourWorker->contractor;
                $contractId = null;

                foreach ($group as $line) {
                    WorkerContract::endFor($line->labourWorker, $startsOn, 'Renewed: new contract from '.$startsOn->format('d M Y').'.', $contractorId);
                    $line->labourWorker->update(['contract_expires_at' => $end]);
                }

                foreach ($group->groupBy('outsource_renewal_id') as $renewalId => $renewalLines) {
                    $contractId ??= WorkerContract::startFor($renewalLines->pluck('labourWorker'), $contractorId, $startsOn, $months, ['outsource_renewal_id' => $renewalId], $by->name)[0]->id;
                    $whom = $renewalLines->count() <= 3 ? $renewalLines->pluck('name')->join(', ', ' and ') : "{$renewalLines->count()} workers";
                    OutsourceRenewalLog::event($renewalLines->first()->renewal, "New contract with {$contractor->name} for {$whom}, "
                        .$startsOn->format('d M Y').' to '.$end->format('d M Y').'.', $by->name);
                }

                return ['contract_id' => $contractId, 'contractor' => $contractor->name, 'workers' => $group->count()];
            })->values());
    }

    /**
     * Open renewals for these workers, one for each nationality (CLAB's rule), as drafts. $batchNo is the arrival batch
     * they were picked from, if any. Returns the renewals, in the order of the nationalities picked.
     *
     * @param  iterable<Worker>  $workers
     * @return Collection<int, OutsourceRenewal>
     */
    public static function open(User $by, CarbonInterface $on, ?int $batchNo, iterable $workers): Collection
    {
        $workers = collect($workers);
        $taken = self::workerIdsInOpenRenewals();
        abort_if($workers->isEmpty() || $workers->contains(fn (Worker $w) => $w->type !== 'outsource' || in_array($w->id, $taken, true)), 400);
        $batch = $batchNo ? ArrivalBatch::where('no', $batchNo)->first() : null;

        return DB::transaction(fn () => $workers->groupBy('nationality')->map(function (Collection $group, string $nationality) use ($by, $on, $batch) {
            $renewal = static::create([
                'workorder_no' => self::nextWorkorderNo($on),
                'arrival_batch_no' => $batch?->no,
                'entered_on' => $batch?->entered_on,
                'nationality' => $nationality,
                'status' => 'draft',
                'submitted_at' => $on,
                'created_by' => $by->name,
            ]);
            $renewal->addWorkers($group);
            OutsourceRenewalLog::event($renewal, 'Renewal opened for '.$group->count().' '.str('worker')->plural($group->count())
                .($batch ? " of {$renewal->batchLabel()}" : '').'.', $by->name);

            return $renewal;
        })->values());
    }

    /** Add these workers as they stand now: each new permit runs a year from the last one, unless Immigration say otherwise. */
    public function addWorkers(iterable $workers): void
    {
        foreach ($workers as $worker) {
            $this->workers()->create([
                'worker_id' => $worker->id,
                'contractor_id' => $worker->contractor_id,
                'name' => $worker->name,
                'passport_no' => $worker->passport_no,
                'nationality' => $worker->nationality,
                'date_of_birth' => $worker->date_of_birth,
                'permit_no' => $worker->permit_no,
                'permit_expires_at' => $worker->permit_expires_at,
                'new_permit_expires_at' => ($worker->permit_expires_at ?? today())->copy()->addYearNoOverflow(),
                'renewal_year' => PermitRenewal::renewalYearFor($worker),
            ]);
        }

        $this->update(['workers_count' => $this->workers()->count()]);
    }

    /** Take a worker out of the draft: their status goes back as it was, or as staff chose (see putBackStatus). */
    public function removeWorker(OutsourceRenewalWorker $worker, User $by, ?string $substatus = null, ?string $status = null): void
    {
        abort_unless($this->isDraft() && $worker->outsource_renewal_id === $this->id && ! $worker->paymentRequests()->whereNotIn('status', PaymentRequest::DROPPED_STAGES)->exists(), 400);

        DB::transaction(function () use ($worker, $by, $substatus, $status) {
            $worker->putBackStatus("Taken out of {$this->approvalName()}.", $by->name, $substatus, $status);
            $worker->delete();
            $this->update(['workers_count' => $this->workers()->count()]);
            OutsourceRenewalLog::event($this, "Took {$worker->name} ({$worker->passport_no}) out of the renewal.", $by->name);
        });
    }

    // ----- FOMEMA -----

    /**
     * Record $action (a FOMEMA_ACTIONS key) for the workers in $ids on $on: registered on the FOMEMA portal,
     * their result, or an appeal. Each must be still before FWCMS, in the renewal, and at a status
     * the action follows. Unfit needs $unfitReason, why FOMEMA found them unfit (the user, 23 Dec 2026), kept through an
     * appeal; suitable clears it.
     *
     * @param  list<int|string>  $ids  renewal worker IDs
     */
    public function recordFomema(User $by, CarbonInterface $on, string $action, array $ids, ?string $unfitReason = null): void
    {
        abort_unless(isset(self::FOMEMA_ACTIONS[$action]) && $this->isOpen(), 400);
        $this->load('workers');
        $ids = array_map('intval', $ids);
        $workers = $this->workers->whereIn('id', $ids)->filter(fn (OutsourceRenewalWorker $w) => $w->canRecordFomema($action))->values();
        $unfitReason = trim((string) $unfitReason) ?: null;
        abort_unless($ids !== [] && $workers->count() === count(array_unique($ids)) && ($action !== 'unfit' || $unfitReason), 400);

        DB::transaction(function () use ($by, $on, $action, $workers, $unfitReason) {
            if ($action === 'registered' && $this->status === 'draft') {
                $this->update(['status' => 'fomema']);
            }
            foreach ($workers as $worker) {
                $worker->update(['fomema_status' => $action, 'fomema_by' => $by->name] + match ($action) {
                    'registered' => ['fomema_registered_at' => $on, 'fomema_registered_by' => $by->name],
                    'appealed' => ['fomema_appealed_at' => $on],
                    'unfit' => ['fomema_result_at' => $on, 'fomema_unfit_reason' => $unfitReason],
                    default => ['fomema_result_at' => $on, 'fomema_unfit_reason' => null],
                });
            }

            OutsourceRenewalLog::event($this, 'FOMEMA: '.lcfirst(self::FOMEMA_ACTIONS[$action]['label'])
                .($action === 'unfit' ? " ({$unfitReason})" : '').$this->forWhom($workers).'.', $by->name);
        });
    }

    /** Still being worked on: FOMEMA can be recorded, and payments asked for. Not once it ended, or was rejected in approval. */
    public function isOpen(): bool
    {
        return ! $this->hasEnded() && ! $this->isDone() && ! $this->isToCloseOff();
    }

    /** A draft still, once FOMEMA started: staff change it, and process it, as before. */
    public function isDraft(): bool
    {
        return in_array($this->status, ['draft', 'fomema'], true);
    }

    /** A draft again: FOMEMA started, if a worker was registered on it. */
    protected function draftStatus(): string
    {
        return $this->workers()->whereNotNull('fomema_registered_at')->exists() ? 'fomema' : 'draft';
    }

    /**
     * An unfit worker (or one still unfit after an appeal) is sent home: COM, processed in the e-CLAB portal, not here
     * (the user, 19 Dec 2026). They leave the renewal without a new permit, with the substatus and status staff choose
     * (COM_SUBSTATUS offered first), or else, if Renewal In-Progress, the ones from before the renewal.
     */
    public function sendHome(OutsourceRenewalWorker $worker, User $by, ?string $note, ?string $substatus = null, ?string $status = null): void
    {
        abort_unless($this->isOpen() && $worker->outsource_renewal_id === $this->id && $worker->canBeSentHome(), 400);
        $note = trim((string) $note) ?: null;

        DB::transaction(function () use ($worker, $by, $note, $substatus, $status) {
            $worker->update(['outcome' => 'com', 'outcome_note' => $note, 'stage' => 'completed', 'completed_at' => today(), 'completed_by' => $by->name, 'hold_reason' => null]);
            $reason = "Unfit (FOMEMA): sent home from {$this->approvalName()}.";
            if ($substatus !== null && $worker->labourWorker && ! $worker->needsStatusChoice()) {
                $worker->labourWorker->changeSubstatus($substatus, $reason, $by->name, keepContract: true, status: $status);
            } else {
                $worker->putBackStatus($reason, $by->name, $substatus, $status);
            }
            $event = "{$worker->name} ({$worker->passport_no}) is unfit and goes home (COM, processed in e-CLAB).".($note ? " {$note}" : '');
            $this->isAfterApproval() ? $this->syncStage($by, today(), $event) : OutsourceRenewalLog::event($this, $event, $by->name);
        });
    }

    // ----- After the approval: each worker goes on alone -----

    /** Whether it is past the approval and not finished. */
    public function isAfterApproval(): bool
    {
        return in_array($this->status, self::openWorkerStages(), true);
    }

    /**
     * What staff record next: for each stage some workers are at, earliest first, its action and those workers; the
     * workers on hold apart (held), and before FWCMS, those still waiting for FOMEMA (waiting).
     *
     * @return list<array{stage: string, action: string, icon: string, text: string, info?: list<string>, modal?: string, page?: string, workers: Collection<int, OutsourceRenewalWorker>, held: Collection<int, OutsourceRenewalWorker>, waiting: Collection<int, OutsourceRenewalWorker>}>
     */
    public function pendingSteps(): array
    {
        if (! $this->isAfterApproval()) {
            return [];
        }

        return collect(self::openWorkerStages())
            ->map(fn (string $stage) => [$stage, $this->workers->where('stage', $stage)])
            ->filter(fn (array $step) => $step[1]->isNotEmpty())
            ->map(function (array $step) {
                [$stage, $workers] = $step;
                $held = $workers->filter->isOnHold()->values();
                $waiting = $workers->reject->isOnHold()->reject->isReadyFor($stage)->values();

                return self::NEXT_ACTIONS[$stage] + [
                    'stage' => $stage,
                    'workers' => $workers->reject->isOnHold()->filter->isReadyFor($stage)->values(),
                    'held' => $held,
                    'waiting' => $waiting,
                ];
            })->values()->all();
    }

    /**
     * Submitted on the FWCMS portal: the workers in $submitIds go (FOMEMA suitable each); every other worker still to
     * submit stays, put on hold for the reason in $holds (a HOLD_REASONS key), or waiting with no hold (null: for FOMEMA,
     * say, which also lifts a hold they had).
     *
     * @param  list<int|string>  $submitIds  renewal worker IDs
     * @param  array<int, ?string>  $holds  renewal worker ID => HOLD_REASONS key, or null for no hold
     */
    public function submitToFwcms(User $by, CarbonInterface $on, ?string $note, array $submitIds, array $holds = []): void
    {
        $this->load('workers');
        $waiting = $this->workers->where('stage', 'approved')->keyBy('id');
        $submitIds = array_map('intval', $submitIds);
        $submitted = $waiting->only($submitIds);
        $holds = collect($holds)->mapWithKeys(fn (?string $reason, int|string $id) => [(int) $id => $reason ?: null])->except($submitIds);
        $changed = $waiting->only($holds->keys()->all())->filter(fn (OutsourceRenewalWorker $w) => $w->hold_reason !== $holds[$w->id]);
        abort_unless($waiting->isNotEmpty() && $submitted->count() === count(array_unique($submitIds)) && $submitted->every->isReadyFor('approved')
            && $holds->every(fn (?string $reason, int $id) => $waiting->has($id) && ($reason === null || isset(self::HOLD_REASONS[$reason])))
            && ($submitted->isNotEmpty() || $changed->isNotEmpty()), 400);
        $note = trim((string) $note) ?: null;
        [$held, $released] = $changed->partition(fn (OutsourceRenewalWorker $w) => $holds[$w->id] !== null);

        DB::transaction(function () use ($by, $on, $note, $holds, $submitted, $held, $released) {
            foreach ($submitted as $worker) {
                $worker->update(['stage' => 'submitted', 'fwcms_submitted_at' => $on, 'fwcms_submitted_by' => $by->name, 'fwcms_note' => $note]);
            }
            foreach ($held as $worker) {
                $worker->update(['hold_reason' => $holds[$worker->id], 'held_at' => $worker->held_at ?? $on, 'held_by' => $by->name]);
            }
            foreach ($released as $worker) {
                $worker->update(['hold_reason' => null, 'held_at' => null, 'held_by' => null]);
            }

            $this->syncStage($by, $on, implode(' ', array_filter([
                $submitted->isNotEmpty() ? 'Submitted on FWCMS'.$this->forWhom($submitted).'.' : null,
                $held->isNotEmpty() ? 'On hold: '.$held->map(fn (OutsourceRenewalWorker $w) => "{$w->name} (".self::HOLD_REASONS[$holds[$w->id]].')')->join(', ').'.' : null,
                $released->isNotEmpty() ? 'No longer on hold: '.$released->pluck('name')->join(', ').'.' : null,
                $note,
            ])));
        });
    }

    /** A worker on hold is let go: they can be submitted on FWCMS with the others again. */
    public function releaseHold(OutsourceRenewalWorker $worker, User $by): void
    {
        abort_unless($worker->outsource_renewal_id === $this->id && $worker->isOnHold(), 400);

        DB::transaction(function () use ($worker, $by) {
            $reason = $worker->holdLabel();
            $worker->update(['hold_reason' => null, 'held_at' => null, 'held_by' => null]);
            $this->syncStage($by, today(), "{$worker->name} is no longer on hold ({$reason}).");
        });
    }

    /**
     * Ask for a payment for the workers in $amounts: a FOMEMA checkup for any worker still to go to FWCMS registered on
     * FOMEMA, an appeal for one FOMEMA found unfit, Lanjutan for those submitted on FWCMS. None may be in another request
     * for it that isn't rejected or cancelled. A checkup is at its set amount a worker, whatever $amounts says, with its fee on each
     * request; an appeal is at each worker's own amount; Lanjutan is one amount for all, remembered for the next request
     * (PaymentRequest::PURPOSES). A request whose workers are all one contractor's keeps the contractor: staff ask for
     * one contractor's workers at a time when they do FOMEMA so. The workers go on as many requests as RM 50,000 a
     * request takes (PaymentRequest::split()), each sent for approval at once.
     *
     * @param  array<int|string, float|string|null>  $amounts  renewal worker ID => their amount
     * @return Collection<int, PaymentRequest>
     */
    public function requestPayment(User $by, string $purpose, array $amounts): Collection
    {
        abort_unless(isset(PaymentRequest::PURPOSES[$purpose]) && $this->isOpen() && $amounts !== [], 400);
        $this->load('workers.paymentRequests', 'workers.labourWorker.contractor', 'workers.contractor');
        $set = PaymentRequest::setAmount($purpose);
        $fee = PaymentRequest::requestFee($purpose);
        $amounts = collect($amounts)->mapWithKeys(fn ($amount, $id) => [(int) $id => round((float) ($set ?? $amount), 2)]);
        $workers = $this->workers->whereIn('id', $amounts->keys())->filter(fn (OutsourceRenewalWorker $w) => $w->canBeInPaymentFor($purpose))->keyBy('id');
        abort_unless($workers->count() === $amounts->count() && $amounts->every(fn (float $amount) => $amount > 0 && $amount + $fee <= PaymentRequest::LIMIT)
            && (PaymentRequest::amountsVary($purpose) || $amounts->unique()->count() === 1), 400);
        if (PaymentRequest::PURPOSES[$purpose]['amount'] === 'same') {
            Setting::put(PaymentRequest::amountSetting($purpose), $amounts->first());
        }

        $amounts = $workers->map(fn (OutsourceRenewalWorker $w) => $amounts[$w->id])->all();
        $requests = DB::transaction(fn () => collect(PaymentRequest::split($amounts, $fee))->map(function (array $ids) use ($by, $purpose, $fee, $amounts, $workers) {
            $chunk = $workers->only($ids)->values();
            $chunkAmounts = array_intersect_key($amounts, array_flip($ids));
            $contractors = $chunk->map(fn (OutsourceRenewalWorker $w) => $w->currentContractor()?->id)->unique();
            $request = $this->paymentRequests()->create([
                'reference_no' => PaymentRequest::nextReferenceNo(),
                'purpose' => $purpose,
                'contractor_id' => $contractors->count() === 1 ? $contractors->first() : null,
                'amount_per_worker' => count(array_unique($chunkAmounts)) === 1 ? reset($chunkAmounts) : null,
                'workers_count' => $chunk->count(),
                'fee' => $fee,
                'total_amount' => round(array_sum($chunkAmounts) + $fee, 2),
                'status' => 'draft',
                'requested_user_id' => $by->id,
                'requested_by' => $by->name,
            ]);
            $request->workers()->attach(collect($chunkAmounts)->map(fn (float $amount) => ['amount' => $amount])->all());
            OutsourceRenewalLog::event($this, "Payment request {$request->reference_no}: {$request->purposeLabel()}, {$request->amountLabel()}".$this->forWhom($chunk)
                .(($contractor = $request->contractorName()) ? " ({$contractor})" : '').'.', $by->name);

            return $request;
        })->values());

        $requests->each(fn (PaymentRequest $request) => $request->sendForApproval($by));

        return $requests;
    }

    /** Finance paid a Lanjutan payment request (PaymentRequest::markPaid): its workers submitted on FWCMS wait for the ePass. */
    public function lanjutanPaid(PaymentRequest $request, User $by, CarbonInterface $on): void
    {
        $workers = $request->workers()->where('stage', 'submitted')->get();

        if ($workers->isNotEmpty()) {
            $workers->each->update(['stage' => 'paid', 'paid_at' => $on]);
            $this->load('workers');
            $this->syncStage($by, $on, "Lanjutan paid ({$request->reference_no})".$this->forWhom($workers).'. Waiting for the ePass.');
        }
    }

    /**
     * Immigration's result for the workers in $results (the others wait): renewed until a new date, with the ePass, or
     * not renewed (with why). A renewed permit is saved on the worker's record, with the new passport if one was given,
     * and the worker is Hired. A worker not renewed is done, with their status as staff chose (or as before).
     *
     * @param  array<int, array{renewed: bool, expires_at: ?string, note: ?string, substatus?: ?string, status?: ?string}>  $results  by renewal worker ID
     */
    public function recordEpassResult(User $by, CarbonInterface $on, array $results): void
    {
        $this->load('workers.labourWorker');
        $paid = $this->workers->where('stage', 'paid')->keyBy('id');
        abort_unless($results !== [] && array_diff(array_keys($results), $paid->keys()->all()) === [], 400);

        DB::transaction(function () use ($by, $on, $results, $paid) {
            foreach ($results as $id => $result) {
                $worker = $paid[$id];
                $received = ['epass_received_at' => $on, 'epass_received_by' => $by->name];

                if (! $result['renewed']) {
                    $worker->update($received + ['outcome' => 'not_renewed', 'outcome_note' => trim((string) $result['note']), 'stage' => 'completed', 'completed_at' => $on, 'completed_by' => $by->name]);
                    $worker->putBackStatus("Not renewed by Immigration in {$this->approvalName()}.", $by->name, $result['substatus'] ?? null, $result['status'] ?? null);

                    continue;
                }

                $worker->update($received + ['stage' => 'epass_received', 'outcome' => 'renewed', 'new_permit_expires_at' => $result['expires_at'], 'outcome_note' => null]);
                if ($labour = $worker->labourWorker) {
                    $newPassport = $worker->new_passport_no !== null && $worker->new_passport_no !== $labour->passport_no;
                    Worker::replacing($this->approvalName(), fn () => $labour->update(['permit_expires_at' => $result['expires_at']] + ($newPassport ? [
                        'old_passport_no' => $labour->passport_no,
                        'passport_no' => $worker->new_passport_no,
                        'passport_expires_at' => $worker->new_passport_expires_at ?? $labour->passport_expires_at,
                    ] : [])));
                    if ($labour->substatus !== 'Hired' || $labour->status !== 'active') {
                        $labour->changeSubstatus('Hired', "Work permit renewed by {$this->approvalName()}.", $by->name);
                    }
                }
            }

            $renewed = count(array_filter($results, fn (array $result) => $result['renewed']));
            $this->syncStage($by, $on, "ePass result: {$renewed} of ".count($results).' '.str('permit')->plural(count($results)).' renewed.');
        });
    }

    /**
     * The CIDB temporary pass (TP CIDB) is in for the workers in $ids.
     *
     * @param  list<int|string>  $ids  renewal worker IDs
     */
    public function recordTp(User $by, CarbonInterface $on, array $ids): void
    {
        $workers = $this->workersAt('epass_received', $ids);

        DB::transaction(function () use ($by, $on, $workers) {
            $workers->each->update(['stage' => 'tp_received', 'tp_received_at' => $on, 'tp_received_by' => $by->name]);
            $this->syncStage($by, $on, 'CIDB temporary pass (TP CIDB) received'.$this->forWhom($workers).'.');
        });
    }

    /**
     * The contractors of its workers whose ePass is ready for them (TP in, or uploaded to e-CLAB), back with CLAB left
     * out: each is then asked about its runaway workers (AsksAboutRunaways), as with the PLKS renewal.
     *
     * @return list<int>
     */
    public function runawayContractorIds(): array
    {
        $this->loadMissing('workers.labourWorker.contractor');

        return $this->workers
            ->filter(fn (OutsourceRenewalWorker $worker) => ($worker->stage === 'tp_received' || $worker->completed_via === 'eclab') && $worker->labourWorker?->contractor_id && ! $worker->isWithClab())
            ->map(fn (OutsourceRenewalWorker $worker) => $worker->labourWorker->contractor_id)
            ->unique()->values()->all();
    }

    protected function runawayCheckColumn(): string
    {
        return 'outsource_renewal_id';
    }

    /**
     * The workers in $ids are done: their ePass and TP uploaded to e-CLAB for the contractor, or, for a worker back with
     * CLAB, kept by CLAB (the user, 19 Dec 2026).
     *
     * @param  list<int|string>  $ids  renewal worker IDs
     */
    public function complete(User $by, CarbonInterface $on, array $ids): void
    {
        $workers = $this->workersAt('tp_received', $ids);
        $workers->load('labourWorker.contractor');
        [$withClab, $uploaded] = $workers->partition->isWithClab();

        DB::transaction(function () use ($by, $on, $workers, $withClab, $uploaded) {
            foreach ($workers as $worker) {
                $worker->update(['stage' => 'completed', 'completed_at' => $on, 'completed_by' => $by->name, 'completed_via' => $worker->isWithClab() ? 'clab' : 'eclab']);
            }

            $this->syncStage($by, $on, implode(' ', array_filter([
                $uploaded->isNotEmpty() ? 'ePass and CIDB temporary pass uploaded to e-CLAB'.$this->forWhom($uploaded).'.' : null,
                $withClab->isNotEmpty() ? 'Kept by CLAB, the worker being back with CLAB'.$this->forWhom($withClab).'.' : null,
            ])));
        });
    }

    /**
     * A worker still to submit on FWCMS who won't go (Immigration keep them held up, say): out of the renewal without a
     * new permit, with why; their status as staff chose, or as before.
     */
    public function leaveOut(OutsourceRenewalWorker $worker, User $by, string $reason, ?string $substatus = null, ?string $status = null): void
    {
        abort_unless($this->isAfterApproval() && $worker->outsource_renewal_id === $this->id && $worker->stage === 'approved', 400);
        $reason = trim($reason);

        DB::transaction(function () use ($worker, $by, $reason, $substatus, $status) {
            $worker->update(['outcome' => 'not_submitted', 'outcome_note' => $reason, 'stage' => 'completed', 'completed_at' => today(), 'completed_by' => $by->name]);
            $worker->putBackStatus("Not submitted on FWCMS in {$this->approvalName()}.", $by->name, $substatus, $status);
            $this->syncStage($by, today(), "{$worker->name} ({$worker->passport_no}) will not be submitted on FWCMS: {$reason}");
        });
    }

    /**
     * The workers in $ids, every one at $stage (else a 400).
     *
     * @param  list<int|string>  $ids  renewal worker IDs
     * @return Collection<int, OutsourceRenewalWorker>
     */
    private function workersAt(string $stage, array $ids): Collection
    {
        $this->load('workers');
        $workers = $this->workers->where('stage', $stage)->whereIn('id', array_map('intval', $ids))->values();
        abort_unless($ids !== [] && $workers->count() === count(array_unique($ids)), 400);

        return $workers;
    }

    /** " for Aung Min and Kyaw Zin", or " for 5 workers": nothing when it is every worker in the renewal. */
    private function forWhom(Collection $workers): string
    {
        return match (true) {
            $workers->count() === $this->workers->count() => '',
            $workers->count() <= 3 => ' for '.$workers->pluck('name')->join(', ', ' and '),
            default => " for {$workers->count()} workers",
        };
    }

    /**
     * After a step for some workers, with $event on the tracking log: the renewal is at its least advanced worker's
     * stage, those on hold left out (approved if only they are left), and complete once every worker is done.
     */
    private function syncStage(User $by, CarbonInterface $on, string $event): void
    {
        $this->load('workers');
        $going = $this->workers->reject->isOnHold();
        $stage = collect(self::openWorkerStages())->first(fn (string $stage) => $going->contains('stage', $stage))
            ?? ($this->workers->contains->isOnHold() ? 'approved' : 'completed');
        $renewed = $this->workers->whereNotNull('outcome')->isNotEmpty() ? $this->workers->where('outcome', 'renewed')->count() : null;

        if ($stage === 'completed') {
            $this->update(['status' => 'completed', 'completed_at' => $on, 'completed_by' => $by->name, 'renewed_count' => $renewed]);
            $this->endWith("{$event} Renewal completed.", $by);

            return;
        }

        $this->update(['status' => $stage, 'renewed_count' => $renewed]);
        OutsourceRenewalLog::event($this, $event, $by->name);
    }

    /** Before any worker goes to FWCMS or is paid for (in approval, it is returned or taken back first). */
    public function canClose(): bool
    {
        $untouched = $this->workers->every(fn (OutsourceRenewalWorker $w) => in_array($w->stage, [null, 'approved'], true) || $w->outcome === 'com');

        return ($this->isDraft() || $this->status === 'approved') && $untouched
            && ! $this->paymentRequests()->where('status', 'paid')->exists();
    }

    /**
     * Closed before it goes to FWCMS: its workers can be in another renewal, and its payment requests not paid are
     * cancelled. Those still Renewal In-Progress stay so, unless $putStatusBack: then each has the status from before
     * the renewal again.
     *
     * @return int how many workers' status was put back
     */
    public function close(User $by, string $reason, CarbonInterface $on, bool $putStatusBack = false): int
    {
        abort_unless($this->canClose(), 400);
        $reason = trim($reason);

        return DB::transaction(function () use ($by, $reason, $on, $putStatusBack): int {
            $this->paymentRequests()->whereIn('status', PaymentRequest::OPEN_STAGES)->get()->each->cancel($by, "The renewal was closed: {$reason}");
            $putBack = $putStatusBack ? $this->putStatusesBack("{$this->approvalName()} closed: {$reason}", $by) : 0;
            $this->update(['status' => 'closed', 'closed_at' => $on, 'close_reason' => $reason]);
            $this->endWith("Renewal closed: {$reason}", $by);

            return $putBack;
        });
    }

    /** The step that ends the renewal: kept on the tracking log, and the renewal is ticked as done (CanBeMarkedDone). */
    private function endWith(string $event, User $by): void
    {
        OutsourceRenewalLog::event($this, $event, $by->name);
        $this->closeOff($by, $event);
    }

    // ----- Rejected in approval (ClosesOffRejection) -----

    /** As any renewal's, and cancelling its payment requests not paid yet. */
    public function undoChoices(): array
    {
        $payments = $this->paymentRequests()->whereIn('status', PaymentRequest::OPEN_STAGES)->orderBy('id')->get();
        $approved = $payments->where('status', 'approved')->pluck('reference_no');

        return $this->renewalUndoChoices() + ($payments->isEmpty() ? [] : ['payments' => [
            'label' => 'Cancel its payment requests not paid yet',
            'text' => $payments->map(fn (PaymentRequest $request) => "{$request->reference_no} ({$request->purposeLabel()}, {$request->amountLabel()})")->join(', ', ' and ').'.',
            'otherwise' => 'Its payment requests not paid yet go on: they can still be approved, paid or cancelled.',
            'warning' => $approved->isEmpty() ? null : $approved->join(', ', ' and ').($approved->count() === 1 ? ' is' : ' are')
                .' approved, to pay. Check with Finance that '.($approved->count() === 1 ? "it isn't" : "they aren't").' paid already.',
        ]]);
    }

    /** @return list<string> */
    public function undoNotes(): array
    {
        return [...$this->renewalUndoNotes(), 'Paid requests, FOMEMA results and workers sent home stay as they are.'];
    }

    protected function undo(array $ticked, User $by): void
    {
        if (in_array('payments', $ticked, true)) {
            $this->paymentRequests()->whereIn('status', PaymentRequest::OPEN_STAGES)->get()->each->cancel($by, 'The renewal was rejected in approval.');
        }
        $this->undoRenewal($ticked, $by);
    }

    /** Its open payment requests: a decision on one locks it before it writes on this renewal's tracking log. */
    protected function lockWhatItUndoes(): void
    {
        $this->paymentRequests()->whereIn('status', PaymentRequest::OPEN_STAGES)->lockForUpdate()->pluck('id');
    }

    /** Whether its open payment requests can still be sent, paid or cancelled: until it is done, or left to go on when it was rejected. */
    public function paymentsGoOn(): bool
    {
        return ! $this->isDone() || $this->status === 'rejected';
    }

    // ----- Processed, then approved (ProcessedThenApproved) -----

    /** Why the draft can't be processed, so sent for approval, or null. FOMEMA results still to come don't stop it (the user, 19 Dec 2026). */
    public function processProblem(): ?string
    {
        return $this->workersToRenew()->exists() ? null : 'The renewal has no workers to renew.';
    }

    /** Every worker may be found unfit and sent home while it is in approval: with none left, there is nothing to approve. */
    public function approvalCheck(): ?string
    {
        return $this->isInApproval() ? $this->processProblem() : 'The renewal is no longer waiting for approval.';
    }

    public function approvalName(): string
    {
        return "Outsource renewal {$this->workorder_no}";
    }

    /** "12 outsource workers from Bangladesh, Batch 21 (workorder 100260/12/26)." */
    public function summaryLine(): string
    {
        $count = $this->workers()->whereNull('outcome')->count();

        return $count.' outsource '.str('worker')->plural($count).' from '.$this->nationality
            .($this->arrival_batch_no ? ", Batch {$this->arrival_batch_no}" : '').' (workorder '.$this->workorder_no.').';
    }

    /** Those not sent home (COM). */
    protected function workersToRenew(): HasMany
    {
        return $this->workers()->whereNull('outcome');
    }

    protected function approvedNext(): string
    {
        return 'Next: submit it on FWCMS.';
    }

    protected function logEvent(string $remarks, string $by): void
    {
        OutsourceRenewalLog::event($this, $remarks, $by);
    }

    protected function approvalNotice(string $title, string $text, string $color): Notification
    {
        return new OutsourceRenewalNotice($this, $title, $text, $color);
    }

    protected function noticesAboutThis(): Builder
    {
        return DatabaseNotification::query()->where('type', OutsourceRenewalNotice::class)->where('data->outsource_renewal_id', $this->id);
    }

    // ----- Done (CanBeMarkedDone) -----

    /** Completed, rejected in approval and closed off, or closed: it is ticked as done. */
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
}
