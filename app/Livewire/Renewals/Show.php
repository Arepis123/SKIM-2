<?php

namespace App\Livewire\Renewals;

use App\Livewire\Concerns\KeepsRenewalLog;
use App\Models\PermitRenewal;
use App\Models\PermitRenewalLog;
use App\Models\PermitRenewalWorker;
use Flux\Flux;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * PLKS renewal details: the workers, the required documents and payment, the status (approval chain, then JIM, the CIDB
 * temporary pass, and the upload to e-CLAB or the handover at the counter), the tracking log and the application's details. While it is a
 * draft, staff tick off documents, key in the payment, change the workorder type, change a worker's new passport or permit
 * date, or take a worker out, then send it for approval. In approval, the staff member whose step is waiting does it here, or returns it to
 * Operation; the CEO's step is in Notifications. Once approved, staff record each stage here (PermitRenewal::NEXT_ACTIONS).
 * Until it goes to JIM, they can close it.
 */
#[Layout('layouts.app')]
#[Title('PLKS renewal')]
class Show extends Component
{
    use KeepsRenewalLog;

    public const TABS = ['workers', 'documents', 'status', 'log', 'details'];

    public PermitRenewal $renewal;

    #[Url(except: 'workers')]
    public string $tab = 'workers';

    /** A PermitRenewal::WORKORDER_TYPES key. */
    public string $workorderType = 'plks';

    /** @var array<string, string> REQUIRED_DOCUMENTS key => date received ('' = not yet) */
    public array $received = [];

    public string $receiptNo = '';

    /** @var list<string> FEES keys the official receipt covers */
    public array $fees = [];

    /** The renewal worker being changed or taken out. */
    public ?int $workerId = null;

    public string $newPassportNo = '';

    public string $newPassportExpiry = '';

    /** The last permit date, as in the passport (when SKIM had none, or it was wrong). */
    public string $lastPermitDate = '';

    public string $newPermitDate = '';

    public string $stepComment = '';

    public string $returnReason = '';

    /**
     * The date of the stage being recorded: submitted to JIM, received from JIM, CIDB temporary pass, uploaded to e-CLAB,
     * contractor told, handed over or closed.
     */
    public string $actionDate = '';

    /** The JIM submission note (e.g. a batch code), JIM's ref. no., or the courier tracking no. */
    public string $actionNote = '';

    /** Why the application is closed. */
    public string $actionReason = '';

    /** @var array<int, string> per renewal worker ID: "renewed" or "not_renewed" */
    public array $outcomes = [];

    /** @var array<int, string> per renewal worker ID: the new permit's expiry */
    public array $permitExpiry = [];

    /** @var array<int, string> per renewal worker ID: why the permit was not renewed */
    public array $outcomeNotes = [];

    /** A PermitRenewal::TOLD_VIA key. */
    public string $toldVia = 'email';

    /** A PermitRenewal::HANDOVER_TYPES key. */
    public string $handoverType = 'counter';

    public function mount(PermitRenewal $renewal): void
    {
        $this->renewal = $renewal;

        if (! in_array($this->tab, self::TABS, true)) {
            $this->tab = 'workers';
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
        $this->newPassportExpiry = (string) $worker->new_passport_expires_at?->toDateString();
        $this->lastPermitDate = (string) $worker->permit_expires_at?->toDateString();
        $this->newPermitDate = $worker->new_permit_expires_at->toDateString();
        $this->resetValidation();
        Flux::modal('renewal-edit-worker')->show();
    }

    public function saveWorker(): void
    {
        abort_unless($this->renewal->isDraft(), 400);
        $worker = $this->renewal->workers()->findOrFail($this->workerId);

        $this->validate([
            'newPassportNo' => ['nullable', 'string', 'max:20', Rule::notIn([$worker->passport_no])],
            'newPassportExpiry' => ['nullable', 'required_with:newPassportNo', 'date', 'after:today'],
            'lastPermitDate' => ['required', 'date'],
            'newPermitDate' => ['required', 'date', 'after:lastPermitDate'],
        ], [
            'newPassportNo.not_in' => 'That is the passport already on record.',
            'newPassportExpiry.required_with' => 'Pick the new passport\'s expiry date.',
            'lastPermitDate.required' => 'Key in the last permit date from the passport.',
            'newPermitDate.after' => 'The new permit date must be after the last one.',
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

    public function confirmRemove(int $workerId): void
    {
        abort_unless($this->renewal->isDraft(), 400);
        $this->workerId = $this->renewal->workers()->findOrFail($workerId)->id;
        Flux::modal('renewal-remove-worker')->show();
    }

    public function removeWorker(): void
    {
        $worker = $this->renewal->workers()->findOrFail($this->workerId);
        $this->renewal->removeWorker($worker, auth()->user());

        Flux::modal('renewal-remove-worker')->close();
        Flux::toast(variant: 'success', text: "Took {$worker->name} out of renewal {$this->renewal->workorder_no}.");
        $this->reset('workerId');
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
            ? "{$done}. Sent to Management for the CEO's approval."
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

    // ----- After the CEO's approval -----

    /** Open the form for the stage the renewal is at (PermitRenewal::nextAction()), filled in with what is known. */
    public function startProgress(): void
    {
        $next = $this->renewal->nextAction();
        abort_unless((bool) $next, 400);

        $this->reset('actionNote', 'outcomes', 'permitExpiry', 'outcomeNotes', 'toldVia', 'handoverType');
        $this->resetValidation();
        $this->actionDate = today()->toDateString();
        if ($this->renewal->status === 'submitted') {
            foreach ($this->renewal->workers as $worker) {
                $this->outcomes[$worker->id] = 'renewed';
                $this->permitExpiry[$worker->id] = $worker->new_permit_expires_at->toDateString();
                $this->outcomeNotes[$worker->id] = '';
            }
        }

        Flux::modal($next['modal'])->show();
    }

    public function submitToJim(): void
    {
        abort_unless($this->renewal->status === 'approved', 400);
        $this->validate([
            'actionDate' => $this->dateRules($this->renewal->approvalRequest?->decided_at ?? $this->renewal->submitted_at),
            'actionNote' => ['nullable', 'string', 'max:100'],
        ], [], ['actionDate' => 'submission date', 'actionNote' => 'comment']);

        $this->renewal->submitToJim(auth()->user(), Carbon::parse($this->actionDate), $this->actionNote);
        $this->done('renewal-jim-submit', "Renewal {$this->renewal->workorder_no} submitted to JIM.");
    }

    public function recordJimResult(): void
    {
        abort_unless($this->renewal->status === 'submitted', 400);
        $ids = $this->renewal->workers->modelKeys();
        $rules = [
            'actionDate' => $this->dateRules($this->renewal->jim_submitted_at),
            'actionNote' => ['nullable', 'string', 'max:100'],
            'outcomes' => ['required', 'array', 'required_array_keys:'.implode(',', $ids)],
            'outcomes.*' => ['required', Rule::in(array_keys(PermitRenewalWorker::OUTCOMES))],
        ];
        foreach ($this->renewal->workers as $worker) {
            $renewed = ($this->outcomes[$worker->id] ?? null) === 'renewed';
            $rules["permitExpiry.{$worker->id}"] = $renewed ? ['required', 'date', 'after:'.($worker->permit_expires_at ?? $this->renewal->submitted_at)->toDateString()] : ['nullable'];
            $rules["outcomeNotes.{$worker->id}"] = $renewed ? ['nullable'] : ['required', 'string', 'max:255'];
        }
        $this->validate($rules, [
            'permitExpiry.*.after' => 'The new permit date must be after the last one.',
            'outcomeNotes.*.required' => 'Give the reason JIM did not renew it.',
        ], ['actionDate' => 'date received', 'actionNote' => 'ref. no.', 'permitExpiry.*' => 'new permit date', 'outcomeNotes.*' => 'reason']);

        $results = collect($ids)->mapWithKeys(fn (int $id) => [$id => [
            'renewed' => $this->outcomes[$id] === 'renewed',
            'expires_at' => $this->outcomes[$id] === 'renewed' ? $this->permitExpiry[$id] : null,
            'note' => $this->outcomeNotes[$id] ?? null,
        ]])->all();
        $this->renewal->recordJimResult(auth()->user(), Carbon::parse($this->actionDate), $this->actionNote, $results);

        $renewed = $this->renewal->fresh()->renewed_count;
        $this->done('renewal-jim-result', "JIM result recorded: {$renewed} of ".count($ids).' '.str('permit')->plural(count($ids)).' renewed. Next: record the CIDB temporary pass.');
    }

    public function recordTp(): void
    {
        abort_unless($this->renewal->status === 'jim_received', 400);
        $this->validate(['actionDate' => $this->dateRules($this->renewal->jim_received_at)], [], ['actionDate' => 'date received']);

        $this->renewal->recordTp(auth()->user(), Carbon::parse($this->actionDate));
        $this->done('renewal-tp', 'CIDB temporary pass recorded. Next: '.($this->renewal->isFromEclab()
            ? 'upload the ePass and the temporary pass to e-CLAB.'
            : 'tell the contractor the ePass and the passports are ready.'));
    }

    /** From e-CLAB: the ePass and the temporary pass are in the e-CLAB portal, which completes the renewal. */
    public function uploadToEclab(): void
    {
        abort_unless($this->renewal->status === 'tp_received' && $this->renewal->isFromEclab(), 400);
        $this->validate(['actionDate' => $this->dateRules($this->renewal->tp_received_at)], [], ['actionDate' => 'upload date']);

        $this->renewal->uploadToEclab(auth()->user(), Carbon::parse($this->actionDate));
        $this->done('renewal-eclab-upload', "ePass and temporary pass uploaded to e-CLAB. Renewal {$this->renewal->workorder_no} is complete.");
    }

    /** At the counter: the contractor is told the ePass is ready, and the passports are ready to collect. */
    public function tellContractor(): void
    {
        abort_unless($this->renewal->status === 'tp_received' && ! $this->renewal->isFromEclab(), 400);
        $this->validate([
            'actionDate' => $this->dateRules($this->renewal->tp_received_at),
            'toldVia' => ['required', Rule::in(array_keys(PermitRenewal::TOLD_VIA))],
        ], [], ['actionDate' => 'date told', 'toldVia' => 'how they were told']);

        $this->renewal->tellContractor(auth()->user(), Carbon::parse($this->actionDate), $this->toldVia);
        $this->done('renewal-tell', 'Contractor told. Next: hand the passports over when they come, or send them by reverse courier.');
    }

    public function handOver(): void
    {
        abort_unless($this->renewal->status === 'contractor_told', 400);
        $this->validate([
            'actionDate' => $this->dateRules($this->renewal->contractor_told_at),
            'handoverType' => ['required', Rule::in(array_keys(PermitRenewal::HANDOVER_TYPES))],
            'actionNote' => ['nullable', 'string', 'max:100'],
        ], [], ['actionDate' => 'handover date', 'handoverType' => 'handover type', 'actionNote' => 'tracking no.']);

        $this->renewal->handOver(auth()->user(), Carbon::parse($this->actionDate), $this->handoverType, $this->actionNote);
        $this->done('renewal-handover', "Passports handed back. Renewal {$this->renewal->workorder_no} is complete.");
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

    /** @return list<string> a date from $after up to today */
    private function dateRules(?\DateTimeInterface $after): array
    {
        return ['required', 'date', 'before_or_equal:today', ...($after ? ['after_or_equal:'.$after->format('Y-m-d')] : [])];
    }

    private function done(string $modal, string $toast): void
    {
        Flux::modal($modal)->close();
        Flux::toast(variant: 'success', text: $toast);
        $this->reset('actionDate', 'actionNote', 'actionReason', 'outcomes', 'permitExpiry', 'outcomeNotes', 'toldVia', 'handoverType');
        $this->renewal->refresh();
    }

    public function render()
    {
        $this->renewal->load('contractor', 'workers.labourWorker', 'approvalSteps', 'logs', 'approvalRequest.requester', 'approvalRequest.decider');

        return view('livewire.renewals.show', [
            'editing' => $this->workerId ? $this->renewal->workers->firstWhere('id', $this->workerId) : null,
        ]);
    }
}
