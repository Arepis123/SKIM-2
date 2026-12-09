<?php

namespace App\Livewire\LocalTransfers;

use App\Models\LocalTransfer;
use App\Support\OutsourceContract;
use Flux\Flux;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Transfer details: the two contractors, the workers and what has happened, as tabs. Staff do the handover
 * of an approved transfer, or cancel one that is still open, from here. For outsourced workers going to a
 * contractor they first generate CLAB's contract (usually a year) for the receiving contractor. ?action=handover, ?action=contract or
 * ?action=cancel opens that step straight away (from the list's row menu).
 */
#[Layout('layouts.app')]
#[Title('Transfer details')]
class Show extends Component
{
    public const TABS = ['contractors', 'workers', 'activity'];

    public LocalTransfer $transfer;

    #[Url(except: 'contractors')]
    public string $tab = 'contractors';

    public string $handoverDate = '';

    /** Planned contract start (outsource): the handover date then sets the final dates. */
    public string $contractStart = '';

    /** How long the contract runs, in months (usually 12). */
    public string $contractMonths = '';

    public string $cancelReason = '';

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
            'handoverDate.after_or_equal' => 'The handover date cannot be before Management approved it ('.$transfer->earliestHandoverDate()->format('d M Y').').',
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
            'contractStart.after_or_equal' => 'The contract cannot start before Management approved the transfer ('.$transfer->earliestHandoverDate()->format('d M Y').').',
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

    public function render()
    {
        $this->transfer->loadMissing('fromContractor', 'toContractor', 'workers.contractor', 'approvalRequest.requester', 'approvalRequest.decider');

        return view('livewire.local-transfers.show');
    }
}
