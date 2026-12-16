<?php

namespace App\Livewire\Vdr\Batches;

use App\Livewire\Concerns\KeepsVdrDocuments;
use App\Livewire\Concerns\KeepsVdrLog;
use App\Livewire\Concerns\MarksDone;
use App\Livewire\Concerns\ViewOnlyInModule;
use App\Models\VdrBatch;
use App\Models\VdrLog;
use App\Models\VdrQuota;
use App\Support\OutsourceContract;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Batch details: the workorder's quota as it stood at this batch, the workers, the approval chain, the
 * batch's documents, the tracking log and the batch's details. While the batch is a draft, staff can add workers (within the quota,
 * on AddWorkers) or take them out, which gives the place back, then send it for approval. In approval, the staff member
 * whose step is waiting does it here, or returns the batch to Operation. The CEO's step is in Notifications.
 * Once approved, staff record each stage (VdrBatch::NEXT_ACTIONS): arrival and handover here, and FWCMS, the Calling
 * Visa and PLKS, with an entry for every worker, on RecordStage; an outsource batch's contract comes before its
 * handover. Until the workers arrive, they can close the batch. Its letters print from here too.
 */
#[Layout('layouts.app')]
#[Title('Batch details')]
class Show extends Component implements ViewOnlyInModule
{
    use KeepsVdrDocuments, KeepsVdrLog, MarksDone;

    public const TABS = ['workers', 'approval', 'documents', 'log', 'details'];

    public VdrBatch $batch;

    #[Url(except: 'workers')]
    public string $tab = 'workers';

    /** The worker to take out of the draft. */
    public ?int $removingId = null;

    public string $stepComment = '';

    public string $returnReason = '';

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
        return ['downloadDocument'];
    }

    public function viewOnlyProperties(): array
    {
        return ['tab'];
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

    // ----- Approval chain -----

    public function startSend(): void
    {
        abort_if((bool) $this->batch->sendProblem(), 400);
        Flux::modal('batch-send')->show();
    }

    public function sendForApproval(): void
    {
        $this->batch->sendForApproval(auth()->user());

        Flux::modal('batch-send')->close();
        Flux::toast(variant: 'success', text: "Batch {$this->batch->batch_no} sent for approval. Operation have been notified.");
        $this->batch->refresh();
    }

    public function startStep(): void
    {
        abort_unless($this->batch->canActOnStep(auth()->user()), 403);
        $this->reset('stepComment');
        $this->resetValidation();
        Flux::modal('batch-step')->show();
    }

    public function completeStep(): void
    {
        abort_unless($this->batch->canActOnStep(auth()->user()), 403);
        $this->validate(['stepComment' => ['nullable', 'string', 'max:500']], [], ['stepComment' => 'comment']);

        $done = VdrBatch::APPROVAL_STEPS[$this->batch->approval_step]['label'];
        $this->batch->completeStep(auth()->user(), $this->stepComment);
        $next = VdrBatch::APPROVAL_STEPS[$this->batch->approval_step];

        Flux::modal('batch-step')->close();
        Flux::toast(variant: 'success', text: $this->batch->approval_step === 'ceo_approved'
            ? "{$done}. Sent to the CEO for approval."
            : "{$done}. Next: {$next['holder']}, who have been notified.");
        $this->reset('stepComment');
        $this->batch->refresh();
    }

    public function startReturn(): void
    {
        abort_unless($this->batch->canActOnStep(auth()->user()), 403);
        $this->reset('returnReason');
        $this->resetValidation();
        Flux::modal('batch-return')->show();
    }

    public function returnToOperation(): void
    {
        abort_unless($this->batch->canActOnStep(auth()->user()), 403);
        $this->validate(['returnReason' => ['required', 'string', 'max:500']], [
            'returnReason.required' => 'Give the reason, so Operation know what to put right.',
        ], ['returnReason' => 'reason']);

        $this->batch->returnToOperation(auth()->user(), $this->returnReason);

        Flux::modal('batch-return')->close();
        Flux::toast(variant: 'success', text: "Batch {$this->batch->batch_no} returned to Operation as a draft.");
        $this->reset('returnReason');
        $this->batch->refresh();
    }

    // ----- After the CEO's approval -----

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
        $this->done('batch-contract', "Contract {$this->batch->contract_no} generated. Print it for both parties to sign, then hand the workers over.");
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
        $this->batch->load('workorder.contractor', 'workorder.quota', 'workorder.act446Quota', 'workers.labourWorker', 'workers.recruiter', 'clabQuota', 'approvalSteps', 'logs', 'documents', 'approvalRequest.requester', 'approvalRequest.decider', 'doneMarks');

        return view('livewire.vdr.batches.show', [
            'removing' => $this->removingId ? $this->batch->workers->firstWhere('id', $this->removingId) : null,
        ]);
    }
}
