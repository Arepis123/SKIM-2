<?php

namespace App\Livewire\Vdr\Batches;

use App\Livewire\Concerns\KeepsVdrDocuments;
use App\Livewire\Concerns\KeepsVdrLog;
use App\Livewire\Concerns\PicksVdrBiodata;
use App\Models\VdrBatch;
use App\Models\VdrLog;
use App\Models\VdrQuota;
use App\Models\VdrWorkorder;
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
 * batch's documents, the tracking log and the batch's details. While the batch is a draft, staff can add workers (within the quota)
 * or take them out, which gives the place back, then send it for approval. In approval, the staff member
 * whose step is waiting does it here, or returns the batch to Operation. The CEO's step is in Notifications.
 * Once approved, staff record each stage here (VdrBatch::NEXT_ACTIONS): FWCMS, the Calling Visa, arrival,
 * handover and PLKS; an outsource batch's contract comes before its handover. Until the workers arrive, they can
 * close the batch. Its letters print from here too.
 */
#[Layout('layouts.app')]
#[Title('Batch details')]
class Show extends Component
{
    use KeepsVdrDocuments, KeepsVdrLog, PicksVdrBiodata;

    public const TABS = ['workers', 'approval', 'documents', 'log', 'details'];

    public VdrBatch $batch;

    #[Url(except: 'workers')]
    public string $tab = 'workers';

    /** The worker to take out of the draft. */
    public ?int $removingId = null;

    public string $stepComment = '';

    public string $returnReason = '';

    /** The date of the stage being recorded: submitted, visa approved, arrived, handed over, PLKS issued, rejected or closed. */
    public string $actionDate = '';

    /** @var array<int, string> per batch worker ID: their FWCMS reference, CV receipt or permit no. */
    public array $entries = [];

    /** @var array<int, string> per batch worker ID: when their permit (PLKS) expires */
    public array $permitExpiry = [];

    public string $clabQuotaId = '';

    /** @var list<string> the batch workers who did not turn up */
    public array $ptmIds = [];

    /** Why FWCMS rejected the batch, or why it is closed. */
    public string $actionReason = '';

    /** Outsource: how long the contract runs, in months (usually 12). */
    public string $contractMonths = '';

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

    protected function pickingFor(): VdrWorkorder
    {
        return $this->batch->workorder;
    }

    protected function pickingCountry(): string
    {
        return $this->batch->country;
    }

    protected function logOwner(): VdrBatch
    {
        return $this->batch;
    }

    protected function documentOwner(): VdrBatch
    {
        return $this->batch;
    }

    // ----- Draft: workers -----

    public function startAdding(): void
    {
        abort_unless($this->batch->canChangeWorkers(), 400);
        $this->reset('biodataIds', 'biodataSearch', 'candidatesShown');
        $this->resetValidation();
        Flux::modal('batch-add-workers')->show();
    }

    public function addWorkers(): void
    {
        abort_unless($this->batch->canChangeWorkers(), 400);
        $this->validate($this->biodataRules(), $this->biodataMessages());

        $picked = $this->pickedBiodata();
        DB::transaction(function () use ($picked) {
            $this->batch->addWorkers($picked);
            VdrLog::event($this->batch, 'Added '.$picked->count().' '.str('worker')->plural($picked->count()).': '.$picked->pluck('name')->join(', ').'.', auth()->user()->name);
        });

        Flux::modal('batch-add-workers')->close();
        $left = $this->batch->workorder->quotaLeft();
        Flux::toast(variant: 'success', text: "Added {$picked->count()} ".str('worker')->plural($picked->count())." to batch {$this->batch->batch_no}. {$left} ".str('place')->plural($left).' left in the quota.');
        $this->reset('biodataIds', 'biodataSearch', 'candidatesShown');
    }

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
            ? "{$done}. Sent to Management for the CEO's approval."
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

    /** CLAB quotas the batch can be submitted to FWCMS under. */
    #[Computed]
    public function clabQuotas(): Collection
    {
        return $this->batch->status === 'approved'
            ? VdrQuota::availableFor($this->batch)->withUsed()->orderBy('expires_at')->get()
            : new Collection;
    }

    /** Open the form for the stage the batch is at (VdrBatch::NEXT_ACTIONS), filled in with what is known. */
    public function startProgress(): void
    {
        $next = $this->batch->nextAction();
        abort_unless((bool) $next, 400);

        $this->reset('entries', 'permitExpiry', 'clabQuotaId', 'ptmIds', 'actionReason');
        $this->resetValidation();
        $this->actionDate = today()->toDateString();
        $this->contractMonths = (string) $this->batch->contractMonths();
        // FWCMS references and CV receipts for every worker; permits for those handed over
        foreach ($this->batch->workers as $worker) {
            match ($this->batch->status) {
                'approved' => $this->entries[$worker->id] = (string) $worker->fwcms_ref,
                'submitted' => $this->entries[$worker->id] = (string) $worker->cv_receipt_no,
                'handed_over' => $worker->worker_id ? [
                    $this->entries[$worker->id] = (string) $worker->labourWorker?->permit_no,
                    $this->permitExpiry[$worker->id] = today()->addYear()->subDay()->toDateString(),
                ] : null,
                default => null,
            };
        }
        if ($this->clabQuotas->count() === 1) {
            $this->clabQuotaId = (string) $this->clabQuotas->first()->id;
        }
        unset($this->clabQuotas);

        Flux::modal($next['modal'])->show();
    }

    public function submitToFwcms(): void
    {
        abort_unless($this->batch->status === 'approved', 400);
        $this->validate([
            'clabQuotaId' => ['required', Rule::in($this->clabQuotas->modelKeys())],
            ...$this->entryRules($this->batch->workers->modelKeys()),
            'actionDate' => $this->dateRules($this->batch->approvalRequest?->decided_at ?? $this->batch->submitted_at),
        ], [
            'clabQuotaId.required' => 'Choose the CLAB quota it is submitted under.',
        ], ['clabQuotaId' => 'CLAB quota', 'actionDate' => 'submission date', 'entries.*' => 'FWCMS reference']);

        $quota = VdrQuota::findOrFail((int) $this->clabQuotaId);
        $this->batch->submitToFwcms(auth()->user(), $quota, $this->entries, Carbon::parse($this->actionDate));
        $this->done('batch-fwcms', "Batch {$this->batch->batch_no} submitted to FWCMS under {$quota->approval_no}.");
    }

    public function recordVisa(): void
    {
        abort_unless($this->batch->status === 'submitted', 400);
        $this->validate([
            ...$this->entryRules($this->batch->workers->modelKeys()),
            'actionDate' => $this->dateRules($this->batch->fwcms_submitted_at),
        ], [], ['actionDate' => 'approval date', 'entries.*' => 'CV receipt']);

        $this->batch->recordVisa(auth()->user(), $this->entries, Carbon::parse($this->actionDate));
        $this->done('batch-visa', "Calling Visa recorded for batch {$this->batch->batch_no}. Next: record who arrives.");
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

    public function recordPermits(): void
    {
        abort_unless($this->batch->status === 'handed_over', 400);
        $ids = $this->batch->workers->whereNotNull('worker_id')->modelKeys();
        $this->validate([
            ...$this->entryRules($ids),
            'permitExpiry' => ['required', 'array', 'required_array_keys:'.implode(',', $ids)],
            'permitExpiry.*' => ['required', 'date', 'after:actionDate'],
            'actionDate' => $this->dateRules($this->batch->handed_over_at),
        ], [], ['actionDate' => 'issue date', 'entries.*' => 'permit no.', 'permitExpiry.*' => 'permit expiry']);

        $this->batch->recordPermits(auth()->user(), collect($ids)->mapWithKeys(fn (int $id) => [
            $id => ['permit_no' => $this->entries[$id], 'expires_at' => $this->permitExpiry[$id]],
        ])->all(), Carbon::parse($this->actionDate));
        $this->done('batch-permits', "PLKS recorded. Batch {$this->batch->batch_no} is complete.");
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

    /**
     * One entry for each of these batch workers, all different.
     *
     * @param  list<int>  $ids
     * @return array<string, list<string>>
     */
    private function entryRules(array $ids): array
    {
        return [
            'entries' => ['required', 'array', 'required_array_keys:'.implode(',', $ids)],
            'entries.*' => ['required', 'string', 'max:50', 'distinct:ignore_case'],
        ];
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
        $this->reset('entries', 'permitExpiry', 'clabQuotaId', 'ptmIds', 'actionReason', 'actionDate', 'contractMonths');
        $this->batch->refresh();
    }

    public function render()
    {
        $this->batch->load('workorder.contractor', 'workorder.quota', 'workorder.act446Quota', 'workers.labourWorker', 'workers.recruiter', 'clabQuota', 'approvalSteps', 'logs', 'documents', 'approvalRequest.requester', 'approvalRequest.decider');

        return view('livewire.vdr.batches.show', [
            'removing' => $this->removingId ? $this->batch->workers->firstWhere('id', $this->removingId) : null,
        ]);
    }
}
