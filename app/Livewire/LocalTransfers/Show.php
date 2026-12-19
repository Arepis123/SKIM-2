<?php

namespace App\Livewire\LocalTransfers;

use App\Livewire\Concerns\MarksDone;
use App\Livewire\Concerns\TagsTheRecord;
use App\Livewire\Concerns\ViewOnlyInModule;
use App\Models\LocalTransfer;
use App\Support\OutsourceContract;
use Flux\Flux;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Transfer details: the two contractors, the workers, the approval steps and what has happened, as tabs. HOU Operation verify or reject
 * a requested transfer here (the CEO then decides it in Notifications). Staff do the handover of an approved
 * transfer, or cancel one that is still open, from here. For outsourced workers going to a
 * contractor they first generate CLAB's contract (usually a year) for the receiving contractor. ?action=handover, ?action=contract or
 * ?action=cancel opens that step straight away (from the list's row menu).
 */
#[Layout('layouts.app')]
#[Title('Transfer details')]
class Show extends Component implements ViewOnlyInModule
{
    use MarksDone;
    use TagsTheRecord;

    public const TABS = ['contractors', 'workers', 'approval', 'activity'];

    public LocalTransfer $transfer;

    #[Url(except: 'contractors')]
    public string $tab = 'contractors';

    public string $handoverDate = '';

    /** Planned contract start (outsource): the handover date then sets the final dates. */
    public string $contractStart = '';

    /** How long the contract runs, in months (usually 12). */
    public string $contractMonths = '';

    public string $cancelReason = '';

    /** HOU Operation's comment when verifying (optional). */
    public string $stepComment = '';

    /** Why HOU Operation reject it. */
    public string $rejectReason = '';

    public function viewOnlyModule(): string
    {
        return 'local-transfer';
    }

    public function viewOnlyActions(): array
    {
        return [];
    }

    public function viewOnlyProperties(): array
    {
        return ['tab', 'tags'];
    }

    public function mount(LocalTransfer $transfer): void
    {
        $this->transfer = $transfer;

        if (! in_array($this->tab, self::TABS, true)) {
            $this->tab = 'contractors';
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
            'handoverDate.after_or_equal' => 'The handover date cannot be before the CEO approved it ('.$transfer->earliestHandoverDate()->format('d M Y').').',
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
            'contractStart.after_or_equal' => 'The contract cannot start before the CEO approved the transfer ('.$transfer->earliestHandoverDate()->format('d M Y').').',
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
        $this->closeAction('contract', "Contract {$transfer->contract_no} generated. Print it for both parties to sign before the handover.");
    }

    // ----- HOU Operation's step -----

    public function startVerify(): void
    {
        abort_unless($this->transfer->canActOnStep(auth()->user()), 403);
        $this->reset('stepComment');
        $this->resetValidation();
        Flux::modal('transfer-verify')->show();
    }

    public function verify(): void
    {
        abort_unless($this->transfer->canActOnStep(auth()->user()), 403);
        $this->validate(['stepComment' => ['nullable', 'string', 'max:500']], [], ['stepComment' => 'comment']);

        $this->transfer->verify(auth()->user(), $this->stepComment);
        Flux::modal('transfer-verify')->close();
        Flux::toast(variant: 'success', text: "Transfer {$this->transfer->reference_no} verified. Sent to the CEO for approval.");
        $this->reset('stepComment');
        $this->transfer->refresh();
    }

    public function startReject(): void
    {
        abort_unless($this->transfer->canActOnStep(auth()->user()), 403);
        $this->reset('rejectReason');
        $this->resetValidation();
        Flux::modal('transfer-reject')->show();
    }

    public function reject(): void
    {
        abort_unless($this->transfer->canActOnStep(auth()->user()), 403);
        $this->validate(['rejectReason' => ['required', 'string', 'max:500']], [
            'rejectReason.required' => 'Give the reason, so whoever requested it knows why.',
        ], ['rejectReason' => 'reason']);

        $this->transfer->rejectAtStep(auth()->user(), $this->rejectReason);
        Flux::modal('transfer-reject')->close();
        Flux::toast(variant: 'success', text: "Transfer {$this->transfer->reference_no} rejected. The workers stay where they are.");
        $this->reset('rejectReason');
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

        $this->transfer->cancel(trim($this->cancelReason), auth()->user()->name);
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

    public function render()
    {
        $this->transfer->loadMissing('requestedBy', 'fromContractor', 'toContractor', 'workers.contractor', 'approvalRequest.requester', 'approvalRequest.decider', 'doneMarks');

        return view('livewire.local-transfers.show');
    }
}
