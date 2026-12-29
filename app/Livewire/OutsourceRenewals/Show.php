<?php

namespace App\Livewire\OutsourceRenewals;

use App\Livewire\Concerns\AsksAboutRunaways;
use App\Livewire\Concerns\ClosesOffRejection;
use App\Livewire\Concerns\KeepsRenewalDocuments;
use App\Livewire\Concerns\KeepsRenewalLog;
use App\Livewire\Concerns\ListsOutsourceRenewalWorkers;
use App\Livewire\Concerns\MarksDone;
use App\Livewire\Concerns\ProcessesRenewals;
use App\Livewire\Concerns\TagsTheRecord;
use App\Livewire\Concerns\ViewOnlyInModule;
use App\Models\ApprovalRequest;
use App\Models\OutsourceRenewal;
use App\Models\OutsourceRenewalLog;
use App\Models\OutsourceRenewalWorker;
use App\Models\Worker;
use App\Models\WorkerContract;
use Carbon\CarbonInterface;
use Flux\Flux;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Outsource renewal details: the workers with their FOMEMA medical and where each stands, the payment requests, the
 * tracking log, the approval and the renewal's details. Staff send an unfit worker home (COM) at any stage before
 * FWCMS. While it is a draft they can change a worker's new passport or permit date, or take a worker out. Those on the
 * status list then tick Processed, which sends it for approval (ProcessesRenewals): it is approved in Notifications.
 * Once approved, each worker goes on alone (OutsourceRenewal::pendingSteps()). FOMEMA is recorded, and payment requests
 * (a FOMEMA checkup or appeal, Lanjutan) asked for, on pages of their own (RecordFomema, RequestPayment); the requests
 * are approved in Notifications too, and on the Payments tab marked paid, sent again once returned, or cancelled. A
 * renewed worker with a contractor then gets a new contract, made on the New contracts page (Contracts) and listed on the Details tab. Uploading the ePass to e-CLAB,
 * staff ask the contractors of the workers ticked about their runaway workers (AsksAboutRunaways). On the Documents tab
 * they upload documents to the renewal, each for it only or for some of its workers too (KeepsRenewalDocuments).
 */
#[Layout('layouts.app')]
#[Title('Outsource Renewal')]
class Show extends Component implements ViewOnlyInModule
{
    use AsksAboutRunaways, ClosesOffRejection, KeepsRenewalDocuments, KeepsRenewalLog, ListsOutsourceRenewalWorkers, MarksDone, ProcessesRenewals, TagsTheRecord;

    public const TABS = ['workers', 'payments', 'documents', 'log', 'approval', 'details'];

    public OutsourceRenewal $renewal;

    #[Url(except: 'workers')]
    public string $tab = 'workers';

    /** The renewal worker being changed, taken out, left out or sent home. */
    public ?int $workerId = null;

    public string $newPassportNo = '';

    public ?string $newPassportExpiry = null;

    public string $newPermitDate = '';

    /** A worker leaving the renewal: their substatus from now. */
    public string $substatusAfter = '';

    /** A Worker::STATUSES key: follows the substatus chosen, unless staff change it. */
    public string $statusAfter = '';

    /** The date of what is being recorded. */
    public string $actionDate = '';

    /** The FWCMS submission note, or the payment's ref. no. */
    public string $actionNote = '';

    /** Why the renewal is closed, a worker left out or sent home, or a payment request cancelled. */
    public string $actionReason = '';

    /** The worker stage (OutsourceRenewal::WORKER_STAGES) whose step is being recorded. */
    public string $progressStage = '';

    /** @var list<string> the renewal worker IDs ticked for the step being recorded */
    public array $progressIds = [];

    /** @var array<int, string> submitting on FWCMS: renewal worker ID => 'submit', 'wait', or an OutsourceRenewal::HOLD_REASONS key */
    public array $fwcmsChoices = [];

    /** The payment request being paid or cancelled. */
    public ?int $paymentId = null;

    public function viewOnlyModule(): string
    {
        return 'renewal';
    }

    public function viewOnlyActions(): array
    {
        return ['downloadDocument', 'sortWorkers', 'exportWorkers'];
    }

    public function viewOnlyProperties(): array
    {
        return ['tab', 'tags', 'workerSearch'];
    }

    public function mount(OutsourceRenewal $renewal): void
    {
        $this->renewal = $renewal;

        if (! in_array($this->tab, self::TABS, true)) {
            $this->tab = 'workers';
        }

        if (session()->has('toast')) {
            Flux::toast(variant: 'success', text: session('toast'));
        }
    }

    protected function logOwner(): OutsourceRenewal
    {
        return $this->renewal;
    }

    protected function taggedRecord(): OutsourceRenewal
    {
        return $this->renewal;
    }

    protected function documentRenewal(): OutsourceRenewal
    {
        return $this->renewal;
    }

    protected function runawayRenewal(): OutsourceRenewal
    {
        return $this->renewal;
    }

    /**
     * Uploading to e-CLAB: the contractors of the workers ticked, those back with CLAB left out.
     *
     * @return list<int>|null
     */
    protected function askingContractorIds(): ?array
    {
        if ($this->progressStage !== 'tp_received') {
            return null;
        }

        return $this->renewal->workers()->where('stage', 'tp_received')->whereIn('id', array_map('intval', $this->progressIds))
            ->with('labourWorker.contractor')->get()
            ->filter(fn (OutsourceRenewalWorker $worker) => $worker->labourWorker?->contractor_id && ! $worker->isWithClab())
            ->map(fn (OutsourceRenewalWorker $worker) => $worker->labourWorker->contractor_id)
            ->unique()->values()->all();
    }

    /** Uploading to e-CLAB: the runaway workers to ask about follow the workers ticked. */
    public function updatedProgressIds(): void
    {
        if ($this->progressStage === 'tp_received') {
            $this->forgetRunaways();
            $this->startAskingAboutRunaways();
        }
    }

    protected function doneRecord(): OutsourceRenewal
    {
        return $this->renewal;
    }

    // ----- Draft: workers -----

    /** A worker's new passport (if they have one) and the permit date applied for. */
    public function editWorker(int $workerId): void
    {
        abort_unless($this->renewal->isDraft(), 400);
        $worker = $this->renewal->workers()->findOrFail($workerId);

        $this->workerId = $worker->id;
        $this->newPassportNo = (string) $worker->new_passport_no;
        $this->newPassportExpiry = $worker->new_passport_expires_at?->toDateString();
        $this->newPermitDate = $worker->new_permit_expires_at->toDateString();
        $this->resetValidation();
        Flux::modal('outsource-edit-worker')->show();
    }

    public function saveWorker(): void
    {
        abort_unless($this->renewal->isDraft(), 400);
        $worker = $this->renewal->workers()->findOrFail($this->workerId);
        $latestPermit = Worker::latestPermitExpiry($worker->permit_expires_at);
        $this->newPassportNo = (string) Worker::cleanPassportNo($this->newPassportNo);

        $this->validate([
            'newPassportNo' => ['nullable', 'string', 'max:20', Rule::notIn([$worker->passport_no]), ...$worker->labourWorker ? [$worker->labourWorker->passportOfNoOneElse()] : []],
            'newPassportExpiry' => ['nullable', 'required_with:newPassportNo', 'date', 'after:today'],
            'newPermitDate' => ['required', 'date', 'before_or_equal:'.$latestPermit->toDateString(),
                ...($worker->permit_expires_at ? ['after:'.$worker->permit_expires_at->toDateString()] : [])],
        ], [
            'newPassportNo.not_in' => 'That is the passport already on record.',
            'newPassportNo.unique' => 'Another record in Labour has this passport no. If the one on this worker\'s record is a mistake, correct it there in Edit Worker.',
            'newPassportExpiry.required_with' => 'Pick the new passport\'s expiry date.',
            'newPermitDate.after' => 'The new permit date must be after the last one.',
            'newPermitDate.before_or_equal' => 'A work permit lasts a year: the new permit date can be at most '.$latestPermit->format('d M Y').'.',
        ], ['newPassportNo' => 'new passport no.', 'newPassportExpiry' => 'new passport expiry', 'newPermitDate' => 'new permit date']);

        $newPassport = $this->newPassportNo ?: null;
        $worker->update([
            'new_passport_no' => $newPassport,
            'new_passport_expires_at' => $newPassport ? $this->newPassportExpiry : null,
            'new_permit_expires_at' => $this->newPermitDate,
        ]);
        OutsourceRenewalLog::event($this->renewal, "Updated {$worker->name}: ".($newPassport ? "new passport {$newPassport}, " : '').'new permit date '.Carbon::parse($this->newPermitDate)->format('d M Y').'.', auth()->user()->name);

        Flux::modal('outsource-edit-worker')->close();
        Flux::toast(variant: 'success', text: "Saved {$worker->name}.");
        $this->reset('workerId', 'newPassportNo', 'newPassportExpiry', 'newPermitDate');
    }

    /**
     * Take a worker out of the draft; after the approval, leave out one still to submit on FWCMS, with why; or send an
     * unfit worker home (COM, $sendHome). Staff choose the status of a worker still Renewal In-Progress (for COM, of any).
     */
    public function confirmRemove(int $workerId, bool $sendHome = false): void
    {
        $worker = $this->renewal->workers()->findOrFail($workerId);
        abort_unless($sendHome ? $worker->canBeSentHome() : ($this->renewal->isDraft() || ($this->renewal->isAfterApproval() && $worker->stage === 'approved')), 400);

        $this->workerId = $worker->id;
        $this->substatusAfter = $sendHome ? OutsourceRenewal::COM_SUBSTATUS : (string) $worker->substatus_before;
        $this->statusAfter = $sendHome ? Worker::statusForSubstatus(OutsourceRenewal::COM_SUBSTATUS) : ($worker->status_before ?? $worker->labourWorker?->status ?? 'active');
        $this->reset('actionReason');
        $this->resetValidation();
        Flux::modal($sendHome ? 'outsource-send-home' : 'outsource-remove-worker')->show();
    }

    public function updatedSubstatusAfter(): void
    {
        if ($this->substatusAfter !== '') {
            $this->statusAfter = Worker::statusForSubstatus($this->substatusAfter);
        }
    }

    public function removeWorker(): void
    {
        $worker = $this->renewal->workers()->findOrFail($this->workerId);
        $choosing = $worker->needsStatusChoice();
        $draft = $this->renewal->isDraft();

        $rules = [
            ...($choosing ? $this->statusRules($worker) : []),
            ...($draft ? [] : ['actionReason' => ['required', 'string', 'max:255']]),
        ];
        if ($rules !== []) {
            $this->validate($rules, ['actionReason.required' => 'Give the reason, for the tracking log.'], ['substatusAfter' => 'substatus', 'statusAfter' => 'status', 'actionReason' => 'reason']);
        }

        $substatus = $choosing ? $this->substatusAfter : null;
        $status = $choosing ? $this->statusAfter : null;
        if ($draft) {
            $this->renewal->removeWorker($worker, auth()->user(), $substatus, $status);
        } else {
            $this->renewal->leaveOut($worker, auth()->user(), $this->actionReason, $substatus, $status);
        }

        $this->reset('workerId', 'substatusAfter', 'statusAfter');
        $this->done('outsource-remove-worker', ($draft ? "Took {$worker->name} out of renewal {$this->renewal->workorder_no}." : "{$worker->name} left out: not submitted on FWCMS.")
            .($choosing ? ' Now '.Worker::STATUSES[$status]['label']." · {$substatus}." : ''));
    }

    /** Unfit: the worker goes home (COM, processed in e-CLAB), with the substatus and status chosen. */
    public function sendHome(): void
    {
        $worker = $this->renewal->workers()->findOrFail($this->workerId);
        $this->validate([
            ...($worker->labourWorker ? $this->statusRules($worker) : []),
            'actionReason' => ['nullable', 'string', 'max:255'],
        ], [], ['substatusAfter' => 'substatus', 'statusAfter' => 'status', 'actionReason' => 'note']);

        $substatus = $worker->labourWorker ? $this->substatusAfter : null;
        $status = $worker->labourWorker ? $this->statusAfter : null;
        $this->renewal->sendHome($worker, auth()->user(), $this->actionReason, $substatus, $status);

        $this->reset('workerId', 'substatusAfter', 'statusAfter');
        $this->done('outsource-send-home', "{$worker->name} goes home (COM). Process it in e-CLAB.");
    }

    /** @return array<string, list<mixed>> */
    private function statusRules(OutsourceRenewalWorker $worker): array
    {
        return [
            'substatusAfter' => ['required', Rule::in($worker->substatusChoices())],
            'statusAfter' => ['required', Rule::in(array_keys(Worker::STATUSES))],
        ];
    }

    /** A worker on hold is let go, to submit with the others. */
    public function releaseHold(int $workerId): void
    {
        $worker = $this->renewal->workers()->findOrFail($workerId);
        $this->renewal->releaseHold($worker, auth()->user());
        Flux::toast(variant: 'success', text: "{$worker->name} is no longer on hold.");
        $this->renewal->refresh();
    }

    // ----- New contracts -----

    /** @return Collection<int, OutsourceRenewalWorker> the renewed workers with a contractor whose new contract is still to make */
    #[Computed]
    public function contractsToMake(): Collection
    {
        return OutsourceRenewal::contractsToMake()->where('outsource_renewal_workers.outsource_renewal_id', $this->renewal->id)
            ->select('outsource_renewal_workers.*')->orderBy('outsource_renewal_workers.name')->get();
    }

    /** @return Collection<int, WorkerContract> the new contracts made for the renewal's workers, a row a worker */
    #[Computed]
    public function contractsMade(): Collection
    {
        return WorkerContract::where('outsource_renewal_id', $this->renewal->id)->with('contractor')->orderBy('id')->get();
    }

    // ----- Payment requests -----

    /** A returned payment request goes for approval again, from its first step. */
    public function resendPayment(int $paymentId): void
    {
        $payment = $this->renewal->paymentRequests()->findOrFail($paymentId);
        abort_unless(auth()->user()->canEdit('renewal'), 403);
        $why = $payment->sendForApproval(auth()->user());
        Flux::toast(variant: $why === null ? 'success' : 'warning', text: $why ?? "Payment request {$payment->reference_no} sent for approval again. Next: {$payment->approvalRequest->sentToLabel()}.");
        $this->renewal->refresh();
    }

    public function startPaid(int $paymentId): void
    {
        abort_unless($this->renewal->paymentRequests()->findOrFail($paymentId)->canMarkPaid(auth()->user()), 403);
        $this->paymentId = $paymentId;
        $this->reset('actionNote');
        $this->resetValidation();
        $this->actionDate = today()->toDateString();
        Flux::modal('outsource-paid')->show();
    }

    public function markPaid(): void
    {
        $payment = $this->renewal->paymentRequests()->findOrFail($this->paymentId);
        abort_unless($payment->canMarkPaid(auth()->user()), 403);
        $this->validate([
            'actionDate' => $this->dateRules($payment->approvalRequest?->decided_at),
            'actionNote' => ['nullable', 'string', 'max:100'],
        ], [], ['actionDate' => 'payment date', 'actionNote' => 'payment ref. no.']);

        $payment->markPaid(auth()->user(), Carbon::parse($this->actionDate), $this->actionNote);
        $this->reset('paymentId');
        $this->done('outsource-paid', "Payment request {$payment->reference_no} paid.".($payment->purpose === 'lanjutan' ? ' Its workers wait for the ePass.' : ''));
    }

    public function startCancelPayment(int $paymentId): void
    {
        abort_unless($this->renewal->paymentRequests()->findOrFail($paymentId)->canCancel(auth()->user()), 403);
        $this->paymentId = $paymentId;
        $this->reset('actionReason');
        $this->resetValidation();
        Flux::modal('outsource-cancel-payment')->show();
    }

    public function cancelPayment(): void
    {
        $payment = $this->renewal->paymentRequests()->findOrFail($this->paymentId);
        abort_unless($payment->canCancel(auth()->user()), 403);
        $this->validate(['actionReason' => ['required', 'string', 'max:255']], [], ['actionReason' => 'reason']);

        $payment->cancel(auth()->user(), $this->actionReason);
        $this->reset('paymentId');
        $this->done('outsource-cancel-payment', "Payment request {$payment->reference_no} cancelled.".($this->renewal->isOpen() ? ' Its workers can go on another request.' : ''));
    }

    // ----- After the approval: each worker goes on alone -----

    /** Open the form for the workers at $stage (OutsourceRenewal::pendingSteps()), every one ready ticked. */
    public function startProgress(string $stage): void
    {
        $step = collect($this->renewal->pendingSteps())->firstWhere('stage', $stage);
        abort_unless(isset($step['modal']), 400);

        $this->reset('actionNote', 'progressIds', 'fwcmsChoices', 'runawayAnswers');
        $this->resetValidation();
        $this->progressStage = $stage;
        $this->actionDate = today()->toDateString();

        if ($stage === 'approved') {
            foreach ($step['workers'] as $worker) {
                $this->fwcmsChoices[$worker->id] = 'submit';
            }
            foreach ($step['held']->concat($step['waiting']) as $worker) {
                $this->fwcmsChoices[$worker->id] = $worker->hold_reason ?? 'wait';
            }
        } else {
            $this->progressIds = $step['workers']->pluck('id')->map(fn (int $id) => (string) $id)->all();
        }
        if ($stage === 'tp_received') {
            $this->startAskingAboutRunaways();
        }

        Flux::modal($step['modal'])->show();
    }

    /** On FWCMS: the workers chosen go (FOMEMA suitable each); the others wait, or are put on hold. */
    public function submitToFwcms(): void
    {
        $waiting = $this->workersAt('approved')->keyBy('id');
        $choices = collect($this->fwcmsChoices)->only($waiting->keys()->all());
        $submitIds = $choices->filter(fn (string $choice) => $choice === 'submit')->keys()->all();
        $holds = $choices->reject(fn (string $choice) => $choice === 'submit')->map(fn (string $choice) => $choice === 'wait' ? null : $choice)->all();

        $this->validate([
            'actionDate' => $this->dateRules($this->renewal->approvalRequest?->decided_at ?? $this->renewal->submitted_at),
            'actionNote' => ['nullable', 'string', 'max:100'],
            'fwcmsChoices.*' => ['required', Rule::in(['submit', 'wait', ...array_keys(OutsourceRenewal::HOLD_REASONS)])],
        ], [], ['actionDate' => 'date', 'actionNote' => 'comment', 'fwcmsChoices.*' => 'choice']);

        if (collect($submitIds)->contains(fn (int $id) => ! $waiting[$id]->isFomemaSuitable())) {
            $this->addError('fwcmsChoices', 'Only a worker FOMEMA found suitable can be submitted.');

            return;
        }
        if ($submitIds === [] && collect($holds)->every(fn (?string $reason, int $id) => $waiting[$id]->hold_reason === $reason)) {
            $this->addError('fwcmsChoices', 'Choose a worker to submit, or one to put on hold.');

            return;
        }

        $this->renewal->submitToFwcms(auth()->user(), Carbon::parse($this->actionDate), $this->actionNote, $submitIds, $holds);
        $this->done('outsource-fwcms', $submitIds ? count($submitIds).' '.str('worker')->plural(count($submitIds)).' submitted on FWCMS. Next: request the Lanjutan payment.' : 'Saved.');
    }

    public function recordTp(): void
    {
        $workers = $this->validateProgress('epass_received', 'date received');

        $this->renewal->recordTp(auth()->user(), Carbon::parse($this->actionDate), $workers->pluck('id')->all());
        $this->done('outsource-tp', 'CIDB temporary pass recorded for '.$this->workerCount($workers).'. Next: upload the ePass and the TP to e-CLAB.');
    }

    /**
     * Uploaded to e-CLAB, or kept by CLAB for a worker back with CLAB: the end for those workers. The contractors of the
     * uploaded ones are asked about their runaway workers, with any answer given there and then.
     */
    public function complete(): void
    {
        $workers = $this->validateProgress('tp_received', 'date');
        $this->validate($this->runawayRules(), [], ['runawayAnswers.*' => 'answer']);
        $answers = $this->runawayAnswersGiven();
        $on = Carbon::parse($this->actionDate);

        $this->renewal->recordRunawayAnswers(auth()->user(), $on, $answers, asking: true, contractorIds: $this->askingContractorIds());
        $this->renewal->complete(auth()->user(), $on, $workers->pluck('id')->all());
        $this->done('outsource-eclab', 'Done for '.$this->workerCount($workers).'.'.$this->runawayNote($answers, asking: true)
            .($this->renewal->refresh()->status === 'completed' ? " Renewal {$this->renewal->workorder_no} is complete." : ''));
    }

    /**
     * The workers ticked (at least one, every one at $stage) and the date, from the latest date any of them reached the
     * stage up to today.
     *
     * @return Collection<int, OutsourceRenewalWorker>
     */
    private function validateProgress(string $stage, string $dateName): Collection
    {
        $atStage = $this->workersAt($stage);
        $this->validate([
            'progressIds' => ['required', 'array', 'min:1'],
            'progressIds.*' => [Rule::in($atStage->pluck('id')->map(fn (int $id) => (string) $id)->all())],
        ], ['progressIds.required' => 'Tick at least one worker.', 'progressIds.min' => 'Tick at least one worker.', 'progressIds.*.in' => 'A worker ticked has moved on since. Close this and try again.']);

        $workers = $atStage->whereIn('id', array_map('intval', $this->progressIds))->values();
        $this->validate(['actionDate' => $this->dateRules($workers->map(fn (OutsourceRenewalWorker $worker) => $this->reachedOn($worker))->filter()->max())],
            [], ['actionDate' => $dateName]);

        return $workers;
    }

    /** @return Collection<int, OutsourceRenewalWorker> the renewal's workers at $stage: some, or else a 400 */
    private function workersAt(string $stage): Collection
    {
        abort_unless($this->renewal->isAfterApproval(), 400);
        $workers = $this->renewal->workers()->where('stage', $stage)->get();
        abort_if($workers->isEmpty(), 400);

        return $workers;
    }

    /** When the worker reached the stage they are at: no step can be recorded before it. */
    private function reachedOn(OutsourceRenewalWorker $worker): ?CarbonInterface
    {
        return match ($worker->stage) {
            'epass_received' => $worker->epass_received_at,
            'tp_received' => $worker->tp_received_at,
            default => $this->renewal->approvalRequest?->decided_at,
        };
    }

    private function workerCount(Collection $workers): string
    {
        return $workers->count() === 1 ? $workers->first()->name : $workers->count().' workers';
    }

    public function startClose(): void
    {
        abort_unless($this->renewal->canClose(), 400);
        $this->reset('actionReason', 'putStatusBack');
        $this->resetValidation();
        $this->actionDate = today()->toDateString();
        Flux::modal('outsource-close')->show();
    }

    public function closeRenewal(): void
    {
        abort_unless($this->renewal->canClose(), 400);
        $this->validate([
            'actionReason' => ['required', 'string', 'max:255'],
            'actionDate' => $this->dateRules($this->renewal->submitted_at),
        ], [], ['actionReason' => 'reason', 'actionDate' => 'closing date']);

        $this->done('outsource-close', $this->closeWith($this->actionReason, Carbon::parse($this->actionDate)));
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
        $this->reset('actionDate', 'actionNote', 'actionReason', 'progressStage', 'progressIds', 'fwcmsChoices', 'runawayAnswers');
        $this->forgetRunaways();
        $this->renewal->refresh();
    }

    public function render()
    {
        $this->renewal->load('workers.labourWorker.contractor', 'workers.contractor', 'workers.paymentRequests', 'logs', 'doneMarks',
            'paymentRequests.workers', 'paymentRequests.contractor', 'documents.workerDocuments.worker',
            ...array_map(fn (string $relation) => "paymentRequests.approvalRequest.{$relation}", ApprovalRequest::WITH_APPROVERS));
        $this->loadApproval();

        return view('livewire.outsource-renewals.show', [
            'editing' => $this->workerId ? $this->renewal->workers->firstWhere('id', $this->workerId) : null,
            'payment' => $this->paymentId ? $this->renewal->paymentRequests->firstWhere('id', $this->paymentId) : null,
        ]);
    }
}
