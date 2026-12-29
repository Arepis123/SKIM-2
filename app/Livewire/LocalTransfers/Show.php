<?php

namespace App\Livewire\LocalTransfers;

use App\Livewire\Concerns\KeepsLocalTransferDocuments;
use App\Livewire\Concerns\KeepsLocalTransferLog;
use App\Livewire\Concerns\ListsLocalTransferWorkers;
use App\Livewire\Concerns\MarksDone;
use App\Livewire\Concerns\TagsTheRecord;
use App\Livewire\Concerns\ViewOnlyInModule;
use App\Models\ApprovalRequest;
use App\Models\LocalTransfer;
use App\Support\OutsourceContract;
use Flux\Flux;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Transfer details: the two contractors, the workers, the approval steps, the documents and the tracking log (as on VDR: what
 * has happened, and the staff's notes), as tabs. It is approved in Notifications, step by step; meanwhile whoever sent
 * it can take it back to a draft here, to change it (Create, on local-transfers.edit) and send it again, as they do with
 * one returned for correction. Staff do the handover of an approved transfer, or cancel one that is still open, from
 * here. For outsourced workers going to a contractor they first generate CLAB's contract (usually a year) for the
 * receiving contractor. ?action=handover, ?action=contract or ?action=cancel opens that step straight away (from the
 * list's row menu).
 */
#[Layout('layouts.app')]
#[Title('Transfer Details')]
class Show extends Component implements ViewOnlyInModule
{
    use KeepsLocalTransferDocuments;
    use KeepsLocalTransferLog;
    use ListsLocalTransferWorkers;
    use MarksDone;
    use TagsTheRecord;

    public const TABS = ['contractors', 'workers', 'approval', 'documents', 'log'];

    public LocalTransfer $transfer;

    #[Url(except: 'contractors')]
    public string $tab = 'contractors';

    public string $handoverDate = '';

    /** Planned contract start (outsource): the handover date then sets the final dates. */
    public string $contractStart = '';

    /** How long the contract runs, in months (usually 12). */
    public string $contractMonths = '';

    public string $cancelReason = '';

    public function viewOnlyModule(): string
    {
        return 'local-transfer';
    }

    public function viewOnlyActions(): array
    {
        return ['downloadDocument', 'sortWorkers', 'exportWorkers'];
    }

    public function viewOnlyProperties(): array
    {
        return ['tab', 'tags', 'workerSearch'];
    }

    public function mount(LocalTransfer $transfer): void
    {
        $this->transfer = $transfer;

        if ($this->tab === 'activity') {
            // What the Activity tab showed is in the tracking log now
            $this->tab = 'log';
        } elseif (! in_array($this->tab, self::TABS, true)) {
            $this->tab = 'contractors';
        }

        if (session()->has('toast')) {
            Flux::toast(variant: 'success', text: session('toast'));
        }

        $action = request()->query('action');
        if ($action === 'handover' && $transfer->canHandOver()) {
            $this->startHandover();
        } elseif ($action === 'contract' && $transfer->canGenerateContract()) {
            $this->startContract();
        } elseif ($action === 'cancel' && $transfer->canCancel()) {
            $this->startCancel();
        }
    }

    public function startHandover(): void
    {
        // Outsource: the planned contract start, if it has come.
        $planned = $this->transfer->contract_starts_at;
        $this->handoverDate = ($planned && $planned->lte(today()) ? $planned : today())->toDateString();
        $this->resetValidation();
        Flux::modal('transfer-handover')->show();
    }

    public function handOver(): void
    {
        $transfer = $this->transfer;
        abort_unless($transfer->canHandOver(), 400);

        $this->validate([
            'handoverDate' => ['required', 'date', 'before_or_equal:today', 'after_or_equal:'.$transfer->earliestHandoverDate()->toDateString()],
        ], [
            'handoverDate.before_or_equal' => 'The handover date cannot be in the future.',
            'handoverDate.after_or_equal' => 'The handover date cannot be before it was approved ('.$transfer->earliestHandoverDate()->format('d M Y').').',
        ], ['handoverDate' => 'handover date']);

        if ($problem = $transfer->handoverProblem(Carbon::parse($this->handoverDate))) {
            $this->addError('handoverDate', $problem);

            return;
        }

        $transfer->handOver(Carbon::parse($this->handoverDate), auth()->user()->name);
        $this->closeAction('handover', "Transfer {$transfer->reference_no} handed over: {$transfer->workersLabel()} moved."
            .($transfer->needsContract() ? ' They are due back with CLAB by '.$transfer->contract_ends_at->format('d M Y').'.' : ''));
    }

    public function startContract(): void
    {
        $this->contractStart = ($this->transfer->contract_starts_at ?? today())->toDateString();
        $this->contractMonths = (string) $this->transfer->contractMonths();
        $this->resetValidation();
        Flux::modal('transfer-contract')->show();
    }

    public function generateContract(): void
    {
        $transfer = $this->transfer;
        abort_unless($transfer->canGenerateContract(), 400);

        $this->validate([
            'contractStart' => ['required', 'date', 'after_or_equal:'.$transfer->earliestHandoverDate()->toDateString(), 'before_or_equal:'.today()->addDays(90)->toDateString()],
        ], [
            'contractStart.after_or_equal' => 'The contract cannot start before the transfer was approved ('.$transfer->earliestHandoverDate()->format('d M Y').').',
            'contractStart.before_or_equal' => 'The contract must start within 90 days.',
        ], ['contractStart' => 'contract start date', 'contractMonths' => 'contract length']);

        $this->validate(['contractMonths' => ['required', 'integer', 'min:1', 'max:'.OutsourceContract::MAX_MONTHS]], [
            'contractMonths.max' => 'A contract runs '.OutsourceContract::MAX_MONTHS.' months at most.',
        ], ['contractMonths' => 'contract length']);

        if ($problem = $transfer->contractProblem(Carbon::parse($this->contractStart), (int) $this->contractMonths)) {
            $this->addError('contractMonths', $problem);

            return;
        }

        $transfer->generateContract(Carbon::parse($this->contractStart), auth()->user()->name, (int) $this->contractMonths);
        $this->closeAction('contract', 'Contract generated. Print it for both parties to sign before the handover.');
    }

    // ----- Taking it back -----

    public function startTakeBack(): void
    {
        abort_unless((bool) $this->transfer->approvalRequest?->canBeTakenBackBy(auth()->user()), 403);
        Flux::modal('transfer-take-back')->show();
    }

    /** Whoever sent it (or a Super Admin) takes it back before it is decided: a draft, to change and send again. */
    public function takeBack(): void
    {
        $request = $this->transfer->approvalRequest;
        abort_unless($request !== null, 403);
        $problem = $request->takeBack(auth()->user());

        Flux::modal('transfer-take-back')->close();
        $problem === null
            ? Flux::toast(variant: 'success', text: "Transfer {$this->transfer->reference_no} taken back. It is a draft now: edit it, then send it for approval again.")
            : Flux::toast(variant: 'warning', text: $problem);
        $this->transfer->refresh();
    }

    public function startCancel(): void
    {
        $this->reset('cancelReason');
        $this->resetValidation();
        Flux::modal('transfer-cancel')->show();
    }

    public function cancel(): void
    {
        abort_unless($this->transfer->canCancel(), 400);
        $this->validate(['cancelReason' => ['required', 'string', 'max:255']], [], ['cancelReason' => 'reason']);

        if (! $this->transfer->cancel(trim($this->cancelReason), auth()->user()->name)) {
            Flux::modal('transfer-cancel')->close();
            Flux::toast(variant: 'warning', text: "Transfer {$this->transfer->reference_no} can't be cancelled any more: it is ".mb_strtolower($this->transfer->stageLabel()).'.');

            return;
        }

        $this->closeAction('cancel', "Transfer {$this->transfer->reference_no} cancelled.");
    }

    private function closeAction(string $action, string $message): void
    {
        Flux::modal('transfer-'.$action)->close();
        Flux::toast(variant: 'success', text: $message);
        $this->reset('cancelReason', 'handoverDate', 'contractStart', 'contractMonths');
        $this->transfer->refresh();
    }

    protected function taggedRecord(): LocalTransfer
    {
        return $this->transfer;
    }

    protected function doneRecord(): LocalTransfer
    {
        return $this->transfer;
    }

    protected function logOwner(): LocalTransfer
    {
        return $this->transfer;
    }

    protected function documentOwner(): LocalTransfer
    {
        return $this->transfer;
    }

    public function render()
    {
        $this->transfer->loadMissing(['requestedBy', 'fromContractor', 'toContractor', 'workers.contractor', 'workers.contracts', 'workers.currentEmployment', 'doneMarks', 'approvalRequests.requester',
            ...array_map(fn (string $relation) => "approvalRequests.{$relation}", ApprovalRequest::WITH_APPROVERS)]);
        $this->transfer->setRelation('approvalRequest', $this->transfer->approvalRequests->last());
        // Read again each time: a note or document may have just been added
        $this->transfer->load('logs', 'documents');

        return view('livewire.local-transfers.show');
    }
}
