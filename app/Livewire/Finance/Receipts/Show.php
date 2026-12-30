<?php

namespace App\Livewire\Finance\Receipts;

use App\Livewire\Concerns\ViewOnlyInModule;
use App\Models\Receipt;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Receipt details: who paid, the fees it covers by whom each is paid to, how it was paid, and the PLKS renewals and VDR
 * batches it was used on. Staff print or correct it (Form) here, and the Finance Manager cancels it. A cancelled one keeps
 * its number, and can only be looked at and printed, marked cancelled. ?action=cancel opens that straight away (from the
 * list's row menu).
 */
#[Layout('layouts.app')]
#[Title('Receipt Details')]
class Show extends Component implements ViewOnlyInModule
{
    public Receipt $receipt;

    public string $cancelReason = '';

    public function viewOnlyModule(): string
    {
        return 'finance';
    }

    public function viewOnlyActions(): array
    {
        return [];
    }

    public function viewOnlyProperties(): array
    {
        return [];
    }

    public function mount(Receipt $receipt): void
    {
        $this->receipt = $receipt;

        if (session()->has('toast')) {
            Flux::toast(variant: 'success', text: session('toast'));
        }

        if (request()->query('action') === 'cancel' && ! $receipt->isCancelled() && auth()->user()->canCancelReceipts()) {
            $this->startCancel();
        }
    }

    public function startCancel(): void
    {
        abort_unless(auth()->user()->canCancelReceipts(), 403);

        $this->reset('cancelReason');
        $this->resetValidation();
        Flux::modal('receipt-cancel')->show();
    }

    public function cancel(): void
    {
        abort_unless(auth()->user()->canCancelReceipts(), 403);

        $this->validate(['cancelReason' => ['required', 'string', 'max:255']], [], ['cancelReason' => 'reason']);

        $cancelled = $this->receipt->cancel(trim($this->cancelReason), auth()->user());
        $this->receipt->refresh();

        Flux::modal('receipt-cancel')->close();
        Flux::toast(
            variant: $cancelled ? 'success' : 'warning',
            text: $cancelled ? "Receipt {$this->receipt->receipt_no} cancelled." : "{$this->receipt->cancelled_by} already cancelled this receipt.",
        );
    }

    public function render(): View
    {
        return view('livewire.finance.receipts.show', ['usedOn' => $this->receipt->usedOn(auth()->user())]);
    }
}
