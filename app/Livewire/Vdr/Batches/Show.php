<?php

namespace App\Livewire\Vdr\Batches;

use App\Livewire\Concerns\ChangesPaymentAdvices;
use App\Livewire\Concerns\ClosesOffRejection;
use App\Livewire\Concerns\KeepsVdrDocuments;
use App\Livewire\Concerns\KeepsVdrLog;
use App\Livewire\Concerns\ListsVdrBatchWorkers;
use App\Livewire\Concerns\MarksDone;
use App\Livewire\Concerns\ViewOnlyInModule;
use App\Models\ApprovalFlow;
use App\Models\ApprovalRequest;
use App\Models\PaymentRequest;
use App\Models\Recruiter;
use App\Models\VdrBatch;
use App\Models\VdrBatchWorker;
use App\Models\VdrLog;
use App\Models\VdrQuota;
use App\Support\OutsourceContract;
use App\Support\StatusLists;
use App\Support\VdrBiodata;
use Carbon\CarbonInterface;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Batch details: the workorder's quota as it stood at this batch, the workers, the approval, the batch's documents, the
 * tracking log and the batch's details. While the batch is a draft, staff can add workers (within the quota, on
 * AddWorkers) or take them out, which gives the place back. Those on the status lists then tick Received, and Processed,
 * which sends it for approval; until it is processed they can send it back to draft. It is approved in Notifications,
 * step by step; meanwhile whoever ticked Processed can take it back to draft here. Rejected for good, they choose here
 * whether its quota places go back, and it is closed off (ClosesOffRejection).
 * Once approved, staff record each step for the workers it is for (VdrBatch::pendingSteps()), as each worker goes on
 * alone: eVisas, arrival (or PTM), an outsource batch's contracts, the handover, JIM and the green cards here, ticking the
 * workers, and FWCMS, the Calling Visa and PLKS, with an entry for every worker, on RecordStage. What CLAB pays for them
 * (FOMEMA, the PLKS and the green card) is asked for in VDR > Payment Requests, listed here. What was recorded wrong is put right for the
 * workers ticked in the list with Bulk Edit (VdrBatch::correct()). Until the first worker arrives, they can
 * close the batch. Its letters print from here too.
 */
#[Layout('layouts.app')]
#[Title('Batch Details')]
class Show extends Component implements ViewOnlyInModule
{
    use ChangesPaymentAdvices, ClosesOffRejection, KeepsVdrDocuments, KeepsVdrLog, ListsVdrBatchWorkers, MarksDone;

    public const TABS = ['workers', 'approval', 'payments', 'documents', 'log', 'details'];

    /** Said when someone else recorded a step meanwhile for one of the workers ticked. */
    private const MOVED_ON = 'A worker ticked has moved on since. Close this and try again.';

    public VdrBatch $batch;

    #[Url(except: 'workers')]
    public string $tab = 'workers';

    /** The worker to take out of the draft. */
    public ?int $removingId = null;

    /** What must be put right in a received batch sent back to its draft. */
    public string $sendBackReason = '';

    /** The date of the step being recorded: arrived, handed over, submitted to JIM, no PLKS, rejected or closed, or the contract's start. */
    public string $actionDate = '';

    /** @var list<string> the batch workers a step is recorded for: arrival, contract, handover, JIM or green card */
    public array $progressIds = [];

    /** What is recorded of them at the arrival: arrived, or did not turn up (ptm). */
    public string $arrivalOutcome = 'arrived';

    /** What happened to the eVisas being recorded: submitted or printed. */
    public string $evisaStep = 'submitted';

    /** @var list<string> the batch workers whose eVisas were */
    public array $evisaIds = [];

    /** What happened to the green cards being recorded: processed, received, or employer, processed and paid by the employer. */
    public string $greenCardStep = 'processed';

    /** The proforma invoice they were processed on, if known: one for all of them. */
    public string $proformaInvoice = '';

    /** The worker who will get none, and of what: a VdrBatchWorker::NONE_TO_COME key. */
    public ?int $noneId = null;

    #[Locked]
    public string $nonePaper = 'plks';

    /** Why FWCMS rejected the batch, why it is closed, or why a worker's PLKS or green card will not come. */
    public string $actionReason = '';

    /** Outsource: how long the contract runs, in months (usually 12). */
    public string $contractMonths = '';

    /** @var list<string> the batch workers ticked in the table, for Bulk Edit */
    public array $tickedIds = [];

    /** @var list<int> those Bulk Edit is open for: the ones ticked, or one worker from their row */
    #[Locked]
    public array $correctingIds = [];

    /** @var array<string, ?string> what they have, by VdrBatch::CORRECTABLE column, to change: blank where they differ */
    public array $corrections = [];

    /** @var array<string, string> $corrections as the window opened: only what changed since is saved */
    #[Locked]
    public array $correctionsBefore = [];

    public function viewOnlyModule(): string
    {
        return 'vdr';
    }

    public function viewOnlyActions(): array
    {
        return ['downloadDocument', 'sortWorkers', 'exportWorkers'];
    }

    public function viewOnlyProperties(): array
    {
        return ['tab', 'workerSearch'];
    }

    public function mount(VdrBatch $batch): void
    {
        $this->batch = $batch;

        if (! in_array($this->tab, self::TABS, true)) {
            $this->tab = 'workers';
        }

        if (session()->has('toast')) {
            Flux::toast(variant: session('toast_variant', 'success'), text: session('toast'));
        }
    }

    protected function logOwner(): VdrBatch
    {
        return $this->batch;
    }

    protected function documentOwner(): VdrBatch
    {
        return $this->batch;
    }

    protected function doneRecord(): VdrBatch
    {
        return $this->batch;
    }

    /** A payment advice issued to the contractor before there was a batch is for this one (ChangesPaymentAdvices). */
    public function useAdvice(int $id): void
    {
        $this->useAdviceFor($this->batch, $id);
    }

    // ----- Draft: workers -----

    public function confirmRemove(int $workerId): void
    {
        abort_unless($this->batch->canChangeWorkers(), 400);
        $this->removingId = $workerId;
        Flux::modal('batch-remove-worker')->show();
    }

    /** Take a worker out of the draft: their place goes back to the quota. */
    public function removeWorker(): void
    {
        abort_unless($this->batch->canChangeWorkers(), 400);
        $worker = $this->batch->workers()->findOrFail($this->removingId);

        DB::transaction(function () use ($worker) {
            $worker->delete();
            VdrLog::event($this->batch, "Took {$worker->name} ({$worker->passport_no}) out of the batch.", auth()->user()->name);
        });

        Flux::modal('batch-remove-worker')->close();
        Flux::toast(variant: 'success', text: "Took {$worker->name} out of batch {$this->batch->batch_no}. The place is back in the quota.");
        $this->reset('removingId');
    }

    // ----- Received and Processed -----

    /** Those who can tick the status waiting now, by name (StatusLists). */
    #[Computed]
    public function tickers(): SupportCollection
    {
        $next = $this->batch->nextTick();

        return $next ? StatusLists::members("vdr.{$next['tick']}")->pluck('name') : collect();
    }

    /** The approval steps the batch goes through once processed, as set up now: "Verified by Finance (Chong Mei Ling)". */
    #[Computed]
    public function stepsAhead(): SupportCollection
    {
        return ApprovalFlow::with('steps.approver')->firstWhere('type', 'vdr_batch')?->steps
            ->map(fn ($step) => $step->name.($step->approver ? " ({$step->approver->name})" : ''))->toBase() ?? collect();
    }

    /** Asks first, before the status waiting now is ticked. */
    public function startTick(): void
    {
        abort_unless($this->batch->canTick(auth()->user()), 403);
        abort_if((bool) $this->batch->tickProblem(), 400);
        Flux::modal('batch-tick')->show();
    }

    public function markReceived(): void
    {
        $this->ticked($this->batch->markReceived(auth()->user()), "Batch {$this->batch->batch_no} received.",
            fn () => $this->tickers->isEmpty() ? '' : ' Next: '.$this->tickers->join(', ', ' or ').' to mark it as processed.');
    }

    /** Processed: whoever ticks it is the person in charge, and it is sent for approval in their name. */
    public function markProcessed(): void
    {
        $this->ticked($this->batch->markProcessed(auth()->user()), "Batch {$this->batch->batch_no} processed and sent for approval.",
            fn () => " Next: {$this->batch->approvalRequest->sentToLabel()}.");
    }

    public function startSendBack(): void
    {
        abort_unless($this->batch->canSendBack(auth()->user()), 403);
        $this->reset('sendBackReason');
        $this->resetValidation();
        Flux::modal('batch-send-back')->show();
    }

    /** A received batch with something to put right goes back to its draft, before it is processed. */
    public function sendBack(): void
    {
        $this->validate(['sendBackReason' => ['required', 'string', 'max:500']], [
            'sendBackReason.required' => 'Give the reason, so Operation know what to put right.',
        ], ['sendBackReason' => 'reason']);

        $this->ticked($this->batch->sendBack(auth()->user(), $this->sendBackReason), "Batch {$this->batch->batch_no} sent back to draft.");
        $this->reset('sendBackReason');
    }

    // ----- In approval -----

    public function startTakeBack(): void
    {
        abort_unless((bool) $this->batch->approvalRequest?->canBeTakenBackBy(auth()->user()), 403);
        Flux::modal('batch-take-back')->show();
    }

    /** Whoever ticked Processed (or a Super Admin) takes it back before it is decided: a draft, to change and tick again. */
    public function takeBack(): void
    {
        $request = $this->batch->approvalRequest;
        abort_unless($request !== null, 403);
        $this->ticked($request->takeBack(auth()->user()), "Batch {$this->batch->batch_no} taken back. It is a draft now: put it right, then tick Received and Processed again.");
    }

    /** Closes the question asked and says it is done, with what is $next, or $why it wasn't: someone else was first. */
    private function ticked(?string $why, string $done, ?callable $next = null): void
    {
        foreach (['batch-tick', 'batch-send-back', 'batch-take-back'] as $modal) {
            Flux::modal($modal)->close();
        }
        $this->batch->refresh();
        unset($this->tickers);
        $why === null
            ? Flux::toast(variant: 'success', text: $done.($next ? $next() : ''))
            : Flux::toast(variant: 'warning', text: $why);
    }

    // ----- Once approved -----

    /** CLAB quotas the batch can be submitted to FWCMS under: with none, the page says so before FWCMS is opened. */
    #[Computed]
    public function clabQuotas(): Collection
    {
        return $this->batch->status === 'approved'
            ? VdrQuota::availableFor($this->batch)->withUsed()->orderBy('expires_at')->get()
            : new Collection;
    }

    /**
     * Open the window of $step (VdrBatch::NEXT_ACTIONS), when it is recorded here. The contract, the handover and JIM
     * start with every worker waiting ticked; for an arrival, staff tick who came that day, unless only one is waited for.
     */
    public function startProgress(string $step): void
    {
        $pending = $this->batch->pendingSteps()[$step] ?? null;
        abort_unless(isset($pending['modal']), 400);

        if ($pending['modal'] === 'batch-evisa') {
            $this->startEvisa();

            return;
        }
        if ($pending['modal'] === 'batch-green-card') {
            $this->startGreenCard($step === 'green-card-payment');

            return;
        }

        $this->reset('progressIds', 'arrivalOutcome');
        $this->resetValidation();
        $this->actionDate = today()->toDateString();
        $this->contractMonths = (string) OutsourceContract::MONTHS;
        if ($step !== 'arrival' || $pending['workers']->count() === 1) {
            $this->progressIds = $pending['workers']->map(fn (VdrBatchWorker $worker) => (string) $worker->id)->all();
        }

        Flux::modal($pending['modal'])->show();
    }

    /** From a worker's row: they will not come. The arrival window, on Did not turn up (PTM) with them ticked. */
    public function startPtm(int $workerId): void
    {
        abort_unless($this->batch->canRecordPtm() && $this->batch->toArrive()->contains('id', $workerId), 400);
        $this->resetValidation();
        $this->arrivalOutcome = 'ptm';
        $this->progressIds = [(string) $workerId];
        $this->actionDate = today()->toDateString();
        Flux::modal('batch-arrival')->show();
    }

    /** Those who can arrive have a visa; anyone not here yet can be PTM. */
    public function updatedArrivalOutcome(): void
    {
        $this->reset('progressIds');
        $this->resetValidation();
    }

    public function startReject(): void
    {
        abort_unless($this->batch->status === 'submitted', 400);
        $this->reset('actionReason');
        $this->resetValidation();
        $this->actionDate = today()->toDateString();
        Flux::modal('batch-reject')->show();
    }

    public function rejectByFwcms(): void
    {
        abort_unless($this->batch->status === 'submitted', 400);
        $this->validate([
            'actionReason' => ['required', 'string', 'max:255'],
            'actionDate' => $this->dateRules($this->batch->fwcms_submitted_at),
        ], [], ['actionReason' => 'reason', 'actionDate' => 'rejection date']);

        $this->batch->rejectByFwcms(auth()->user(), $this->actionReason, Carbon::parse($this->actionDate));
        $this->done('batch-reject', "Batch {$this->batch->batch_no} recorded as rejected by FWCMS.");
    }

    /** Tick the workers whose eVisas were submitted, or printed: how an outsource batch's workers come, and alongside a Normal one's Calling Visas. */
    public function startEvisa(): void
    {
        // What those still without a visa wait for; once everyone has one, what is left to record
        $noVisa = $this->batch->pendingSteps()['visa']['workers'] ?? new Collection;
        $step = match (true) {
            $noVisa->whereNull('evisa_submitted_at')->isNotEmpty() => 'submitted',
            $noVisa->isNotEmpty() => 'printed',
            default => collect(['submitted', 'printed'])->first(fn (string $step) => $this->batch->evisaWaiting($step)->isNotEmpty()),
        };
        abort_unless($step !== null, 400);

        $this->reset('evisaIds');
        $this->resetValidation();
        $this->evisaStep = $step;
        $this->actionDate = today()->toDateString();
        Flux::modal('batch-evisa')->show();
    }

    /** The other step lists other workers. */
    public function updatedEvisaStep(): void
    {
        $this->reset('evisaIds');
        $this->resetValidation();
    }

    public function recordEvisa(): void
    {
        abort_unless(in_array($this->evisaStep, ['submitted', 'printed'], true), 400);
        $waiting = $this->batch->evisaWaiting($this->evisaStep);
        $chosen = $waiting->whereIn('id', $this->evisaIds);
        $this->validate([
            'evisaIds' => ['required', 'array'],
            'evisaIds.*' => [Rule::in($waiting->modelKeys())],
            'actionDate' => $this->dateRules($this->evisaStep === 'submitted' ? $this->batch->fwcms_submitted_at : $chosen->max('evisa_submitted_at')),
        ], [
            'evisaIds.required' => 'Tick at least one worker.',
            'evisaIds.*.in' => self::MOVED_ON,
        ], ['actionDate' => $this->evisaStep === 'submitted' ? 'submission date' : 'printed date']);

        $this->batch->recordEvisa(auth()->user(), $this->evisaStep, $chosen->modelKeys(), Carbon::parse($this->actionDate));
        $this->done('batch-evisa', "eVisa {$this->evisaStep} for {$chosen->count()} ".str('worker')->plural($chosen->count()).'.');
    }

    /** The workers ticked arrived on this date, or did not turn up (PTM). The others are still to arrive. */
    public function recordArrival(): void
    {
        $ptm = $this->arrivalOutcome === 'ptm';
        abort_if($ptm && ! $this->batch->canRecordPtm(), 400);
        $waiting = $ptm ? $this->batch->toArrive() : $this->batch->arrivalWaiting();
        $chosen = $this->validateProgress($waiting, fn (Collection $chosen) => [
            'actionDate' => $this->dateRules($this->batch->visa_approved_at),
        ], fn (): array => [
            'actionDate.after_or_equal' => "The batch's first visa was printed on {$this->batch->visa_approved_at?->format('d M Y')}. If that date is wrong, undo that worker's visa and record it again.",
        ], ['actionDate' => $ptm ? 'date' : 'arrival date']);

        $on = Carbon::parse($this->actionDate);
        $ptm ? $this->batch->recordPtm(auth()->user(), $on, $chosen->modelKeys()) : $this->batch->recordArrival(auth()->user(), $on, $chosen->modelKeys());

        $this->batch->refresh();
        $left = $this->batch->toArrive()->count();
        $this->done('batch-arrival', match (true) {
            $this->batch->status === 'closed' => "None of the workers turned up. Batch {$this->batch->batch_no} is closed; their places stay used.",
            $this->batch->status === 'completed' => "PTM recorded. Batch {$this->batch->batch_no} is complete.",
            default => ($ptm ? 'PTM' : 'Arrival').' recorded for '.$this->counted($chosen).'.'.($left ? " {$left} still to arrive." : ''),
        });
    }

    /** A worker said not to have turned up came after all, or was ticked by mistake. */
    public function undoPtm(int $workerId): void
    {
        $worker = $this->batch->workers()->findOrFail($workerId);
        abort_unless($this->batch->canUndoPtm($worker), 400);
        $this->batch->undoPtm(auth()->user(), $worker);
        $this->batch->refresh();
        Flux::toast(variant: 'success', text: "{$worker->name} is still to arrive again.");
    }

    /** A visa (a VdrBatch::VISAS key) recorded for the wrong worker, or with a wrong receipt or date: it is to be recorded again. */
    public function undoVisa(int $workerId, string $kind): void
    {
        abort_unless(isset(VdrBatch::VISAS[$kind]), 400);
        $worker = $this->batch->workers()->findOrFail($workerId);
        abort_unless($this->batch->canUndoVisa($worker, $kind), 400);
        $this->batch->undoVisa(auth()->user(), $worker, $kind);
        $this->batch->refresh();
        Flux::toast(variant: 'success', text: VdrBatch::VISAS[$kind]['name']." of {$worker->name} undone. Record it again when it is ready.");
    }

    /** They did not arrive after all, or left before the handover: a contract made for them is taken back too. */
    public function undoArrival(int $workerId): void
    {
        $worker = $this->batch->workers()->findOrFail($workerId);
        abort_unless($this->batch->canUndoArrival($worker), 400);
        if ($this->isBeingPaidFor($worker)) {
            return;
        }
        $hadContract = $worker->hasContract();
        $this->batch->undoArrival(auth()->user(), $worker);
        $this->batch->refresh();
        Flux::toast(variant: 'success', text: "{$worker->name} is still to arrive again.".($hadContract ? ' Their contract is taken back: do not use a printed copy.' : ''));
    }

    /** Whether an open payment request would still pay for $worker, who then can't be taken out: said in a toast. */
    private function isBeingPaidFor(VdrBatchWorker $worker): bool
    {
        if (($why = $worker->openPaymentProblem()) !== null) {
            Flux::toast(variant: 'warning', text: $why);
        }

        return $why !== null;
    }

    /** Outsource: CLAB's contract (usually a year) for the workers ticked, planned to start on the handover date (which then sets the final dates). */
    public function generateContract(): void
    {
        $chosen = $this->validateProgress($this->batch->contractWaiting(), function (Collection $chosen): array {
            $arrived = $chosen->max('entry_date');

            return [
                'actionDate' => ['required', 'date', ...($arrived ? ['after_or_equal:'.$arrived->toDateString()] : []), 'before_or_equal:'.today()->addDays(90)->toDateString()],
                'contractMonths' => ['required', 'integer', 'min:1', 'max:'.OutsourceContract::MAX_MONTHS],
            ];
        }, fn (Collection $chosen): array => [
            'actionDate.after_or_equal' => 'The contract cannot start before the workers arrived ('.$chosen->max('entry_date')?->format('d M Y').').',
            'actionDate.before_or_equal' => 'The contract must start within 90 days.',
            'contractMonths.max' => 'A contract runs '.OutsourceContract::MAX_MONTHS.' months at most.',
        ], ['actionDate' => 'contract start date', 'contractMonths' => 'contract length']);

        $this->batch->generateContract(auth()->user(), Carbon::parse($this->actionDate), $chosen->modelKeys(), (int) $this->contractMonths);
        $this->done('batch-contract', "Contract generated for {$this->counted($chosen)}. Print it for both parties to sign, then hand them over.");
    }

    public function handOver(): void
    {
        $chosen = $this->validateProgress($this->batch->handoverWaiting(), fn (Collection $chosen) => [
            'actionDate' => $this->dateRules($chosen->max('entry_date')),
        ], attributes: ['actionDate' => 'handover date']);
        if ($problem = $this->batch->handoverProblem($chosen)) {
            $this->addError('progressIds', $problem);

            return;
        }

        $this->batch->handOver(auth()->user(), Carbon::parse($this->actionDate), $chosen->modelKeys());
        $this->done('batch-handover', "Handed over to {$this->batch->workorder->contractor->name}: {$this->counted($chosen)} added to Labour.");
    }

    /** The workers ticked were submitted to Immigration (JIM) on this date. The others can be later. */
    public function submitToJim(): void
    {
        $chosen = $this->validateProgress($this->batch->jimWaiting(), fn (Collection $chosen) => [
            'actionDate' => $this->dateRules($chosen->max('handed_over_at')),
        ], fn (Collection $chosen): array => [
            'actionDate.after_or_equal' => "It can't be before the handover ({$chosen->max('handed_over_at')?->format('d M Y')}).",
        ], ['actionDate' => 'date']);

        $this->batch->submitToJim(auth()->user(), Carbon::parse($this->actionDate), $chosen->modelKeys());
        $this->done('batch-jim', "Submitted to JIM: {$this->counted($chosen)}. Next: request the PLKS payment.");
    }

    /** Tick the workers whose green cards were processed, or received: first what is still to be processed; or, $byEmployer, those whose employer paid CIDB. */
    public function startGreenCard(bool $byEmployer = false): void
    {
        $step = collect($byEmployer ? ['employer'] : ['processed', 'received'])->first(fn (string $step) => $this->batch->greenCardWaiting($step)->isNotEmpty());
        abort_if($step === null, 400);
        $this->reset('progressIds', 'proformaInvoice');
        $this->resetValidation();
        $this->greenCardStep = $step;
        $this->actionDate = today()->toDateString();
        Flux::modal('batch-green-card')->show();
    }

    /** The other step lists other workers. */
    public function updatedGreenCardStep(): void
    {
        $this->reset('progressIds');
        $this->resetValidation();
    }

    public function recordGreenCards(): void
    {
        abort_unless(in_array($this->greenCardStep, ['processed', 'employer', 'received'], true), 400);
        $processed = $this->greenCardStep !== 'received';
        $since = fn (Collection $chosen): ?CarbonInterface => $chosen->max(fn (VdrBatchWorker $worker) => $this->greenCardSince($worker));
        $chosen = $this->validateProgress($this->batch->greenCardWaiting($this->greenCardStep), fn (Collection $chosen) => [
            'actionDate' => $this->dateRules($since($chosen)),
            'proformaInvoice' => ['nullable', 'string', 'max:255'],
        ], fn (Collection $chosen): array => [
            'actionDate.after_or_equal' => 'It can\'t be before '.match (true) {
                ! $processed => 'their green card was processed',
                $chosen->contains(fn (VdrBatchWorker $worker) => $worker->greenCardTransferredOn()?->equalTo($since($chosen))) => 'the money was transferred',
                default => 'their PLKS was received from JIM',
            }." ({$since($chosen)?->format('d M Y')}).",
        ], ['actionDate' => 'date', 'proformaInvoice' => 'proforma invoice']);

        $this->batch->recordGreenCards(auth()->user(), $this->greenCardStep, Carbon::parse($this->actionDate), $chosen->modelKeys(), $this->proformaInvoice);
        $this->batch->refresh();
        $left = $this->batch->greenCardWaiting($this->greenCardStep)->count();
        $this->done('batch-green-card', 'Green card '.($processed ? 'processed' : 'received')." for {$this->counted($chosen)}.".match (true) {
            $this->batch->status === 'completed' => " Batch {$this->batch->batch_no} is complete.",
            $left > 0 => " {$left} still ".($left === 1 ? 'waits' : 'wait').' for theirs.',
            $this->greenCardStep === 'processed' => ' Add the receipt to the payment request.',
            default => '',
        });
    }

    /** The day a worker's green card can be recorded from, at the step chosen: received, once it was processed; processed, once they had their PLKS and the money to pay CIDB with was transferred, if it was asked for. */
    public function greenCardSince(VdrBatchWorker $worker): ?CarbonInterface
    {
        return $this->greenCardStep === 'received' ? $worker->green_card_processed_at
            : collect([$worker->plks_printed_at, $worker->greenCardTransferredOn()])->filter()->max();
    }

    /** From a worker's row, once handed over: they left before their $paper (VdrBatchWorker::NONE_TO_COME) came, so none will. */
    public function startNone(int $workerId, string $paper): void
    {
        $worker = isset(VdrBatchWorker::NONE_TO_COME[$paper]) ? $this->batch->canGetNone($paper)->firstWhere('id', $workerId) : null;
        abort_if($worker === null, 400);
        if ($this->isBeingPaidFor($worker)) {
            return;
        }
        $this->reset('actionReason');
        $this->resetValidation();
        $this->noneId = $workerId;
        $this->nonePaper = $paper;
        $this->actionDate = today()->toDateString();
        Flux::modal('batch-none')->show();
    }

    /** The batch no longer waits for the worker's PLKS, or green card. Recorded by someone else meanwhile, the window says so. */
    public function recordNone(): void
    {
        $worker = $this->batch->canGetNone($this->nonePaper)->firstWhere('id', $this->noneId);
        if ($worker === null || $this->isBeingPaidFor($worker)) {
            return;
        }
        [$since, $event] = match (true) {
            $worker->plks_printed_at !== null => [$worker->plks_printed_at, "'s PLKS was received from JIM"],
            $worker->jim_submitted_at !== null => [$worker->jim_submitted_at, ' was submitted to JIM'],
            default => [$worker->handed_over_at, ' was handed over'],
        };
        $this->validate([
            'actionReason' => ['required', 'string', 'max:255'],
            'actionDate' => $this->dateRules($since),
        ], [
            'actionDate.after_or_equal' => "{$worker->name}{$event} on {$since->format('d M Y')}.",
        ], ['actionReason' => 'reason', 'actionDate' => 'date']);

        $this->batch->recordNone(auth()->user(), $worker, $this->nonePaper, $this->actionReason, Carbon::parse($this->actionDate));
        $this->done('batch-none', 'No '.VdrBatchWorker::NONE_TO_COME[$this->nonePaper]['name']." will come for {$worker->name}.".match (true) {
            $this->batch->status === 'completed' => " Batch {$this->batch->batch_no} is complete.",
            ($left = $this->batch->canGetNone($this->nonePaper)->count()) > 0 => " {$left} still ".($left === 1 ? 'waits' : 'wait').' for theirs.',
            default => '',
        });
    }

    /** A worker's PLKS or green card will come after all, or they were marked by mistake. */
    public function undoNone(int $workerId, string $paper): void
    {
        $worker = $this->batch->workers()->findOrFail($workerId);
        abort_unless(isset(VdrBatchWorker::NONE_TO_COME[$paper]) && $this->batch->canUndoNone($worker, $paper), 400);
        $this->batch->undoNone(auth()->user(), $worker, $paper);
        $this->batch->refresh();
        Flux::toast(variant: 'success', text: "The batch waits for {$worker->name}'s ".VdrBatchWorker::NONE_TO_COME[$paper]['name'].' again.');
    }

    /**
     * Checks the workers ticked for a step, against those $waiting for it, with the step's own $rules for them.
     *
     * @param  Collection<int, VdrBatchWorker>  $waiting
     * @param  callable(Collection<int, VdrBatchWorker>): array<string, list<mixed>>  $rules
     * @param  ?callable(Collection<int, VdrBatchWorker>): array<string, string>  $messages
     * @param  array<string, string>  $attributes
     * @return Collection<int, VdrBatchWorker> those ticked
     */
    private function validateProgress(Collection $waiting, callable $rules, ?callable $messages = null, array $attributes = []): Collection
    {
        $chosen = $waiting->whereIn('id', $this->progressIds)->values();
        $this->validate([
            'progressIds' => ['required', 'array'],
            'progressIds.*' => [Rule::in($waiting->modelKeys())],
        ] + $rules($chosen), [
            'progressIds.required' => 'Tick at least one worker.',
            'progressIds.*.in' => self::MOVED_ON,
        ] + ($messages ? $messages($chosen) : []), $attributes);

        return $chosen;
    }

    // ----- Bulk Edit -----

    /** @return Collection<int, VdrBatchWorker> the workers Bulk Edit is open for */
    #[Computed]
    public function correcting(): Collection
    {
        return $this->batch->workers->whereIn('id', $this->correctingIds)->values();
    }

    /** @return Collection<int, Recruiter> by name: shown ones, and those the workers have */
    #[Computed]
    public function recruiterOptions(): Collection
    {
        return Recruiter::where('is_active', true)->orWhereIn('id', $this->correcting->pluck('recruiter_id')->filter())->orderBy('name')->get();
    }

    /** Bulk Edit, for the workers ticked, or for one from their row: filled in with what they all have. */
    public function startCorrect(?int $workerId = null): void
    {
        abort_unless($this->batch->canCorrect(), 400);
        $workers = $this->batch->workers->whereIn('id', $workerId ? [$workerId] : array_map(intval(...), $this->tickedIds));
        abort_if($workers->isEmpty(), 400);

        $this->resetValidation();
        $this->correctingIds = $workers->modelKeys();
        unset($this->correcting, $this->recruiterOptions);
        $this->corrections = $this->correctionsBefore = collect(VdrBatch::CORRECTABLE)->map(function (string $label, string $column) use ($workers): string {
            $values = $workers->map(fn (VdrBatchWorker $worker) => $worker->{$column} instanceof CarbonInterface ? $worker->{$column}->toDateString() : (string) $worker->{$column})->unique();

            return $values->count() === 1 ? $values->first() : '';
        })->all();
        Flux::modal('batch-correct')->show();
    }

    /** Saves what was changed in Bulk Edit, for every worker it is open for. A field left as it was, or blank, stays. */
    public function correct(): void
    {
        // The batch ended meanwhile: the window says so
        if (! $this->batch->canCorrect() || $this->correcting->isEmpty()) {
            return;
        }

        $changes = collect(array_intersect_key($this->corrections, VdrBatch::CORRECTABLE))->map(fn ($value) => is_scalar($value) ? trim((string) $value) : '')
            ->reject(fn (string $value, string $column) => $value === '' || $value === ($this->correctionsBefore[$column] ?? ''))->all();
        if (array_diff_key($changes, $this->batch->correctable($this->correcting))) {
            $this->addError('corrections', 'What was recorded for these workers has changed since. Close this and try again.');

            return;
        }

        $date = ['bail', 'date_format:Y-m-d', 'before_or_equal:today'];
        $this->validate(collect(array_intersect_key([
            'biodata_type' => [Rule::in(array_keys(VdrBiodata::typesFor($this->batch->workorder)))],
            'recruiter_id' => [Rule::in($this->recruiterOptions->modelKeys())],
            'fwcms_ref' => ['string', 'max:50'], 'cv_receipt_no' => ['string', 'max:50'], 'proforma_invoice' => ['string', 'max:255'],
        ], $changes) + array_fill_keys(array_keys($changes), $date))->mapWithKeys(fn (array $rules, string $column) => ["corrections.{$column}" => $rules])->all(), [
            'corrections.*.before_or_equal' => 'The date cannot be in the future.',
        ], collect(VdrBatch::CORRECTABLE)->mapWithKeys(fn (string $label, string $column) => ["corrections.{$column}" => lcfirst($label)])->all());

        foreach ($this->batch->correctionProblems($this->correcting, $changes) as $column => $problem) {
            $this->addError("corrections.{$column}", $problem);
        }
        if ($this->getErrorBag()->isNotEmpty()) {
            return;
        }

        $workers = $this->correcting;
        if ($changes) {
            $this->batch->correct(auth()->user(), $workers->modelKeys(), $changes);
        }
        $this->done('batch-correct', $changes ? collect($changes)->keys()->map(fn (string $column) => VdrBatch::CORRECTABLE[$column])->join(', ', ' and ')." changed for {$this->counted($workers)}." : 'Nothing changed.');
        $this->reset('tickedIds', 'correctingIds', 'corrections', 'correctionsBefore');
        unset($this->correcting, $this->recruiterOptions);
    }

    private function counted(Collection $workers): string
    {
        return $workers->count().' '.str('worker')->plural($workers->count());
    }

    public function startClose(): void
    {
        abort_unless($this->batch->canClose(), 400);
        $this->reset('actionReason');
        $this->resetValidation();
        $this->actionDate = today()->toDateString();
        Flux::modal('batch-close')->show();
    }

    public function closeBatch(): void
    {
        abort_unless($this->batch->canClose(), 400);
        $this->validate([
            'actionReason' => ['required', 'string', 'max:255'],
            'actionDate' => $this->dateRules($this->batch->submitted_at),
        ], [], ['actionReason' => 'reason', 'actionDate' => 'closing date']);

        $this->batch->close(auth()->user(), $this->actionReason, Carbon::parse($this->actionDate));
        $this->done('batch-close', "Batch {$this->batch->batch_no} closed. Its workers keep their quota places.");
    }

    /** @return list<string> a date from $after up to today */
    private function dateRules(?\DateTimeInterface $after): array
    {
        return ['required', 'date', 'before_or_equal:today', ...($after ? ['after_or_equal:'.$after->format('Y-m-d')] : [])];
    }

    private function done(string $modal, string $toast): void
    {
        Flux::modal($modal)->close();
        Flux::toast(variant: 'success', text: $toast);
        $this->reset('progressIds', 'arrivalOutcome', 'evisaIds', 'noneId', 'proformaInvoice', 'actionReason', 'actionDate', 'contractMonths');
        $this->batch->refresh();
    }

    public function render()
    {
        $this->batch->load(['workorder.contractor', 'workorder.quota', 'workorder.act446Quota', 'workers.labourWorker', 'workers.recruiter', 'workers.paymentRequests', 'placedContracts', 'clabQuota', 'logs', 'documents', 'doneMarks',
            'approvalRequests.requester', ...array_map(fn (string $relation) => "approvalRequests.{$relation}", ApprovalRequest::WITH_APPROVERS)]);
        $this->batch->setRelation('approvalRequest', $this->batch->approvalRequests->last());

        return view('livewire.vdr.batches.show', [
            'payments' => $this->batch->paymentRequests()->with(PaymentRequest::forList())->get(),
            'removing' => $this->removingId ? $this->batch->workers->firstWhere('id', $this->removingId) : null,
        ]);
    }
}
