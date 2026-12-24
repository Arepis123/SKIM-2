<?php

namespace App\Livewire\Finance\PaymentAdvices;

use App\Livewire\Concerns\ViewOnlyInModule;
use App\Models\PaymentAdvice;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Payment advice details: whom it is to, the fees to pay by whom each is paid to, and the receipt it was paid with.
 * While it waits for payment, staff issue its receipt (Receipts\Form, filled in from it), correct it (Form) or withdraw
 * it here. ?action=withdraw opens that straight away (from the list's row menu).
 */
#[Layout('layouts.app')]
#[Title('Payment Advice Details')]
class Show extends Component implements ViewOnlyInModule
{
    public PaymentAdvice $advice;

    public string $withdrawReason = '';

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

    public function mount(PaymentAdvice $advice): void
    {
        $this->advice = $advice;

        if (session()->has('toast')) {
            Flux::toast(variant: 'success', text: session('toast'));
        }

        if (request()->query('action') === 'withdraw' && $advice->isWaiting() && auth()->user()->canEdit('finance')) {
            $this->startWithdraw();
        }
    }

    public function startWithdraw(): void
    {
        $this->reset('withdrawReason');
        $this->resetValidation();
        Flux::modal('advice-withdraw')->show();
    }

    public function withdraw(): void
    {
        $this->validate(['withdrawReason' => ['required', 'string', 'max:255']], [], ['withdrawReason' => 'reason']);

        $withdrawn = $this->advice->withdraw(trim($this->withdrawReason), auth()->user());
        $this->advice->refresh();

        Flux::modal('advice-withdraw')->close();
        Flux::toast(
            variant: $withdrawn ? 'success' : 'warning',
            text: "Payment advice {$this->advice->advice_no} ".($withdrawn ? 'withdrawn.' : 'is already '.mb_strtolower($this->advice->statusLabel()).'.'),
        );
    }

    public function render(): View
    {
        return view('livewire.finance.payment-advices.show');
    }
}
