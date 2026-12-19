<?php

namespace App\Livewire\Renewals;

use App\Livewire\Concerns\KeepsRenewalLog;
use App\Livewire\Concerns\MarksDone;
use App\Livewire\Concerns\TagsTheRecord;
use App\Livewire\Concerns\ViewOnlyInModule;
use App\Models\PermitRenewal;
use App\Models\PermitRenewalLog;
use App\Models\PermitRenewalWorker;
use App\Models\SpecialPass;
use App\Models\Worker;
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
 * PLKS renewal details: the workers, the required documents and payment, the status (approval chain, then JIM, the CIDB
 * temporary pass, and the upload to e-CLAB or the handover at the counter), the tracking log and the application's details. While it is a
 * draft, staff tick off documents, key in the payment, change the workorder type, change a worker's new passport or permit
 * date, or take a worker out, then send it for approval. In approval, the staff member whose step is waiting does it here, or returns it to
 * Operation; the CEO's step is in Notifications. Once approved, each worker goes on alone: staff record each step here
 * for the workers ticked (PermitRenewal::pendingSteps()), put on hold a worker Immigration hold up, or leave out one
 * who won't go to JIM. Until a worker goes to JIM, they can close it. Each worker's Special Pass is shown; until a worker
 * goes to JIM, staff can apply for one from here (or by putting them on hold for one), sent to the CEO.
 */
#[Layout('layouts.app')]
#[Title('PLKS renewal')]
class Show extends Component implements ViewOnlyInModule
{
    use KeepsRenewalLog, MarksDone, TagsTheRecord;

    public const TABS = ['details', 'workers', 'log', 'approval', 'documents'];

    public PermitRenewal $renewal;

    #[Url(except: 'details')]
    public string $tab = 'details';

    /** A PermitRenewal::WORKORDER_TYPES key. */
    public string $workorderType = 'plks';

    /** @var array<string, string> REQUIRED_DOCUMENTS key => date received ('' = not yet) */
    public array $received = [];

    public string $receiptNo = '';

    /** @var list<string> FEES keys the official receipt covers */
    public array $fees = [];

    /** The renewal worker being changed, taken out, or left out after the approval. */
    public ?int $workerId = null;

    public string $newPassportNo = '';

    /** Y-m-d, or null once cleared with the date picker's clear button. */
    public ?string $newPassportExpiry = null;

    /** The last permit date, as in the passport (when SKIM had none, or it was wrong). */
    public string $lastPermitDate = '';

    public string $newPermitDate = '';

    /** Taking out a worker still Renewal In-Progress: their substatus from now (PermitRenewalWorker::substatusChoices). */
    public string $substatusAfter = '';

    /** A Worker::STATUSES key: follows the substatus chosen, unless staff change it. */
    public string $statusAfter = '';

    public string $stepComment = '';

    public string $returnReason = '';

    /**
     * The date of the stage being recorded: submitted to JIM, received from JIM, CIDB temporary pass, uploaded to e-CLAB,
     * contractor told, handed over or closed.
     */
    public string $actionDate = '';

    /** The JIM submission note (e.g. a batch code), JIM's ref. no., or the courier tracking no. */
    public string $actionNote = '';

    /** Why the application is closed, or why a worker is left out after the approval. */
    public string $actionReason = '';

    /** The worker stage (PermitRenewal::WORKER_STAGES) whose step is being recorded. */
    public string $progressStage = '';

    /** @var list<string> the renewal worker IDs ticked for the step being recorded */
    public array $progressIds = [];

    /** @var array<int, string> submitting to JIM: renewal worker ID => 'submit', or a PermitRenewal::HOLD_REASONS key */
    public array $jimChoices = [];

    /** Why a Special Pass is applied for (OptionLists 'special-pass-reasons', or typed). */
    public string $specialPassReason = '';

    /** A PermitRenewal::TOLD_VIA key. */
    public string $toldVia = 'email';

    /** A PermitRenewal::HANDOVER_TYPES key. */
    public string $handoverType = 'counter';

    public function viewOnlyModule(): string
    {
        return 'renewal';
    }

    public function viewOnlyActions(): array
    {
        return [];
    }

    public function viewOnlyProperties(): array
    {
        return ['tab', 'tags'];
    }

    public function mount(PermitRenewal $renewal): void
    {
        $this->renewal = $renewal;

        if (! in_array($this->tab, self::TABS, true)) {
            $this->tab = 'details';
        }

        foreach (PermitRenewal::REQUIRED_DOCUMENTS as $key => $label) {
            $this->received[$key] = $renewal->documentReceived($key)['on'] ?? '';
        }
        $this->workorderType = $renewal->workorder_type;
        $this->receiptNo = (string) $renewal->receipt_no;
        $this->fees = $renewal->fees ?? [];

        if (session()->has('toast')) {
            Flux::toast(variant: 'success', text: session('toast'));
        }
    }

    protected function logOwner(): PermitRenewal
    {
        return $this->renewal;
    }

    protected function taggedRecord(): PermitRenewal
    {
        return $this->renewal;
    }

    protected function doneRecord(): PermitRenewal
    {
        return $this->renewal;
    }

    // ----- Draft: workorder type, documents and payment -----

    /** Staff decide the workorder type; the page warns when it doesn't fit the workers' last permit dates. */
    public function updatedWorkorderType(): void
    {
        abort_unless($this->renewal->isDraft(), 400);
        $this->validate(['workorderType' => ['required', Rule::in(array_keys(PermitRenewal::WORKORDER_TYPES))]], [], ['workorderType' => 'workorder type']);

        if ($this->workorderType !== $this->renewal->workorder_type) {
            $this->renewal->update(['workorder_type' => $this->workorderType]);
            PermitRenewalLog::event($this->renewal, "Workorder type changed to {$this->renewal->workorderTypeLabel()}.", auth()->user()->name);
            Flux::toast(variant: 'success', text: 'Workorder type saved.');
        }
    }

    /** A required document's date received was picked (ticked off, by whoever picked it) or cleared: at the counter only. */
    public function updatedReceived(?string $value, string $key): void
    {
        abort_unless($this->renewal->isDraft() && $this->renewal->needsDocuments() && isset(PermitRenewal::REQUIRED_DOCUMENTS[$key]), 400);
        $this->validate(["received.{$key}" => ['nullable', 'date', 'before_or_equal:today']], [
            "received.{$key}.before_or_equal" => 'The date received cannot be in the future.',
        ]);

        $received = $this->renewal->documents_received ?? [];
        $label = PermitRenewal::REQUIRED_DOCUMENTS[$key];
        if ($value) {
            $on = Carbon::parse($value);
            $received[$key] = ['on' => $on->toDateString(), 'by' => auth()->user()->name];
            $event = "Required document received on {$on->format('d M Y')}: {$label}.";
        } else {
            unset($received[$key]);
            $event = "Required document no longer marked received: {$label}.";
        }

        $this->renewal->update(['documents_received' => $received ?: null]);
        PermitRenewalLog::event($this->renewal, $event, auth()->user()->name);
    }

    public function updatedReceiptNo(): void
    {
        abort_unless($this->renewal->isDraft(), 400);
        $label = $this->renewal->receiptLabel();
        $this->validate(['receiptNo' => ['nullable', 'string', 'max:50']], [], ['receiptNo' => lcfirst($label)]);

        $receiptNo = trim($this->receiptNo) ?: null;
        if ($receiptNo !== $this->renewal->receipt_no) {
            $this->renewal->update(['receipt_no' => $receiptNo]);
            PermitRenewalLog::event($this->renewal, $receiptNo ? "{$label} {$receiptNo} keyed in." : "{$label} cleared.", auth()->user()->name);
            Flux::toast(variant: 'success', text: "{$label} saved.");
        }
    }

    /** What the official receipt covers. e-CLAB sends only its payment's ref. no., so a renewal from e-CLAB has none. */
    public function updatedFees(): void
    {
        abort_unless($this->renewal->isDraft() && ! $this->renewal->isFromEclab(), 400);
        $this->validate(['fees' => ['array'], 'fees.*' => [Rule::in(array_keys(PermitRenewal::FEES))]]);

        $this->renewal->update(['fees' => array_values(array_unique($this->fees)) ?: null]);
    }

    // ----- Draft: workers -----

    /** A worker's new passport (if they brought one), the last permit date as in the passport, and the permit date applied for. */
    public function editWorker(int $workerId): void
    {
        abort_unless($this->renewal->isDraft(), 400);
        $worker = $this->renewal->workers()->findOrFail($workerId);

        $this->workerId = $worker->id;
        $this->newPassportNo = (string) $worker->new_passport_no;
        $this->newPassportExpiry = $worker->new_passport_expires_at?->toDateString();
        $this->lastPermitDate = (string) $worker->permit_expires_at?->toDateString();
        $this->newPermitDate = $worker->new_permit_expires_at->toDateString();
        $this->resetValidation();
        Flux::modal('renewal-edit-worker')->show();
    }

    public function saveWorker(): void
    {
        abort_unless($this->renewal->isDraft(), 400);
        $worker = $this->renewal->workers()->findOrFail($this->workerId);
        $latestPermit = Worker::latestPermitExpiry(strtotime($this->lastPermitDate) ? Carbon::parse($this->lastPermitDate) : null);

        $this->validate([
            'newPassportNo' => ['nullable', 'string', 'max:20', Rule::notIn([$worker->passport_no])],
            'newPassportExpiry' => ['nullable', 'required_with:newPassportNo', 'date', 'after:today'],
            'lastPermitDate' => ['required', 'date'],
            'newPermitDate' => ['required', 'date', 'after:lastPermitDate', 'before_or_equal:'.$latestPermit->toDateString()],
        ], [
            'newPassportNo.not_in' => 'That is the passport already on record.',
            'newPassportExpiry.required_with' => 'Pick the new passport\'s expiry date.',
            'lastPermitDate.required' => 'Key in the last permit date from the passport.',
            'newPermitDate.after' => 'The new permit date must be after the last one.',
            'newPermitDate.before_or_equal' => 'A work permit lasts a year: the new permit date can be at most '.$latestPermit->format('d M Y').'.',
        ], ['newPassportNo' => 'new passport no.', 'newPassportExpiry' => 'new passport expiry', 'lastPermitDate' => 'last permit date', 'newPermitDate' => 'new permit date']);

        $newPassport = strtoupper(trim($this->newPassportNo)) ?: null;
        $worker->update([
            'new_passport_no' => $newPassport,
            'new_passport_expires_at' => $newPassport ? $this->newPassportExpiry : null,
            'permit_expires_at' => $this->lastPermitDate,
            'new_permit_expires_at' => $this->newPermitDate,
        ]);
        PermitRenewalLog::event($this->renewal, "Updated {$worker->name}: ".($newPassport ? "new passport {$newPassport}, " : '').'new permit date '.Carbon::parse($this->newPermitDate)->format('d M Y').'.', auth()->user()->name);

        Flux::modal('renewal-edit-worker')->close();
        Flux::toast(variant: 'success', text: "Saved {$worker->name}.");
        $this->reset('workerId', 'newPassportNo', 'newPassportExpiry', 'lastPermitDate', 'newPermitDate');
    }

    /**
     * Take a worker out of the draft, or after the approval leave out one still to submit to JIM, with why. Staff choose
     * the status of a worker still Renewal In-Progress: at first, what they had before the renewal.
     */
    public function confirmRemove(int $workerId): void
    {
        $worker = $this->renewal->workers()->findOrFail($workerId);
        abort_unless($this->renewal->isDraft() || ($this->renewal->isAfterApproval() && $worker->stage === 'approved'), 400);

        $this->workerId = $worker->id;
        $this->substatusAfter = (string) $worker->substatus_before;
        $this->statusAfter = $worker->status_before ?? $worker->labourWorker?->status ?? 'active';
        $this->reset('actionReason');
        $this->resetValidation();
        Flux::modal('renewal-remove-worker')->show();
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
            ...($choosing ? [
                'substatusAfter' => ['required', Rule::in($worker->substatusChoices())],
                'statusAfter' => ['required', Rule::in(array_keys(Worker::STATUSES))],
            ] : []),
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

        Flux::modal('renewal-remove-worker')->close();
        Flux::toast(variant: 'success', text: ($draft ? "Took {$worker->name} out of renewal {$this->renewal->workorder_no}." : "{$worker->name} left out: not submitted to JIM.")
            .($choosing ? ' Now '.Worker::STATUSES[$this->statusAfter]['label']." · {$this->substatusAfter}." : ''));
        $this->reset('workerId', 'substatusAfter', 'statusAfter', 'actionReason');
        $this->renewal->refresh();
    }

    // ----- Special Pass -----

    /** A worker found to need a Special Pass, until they go to JIM: the reason and date of the application. */
    public function startSpecialPass(int $workerId): void
    {
        $worker = $this->renewal->workers()->findOrFail($workerId);
        abort_unless($worker->isBeforeJim() && ! $worker->hasOpenSpecialPass(), 400);

        $this->workerId = $worker->id;
        $this->reset('specialPassReason');
        $this->actionDate = today()->toDateString();
        $this->resetValidation();
        Flux::modal('renewal-special-pass')->show();
    }

    /** Sent to the CEO, like one made in the contractor's Special Pass tab; a pass they already have is linked instead. */
    public function applyForSpecialPass(): void
    {
        $worker = $this->renewal->workers()->findOrFail($this->workerId);
        abort_unless($worker->isBeforeJim() && ! $worker->hasOpenSpecialPass(), 400);

        if (PermitRenewal::withoutSpecialPass(collect([$worker]))->isNotEmpty()) {
            $this->validate([
                'specialPassReason' => ['required', 'string', 'max:200'],
                'actionDate' => $this->dateRules(null),
            ], [], ['specialPassReason' => 'reason', 'actionDate' => 'application date']);
        }

        $application = $this->renewal->applyForSpecialPass(collect([$worker]), $this->specialPassReason, Carbon::parse($this->actionDate), auth()->user());

        $this->reset('workerId');
        $this->done('renewal-special-pass', $application
            ? "Special Pass {$application->reference_no} for {$worker->name} sent to the CEO for approval."
            : "Linked {$worker->name} to their Special Pass.");
    }

    /**
     * Each worker's Special Pass, by renewal worker ID: the one pending or in force (linked, or found on the worker's
     * record), or else the one linked, whatever became of it.
     *
     * @return Collection<int, SpecialPass>
     */
    #[Computed]
    public function specialPasses(): Collection
    {
        $open = SpecialPass::openFor($this->renewal->workers->pluck('worker_id'));

        return $this->renewal->workers
            ->mapWithKeys(fn (PermitRenewalWorker $worker) => [$worker->id => $worker->hasOpenSpecialPass() ? $worker->specialPass : ($open->get($worker->worker_id) ?? $worker->specialPass)])
            ->filter();
    }

    /** Submitting to JIM: the workers chosen to go on hold for a Special Pass who have none pending or in force. */
    #[Computed]
    public function jimSpecialPassApplicants(): Collection
    {
        $waiting = $this->renewal->workers->where('stage', 'approved')->keyBy('id');
        $holds = collect($this->jimChoices)->only($waiting->keys()->all())->reject(fn (string $choice) => $choice === 'submit')->all();

        return $this->applyingForSpecialPass($waiting, $holds);
    }

    // ----- Approval chain -----

    public function startSend(): void
    {
        abort_if((bool) $this->renewal->sendProblem(), 400);
        Flux::modal('renewal-send')->show();
    }

    public function sendForApproval(): void
    {
        $this->renewal->sendForApproval(auth()->user());

        Flux::modal('renewal-send')->close();
        Flux::toast(variant: 'success', text: "Renewal {$this->renewal->workorder_no} sent for approval. Operation have been notified.");
        $this->renewal->refresh();
    }

    public function startStep(): void
    {
        abort_unless($this->renewal->canActOnStep(auth()->user()), 403);
        $this->reset('stepComment');
        $this->resetValidation();
        Flux::modal('renewal-step')->show();
    }

    public function completeStep(): void
    {
        abort_unless($this->renewal->canActOnStep(auth()->user()), 403);
        $this->validate(['stepComment' => ['nullable', 'string', 'max:500']], [], ['stepComment' => 'comment']);

        $done = PermitRenewal::APPROVAL_STEPS[$this->renewal->approval_step]['label'];
        $this->renewal->completeStep(auth()->user(), $this->stepComment);
        $next = PermitRenewal::APPROVAL_STEPS[$this->renewal->approval_step];

        Flux::modal('renewal-step')->close();
        Flux::toast(variant: 'success', text: $this->renewal->approval_step === 'ceo_approved'
            ? "{$done}. Sent to the CEO for approval."
            : "{$done}. Next: {$next['holder']}, who have been notified.");
        $this->reset('stepComment');
        $this->renewal->refresh();
    }

    public function startReturn(): void
    {
        abort_unless($this->renewal->canActOnStep(auth()->user()), 403);
        $this->reset('returnReason');
        $this->resetValidation();
        Flux::modal('renewal-return')->show();
    }

    public function returnToOperation(): void
    {
        abort_unless($this->renewal->canActOnStep(auth()->user()), 403);
        $this->validate(['returnReason' => ['required', 'string', 'max:500']], [
            'returnReason.required' => 'Give the reason, so Operation know what to put right.',
        ], ['returnReason' => 'reason']);

        $this->renewal->returnToOperation(auth()->user(), $this->returnReason);

        Flux::modal('renewal-return')->close();
        Flux::toast(variant: 'success', text: "Renewal {$this->renewal->workorder_no} returned to Operation as a draft.");
        $this->reset('returnReason');
        $this->renewal->refresh();
    }

    // ----- After the CEO's approval: each worker goes on alone -----

    /**
     * Open the form for the workers at $stage (PermitRenewal::pendingSteps()), every one of them ticked. Submitting to
     * JIM, each worker still to submit is sent, or kept on hold for its reason. JIM's result has a page of its own
     * (RecordJimResult).
     */
    public function startProgress(string $stage): void
    {
        $step = collect($this->renewal->pendingSteps())->firstWhere('stage', $stage);
        abort_unless(isset($step['modal']), 400);

        $this->reset('actionNote', 'toldVia', 'handoverType', 'progressIds', 'jimChoices', 'specialPassReason');
        $this->resetValidation();
        $this->progressStage = $stage;
        $this->actionDate = today()->toDateString();

        if ($stage === 'approved') {
            foreach ($step['held']->concat($step['workers']) as $worker) {
                $this->jimChoices[$worker->id] = $worker->hold_reason ?? 'submit';
            }
        } else {
            $this->progressIds = $step['workers']->pluck('id')->map(fn (int $id) => (string) $id)->all();
        }

        Flux::modal($step['modal'])->show();
    }

    /**
     * To JIM: the workers chosen go; each of the others stays on hold, for the reason chosen. One put on hold for a
     * Special Pass with none pending or in force gets an application, for the reason given (one for all of them).
     */
    public function submitToJim(): void
    {
        $waiting = $this->workersAt('approved')->keyBy('id');
        $choices = collect($this->jimChoices)->only($waiting->keys()->all());
        abort_unless($choices->count() === $waiting->count(), 400);
        $submitIds = $choices->filter(fn (string $choice) => $choice === 'submit')->keys()->all();
        $holds = $choices->reject(fn (string $choice) => $choice === 'submit')->all();
        $applying = $this->applyingForSpecialPass($waiting, $holds);

        $this->validate([
            'actionDate' => $this->dateRules($this->renewal->approvalRequest?->decided_at ?? $this->renewal->submitted_at),
            'actionNote' => ['nullable', 'string', 'max:100'],
            'jimChoices.*' => ['required', Rule::in(['submit', ...array_keys(PermitRenewal::HOLD_REASONS)])],
            ...($applying->isNotEmpty() ? ['specialPassReason' => ['required', 'string', 'max:200']] : []),
        ], [
            'specialPassReason.required' => 'Give the reason for the Special Pass.',
        ], ['actionDate' => $submitIds ? 'submission date' : 'date', 'actionNote' => 'comment', 'jimChoices.*' => 'choice', 'specialPassReason' => 'reason']);

        $this->renewal->submitToJim(auth()->user(), Carbon::parse($this->actionDate), $this->actionNote, $submitIds, $holds, $this->specialPassReason);

        $this->done('renewal-jim-submit', match (true) {
            $holds === [] => 'Submitted to JIM.',
            $submitIds === [] => count($holds).' '.str('worker')->plural(count($holds)).' on hold, to submit once Immigration let them.',
            default => count($submitIds).' submitted to JIM. '.count($holds).' on hold, to submit once Immigration let them.',
        });
    }

    public function recordTp(): void
    {
        $workers = $this->validateProgress('jim_received', 'date received');

        $this->renewal->recordTp(auth()->user(), Carbon::parse($this->actionDate), $workers->pluck('id')->all());
        $this->done('renewal-tp', 'CIDB temporary pass recorded for '.$this->workerCount($workers).'. Next: '.($this->renewal->isFromEclab()
            ? 'upload the ePass and the temporary pass to e-CLAB.'
            : 'tell the contractor the ePass and the passports are ready.'));
    }

    /** From e-CLAB: the ePass and the temporary pass are in the e-CLAB portal, which is the end for those workers. */
    public function uploadToEclab(): void
    {
        abort_unless($this->renewal->isFromEclab(), 400);
        $workers = $this->validateProgress('tp_received', 'upload date');

        $this->renewal->uploadToEclab(auth()->user(), Carbon::parse($this->actionDate), $workers->pluck('id')->all());
        $this->done('renewal-eclab-upload', 'ePass and temporary pass uploaded to e-CLAB for '.$this->workerCount($workers).'.'.$this->completedNote());
    }

    /** At the counter: the contractor is told the ePass is ready, and those workers' passports are ready to collect. */
    public function tellContractor(): void
    {
        abort_if($this->renewal->isFromEclab(), 400);
        $workers = $this->validateProgress('tp_received', 'date told', [
            'toldVia' => ['required', Rule::in(array_keys(PermitRenewal::TOLD_VIA))],
        ], ['toldVia' => 'how they were told']);

        $this->renewal->tellContractor(auth()->user(), Carbon::parse($this->actionDate), $this->toldVia, $workers->pluck('id')->all());
        $this->done('renewal-tell', 'Contractor told about '.$this->workerCount($workers).'. Next: hand the passports over when they come, or send them by reverse courier.');
    }

    public function handOver(): void
    {
        $workers = $this->validateProgress('contractor_told', 'handover date', [
            'handoverType' => ['required', Rule::in(array_keys(PermitRenewal::HANDOVER_TYPES))],
            'actionNote' => ['nullable', 'string', 'max:100'],
        ], ['handoverType' => 'handover type', 'actionNote' => 'tracking no.']);

        $this->renewal->handOver(auth()->user(), Carbon::parse($this->actionDate), $this->handoverType, $this->actionNote, $workers->pluck('id')->all());
        $this->done('renewal-handover', 'Passports handed back for '.$this->workerCount($workers).'.'.$this->completedNote());
    }

    /**
     * The workers ticked (at least one, every one at $stage) and the date, from the latest date any of them reached the
     * stage up to today.
     *
     * @param  array<string, list<mixed>>  $rules  the step's other fields
     * @param  array<string, string>  $attributes
     * @return Collection<int, PermitRenewalWorker>
     */
    private function validateProgress(string $stage, string $dateName, array $rules = [], array $attributes = []): Collection
    {
        $atStage = $this->workersAt($stage);
        $this->validate([
            'progressIds' => ['required', 'array', 'min:1'],
            'progressIds.*' => [Rule::in($atStage->pluck('id')->map(fn (int $id) => (string) $id)->all())],
        ], ['progressIds.required' => 'Tick at least one worker.', 'progressIds.min' => 'Tick at least one worker.', 'progressIds.*.in' => 'A worker ticked has moved on since. Close this and try again.']);

        $workers = $atStage->whereIn('id', array_map('intval', $this->progressIds))->values();
        $this->validate(['actionDate' => $this->dateRules($workers->map(fn (PermitRenewalWorker $worker) => $this->reachedOn($worker))->filter()->max())] + $rules,
            [], ['actionDate' => $dateName] + $attributes);

        return $workers;
    }

    /** @return Collection<int, PermitRenewalWorker> the renewal's workers at $stage: some, or else a 400 */
    private function workersAt(string $stage): Collection
    {
        abort_unless($this->renewal->isAfterApproval(), 400);
        $workers = $this->renewal->workers()->where('stage', $stage)->get();
        abort_if($workers->isEmpty(), 400);

        return $workers;
    }

    /** When the worker reached the stage they are at: no step can be recorded before it. */
    private function reachedOn(PermitRenewalWorker $worker): ?CarbonInterface
    {
        $approvedOn = $this->renewal->approvalRequest?->decided_at;

        return match ($worker->stage) {
            'submitted' => $worker->jim_submitted_at,
            'jim_received' => $worker->jim_received_at,
            'tp_received' => $worker->tp_received_at ?? $worker->jim_received_at ?? $approvedOn,
            'contractor_told' => $worker->contractor_told_at,
            default => $approvedOn,
        };
    }

    private function workerCount(Collection $workers): string
    {
        return $workers->count() === 1 ? $workers->first()->name : $workers->count().' workers';
    }

    private function completedNote(): string
    {
        return $this->renewal->refresh()->status === 'completed' ? " Renewal {$this->renewal->workorder_no} is complete." : '';
    }

    public function startClose(): void
    {
        abort_unless($this->renewal->canClose(), 400);
        $this->reset('actionReason');
        $this->resetValidation();
        $this->actionDate = today()->toDateString();
        Flux::modal('renewal-close')->show();
    }

    public function closeRenewal(): void
    {
        abort_unless($this->renewal->canClose(), 400);
        $this->validate([
            'actionReason' => ['required', 'string', 'max:255'],
            'actionDate' => $this->dateRules($this->renewal->submitted_at),
        ], [], ['actionReason' => 'reason', 'actionDate' => 'closing date']);

        $this->renewal->close(auth()->user(), $this->actionReason, Carbon::parse($this->actionDate));
        $this->done('renewal-close', "Renewal {$this->renewal->workorder_no} closed. Its workers can be in another renewal.");
    }

    /**
     * The workers to be put on hold for a Special Pass now who have none pending or in force: one is applied for.
     *
     * @param  Collection<int, PermitRenewalWorker>  $waiting  by renewal worker ID
     * @param  array<int, string>  $holds  renewal worker ID => PermitRenewal::HOLD_REASONS key
     * @return Collection<int, PermitRenewalWorker>
     */
    private function applyingForSpecialPass(Collection $waiting, array $holds): Collection
    {
        return PermitRenewal::withoutSpecialPass(PermitRenewal::newlyHeldForSpecialPass($waiting->only(array_keys($holds)), $holds));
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
        $this->reset('actionDate', 'actionNote', 'actionReason', 'toldVia', 'handoverType', 'progressStage', 'progressIds', 'jimChoices', 'specialPassReason');
        $this->renewal->refresh();
    }

    public function render()
    {
        $this->renewal->load('contractor', 'workers.labourWorker', 'workers.specialPass.application', 'approvalSteps', 'logs', 'approvalRequest.requester', 'approvalRequest.decider', 'doneMarks');

        return view('livewire.renewals.show', [
            'editing' => $this->workerId ? $this->renewal->workers->firstWhere('id', $this->workerId) : null,
        ]);
    }
}
