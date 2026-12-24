<?php

namespace App\Livewire\Vdr\Batches;

use App\Livewire\Concerns\ChangesPaymentAdvices;
use App\Livewire\Concerns\KeepsVdrDocuments;
use App\Livewire\Concerns\KeepsVdrLog;
use App\Livewire\Concerns\ListsVdrBatchWorkers;
use App\Livewire\Concerns\MarksDone;
use App\Livewire\Concerns\ViewOnlyInModule;
use App\Models\ApprovalFlow;
use App\Models\ApprovalRequest;
use App\Models\VdrBatch;
use App\Models\VdrLog;
use App\Models\VdrQuota;
use App\Support\OutsourceContract;
use App\Support\StatusLists;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Batch details: the workorder's quota as it stood at this batch, the workers, the approval, the batch's documents, the
 * tracking log and the batch's details. While the batch is a draft, staff can add workers (within the quota, on
 * AddWorkers) or take them out, which gives the place back. Those on the status lists then tick Received, and Processed,
 * which sends it for approval; until it is processed they can send it back to draft. It is approved in Notifications,
 * step by step; meanwhile whoever ticked Processed can take it back to draft here.
 * Once approved, staff record each stage (VdrBatch::NEXT_ACTIONS): arrival and handover here, and FWCMS, the Calling
 * Visa and PLKS, with an entry for every worker, on RecordStage; an outsource batch's contract comes before its
 * handover. Until the workers arrive, they can close the batch. Its letters print from here too.
 */
#[Layout('layouts.app')]
#[Title('Batch Details')]
class Show extends Component implements ViewOnlyInModule
{
    use ChangesPaymentAdvices, KeepsVdrDocuments, KeepsVdrLog, ListsVdrBatchWorkers, MarksDone;

    public const TABS = ['workers', 'approval', 'documents', 'log', 'details'];

    public VdrBatch $batch;

    #[Url(except: 'workers')]
    public string $tab = 'workers';

    /** The worker to take out of the draft. */
    public ?int $removingId = null;

    /** What must be put right in a received batch sent back to its draft. */
    public string $sendBackReason = '';

    /** The date of the stage being recorded: arrived, handed over, rejected or closed, or the contract's start. */
    public string $actionDate = '';

    /** @var list<string> the batch workers who did not turn up */
    public array $ptmIds = [];

    /** Why FWCMS rejected the batch, or why it is closed. */
    public string $actionReason = '';

    /** Outsource: how long the contract runs, in months (usually 12). */
    public string $contractMonths = '';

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
            Flux::toast(variant: 'success', text: session('toast'));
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

    /** Take a worker out of the draft: their place goes back to the quota, and their biodata can be picked again. */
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

    /** Open the modal for the stage the batch is at, when it is recorded here (VdrBatch::NEXT_ACTIONS). */
    public function startProgress(): void
    {
        $next = $this->batch->nextAction();
        abort_unless(isset($next['modal']), 400);

        $this->reset('ptmIds', 'actionReason');
        $this->resetValidation();
        $this->actionDate = today()->toDateString();
        $this->contractMonths = (string) $this->batch->contractMonths();

        Flux::modal($next['modal'])->show();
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

    public function recordArrival(): void
    {
        abort_unless($this->batch->status === 'visa_approved', 400);
        $this->validate([
            'ptmIds' => ['array'],
            'ptmIds.*' => [Rule::in($this->batch->workers->modelKeys())],
            'actionDate' => $this->dateRules($this->batch->visa_approved_at),
        ], [], ['actionDate' => 'arrival date']);

        $this->batch->recordArrival(auth()->user(), Carbon::parse($this->actionDate), $this->ptmIds);
        $ptm = count($this->ptmIds);
        $this->done('batch-arrival', $this->batch->fresh()->status === 'closed'
            ? "None of the workers turned up. Batch {$this->batch->batch_no} is closed; their places stay used."
            : 'Arrival recorded'.($ptm ? ", {$ptm} PTM" : '').'. Next: hand the workers over to the contractor.');
    }

    /** Outsource: CLAB's contract (usually a year), planned to start on the handover date (which then sets the final dates). */
    public function generateContract(): void
    {
        abort_unless($this->batch->canGenerateContract(), 400);
        $arrived = $this->batch->arrived_at;
        $this->validate([
            'actionDate' => ['required', 'date', 'after_or_equal:'.$arrived->toDateString(), 'before_or_equal:'.today()->addDays(90)->toDateString()],
            'contractMonths' => ['required', 'integer', 'min:1', 'max:'.OutsourceContract::MAX_MONTHS],
        ], [
            'actionDate.after_or_equal' => 'The contract cannot start before the workers arrived ('.$arrived->format('d M Y').').',
            'actionDate.before_or_equal' => 'The contract must start within 90 days.',
            'contractMonths.max' => 'A contract runs '.OutsourceContract::MAX_MONTHS.' months at most.',
        ], ['actionDate' => 'contract start date', 'contractMonths' => 'contract length']);

        $this->batch->generateContract(auth()->user(), Carbon::parse($this->actionDate), (int) $this->contractMonths);
        $this->done('batch-contract', 'Contract generated. Print it for both parties to sign, then hand the workers over.');
    }

    public function handOver(): void
    {
        abort_unless($this->batch->status === 'arrived', 400);
        $this->validate(['actionDate' => $this->dateRules($this->batch->arrived_at)], [], ['actionDate' => 'handover date']);

        $this->batch->handOver(auth()->user(), Carbon::parse($this->actionDate));
        $count = $this->batch->workers()->whereNotNull('worker_id')->count();
        $this->done('batch-handover', "Handed over to {$this->batch->workorder->contractor->name}: {$count} ".str('worker')->plural($count).' added to Labour.');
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
        $this->reset('ptmIds', 'actionReason', 'actionDate', 'contractMonths');
        $this->batch->refresh();
    }

    public function render()
    {
        $this->batch->load(['workorder.contractor', 'workorder.quota', 'workorder.act446Quota', 'workers.labourWorker', 'workers.recruiter', 'clabQuota', 'logs', 'documents', 'doneMarks',
            'approvalRequests.requester', ...array_map(fn (string $relation) => "approvalRequests.{$relation}", ApprovalRequest::WITH_APPROVERS)]);
        $this->batch->setRelation('approvalRequest', $this->batch->approvalRequests->last());

        return view('livewire.vdr.batches.show', [
            'removing' => $this->removingId ? $this->batch->workers->firstWhere('id', $this->removingId) : null,
        ]);
    }
}
