<?php

namespace App\Livewire\Finance\PaymentAdvices;

use App\Livewire\Concerns\KeysInFees;
use App\Models\Contractor;
use App\Models\PaymentAdvice;
use App\Support\PhoneNumber;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Finance > New payment advice (/finance/payment-advices/create), or correcting one still waiting for payment
 * (/finance/payment-advices/{advice}/edit): what it is for, whom it is to, and the fees to pay (KeysInFees). It is always
 * to a contractor, in its own name unless another is keyed in (Finance, 30 Dec 2026). ?contractor= starts with that
 * contractor.
 */
#[Layout('layouts.app')]
class Form extends Component
{
    use KeysInFees;

    /** The advice being corrected, or null for a new one. */
    #[Locked]
    public ?int $editingId = null;

    public ?string $issuedOn = null;

    public string $issuedTo = '';

    public string $attention = '';

    public ?string $phone = '';

    public string $address = '';

    public string $remarks = '';

    public function mount(?PaymentAdvice $advice = null): void
    {
        if (! $advice?->exists) {
            $this->issuedOn = today()->toDateString();

            if ($contractor = Contractor::find((int) request()->query('contractor'))) {
                $this->contractorId = (string) $contractor->id;
                $this->updatedContractorId();
            }

            return;
        }

        abort_unless($advice->isWaiting(), 403, 'Only a payment advice still waiting for payment can be changed.');

        $this->fill([
            'editingId' => $advice->id,
            'issuedOn' => $advice->issued_on->toDateString(),
            'issuedTo' => $advice->issued_to,
            'attention' => (string) $advice->attention,
            'phone' => (string) $advice->phone,
            'address' => (string) $advice->address,
            'remarks' => (string) $advice->remarks,
        ]);
        $this->fillFees($advice);
    }

    #[Computed]
    public function editing(): ?PaymentAdvice
    {
        return $this->editingId ? PaymentAdvice::find($this->editingId) : null;
    }

    /** The contractor's name, address and person in charge go on the advice, to change if it should read otherwise. */
    public function updatedContractorId(): void
    {
        if ($contractor = $this->contractorId ? Contractor::includingClab()->find((int) $this->contractorId) : null) {
            $phone = PhoneNumber::international($contractor->phone);

            $this->issuedTo = $contractor->name;
            $this->address = implode("\n", $contractor->hqAddressLines());
            $this->attention = (string) $contractor->pic_name;
            $this->phone = preg_match(PhoneNumber::INTERNATIONAL, $phone) ? $phone : '';
            $this->resetValidation(['contractorId', 'issuedTo', 'address', 'attention', 'phone']);
        }
    }

    /** @return array{amount: string, sst: string, total: string} as keyed in so far */
    public function totals(): array
    {
        return PaymentAdvice::totals($this->lines);
    }

    /** Issues the advice, or saves the correction. */
    public function submit(): void
    {
        $this->check();

        $details = [
            'issued_on' => $this->issuedOn,
            'issued_to' => trim($this->issuedTo) ?: Contractor::includingClab()->findOrFail((int) $this->contractorId)->name,
            'attention' => trim($this->attention) ?: null,
            'phone' => $this->phone ?: null,
            'address' => trim($this->address) ?: null,
            'remarks' => trim($this->remarks) ?: null,
        ] + $this->feeDetails();

        if ($advice = $this->editing) {
            $advice->correct($details, $this->linesToSave());
            session()->flash('toast', "Payment advice {$advice->advice_no} saved.");
        } else {
            $advice = PaymentAdvice::issue($details, $this->linesToSave(), auth()->user());
            session()->flash('toast', "Payment advice {$advice->advice_no} issued.");
        }

        $this->redirect(route('finance.advices.show', $advice), navigate: true);
    }

    private function check(): void
    {
        // It is in the advice no.
        $this->paymentType = $this->editing->payment_type ?? $this->paymentType;
        $this->phone = PhoneNumber::international($this->phone);
        $this->cleanLines();
        [$rules, $messages, $names] = $this->feeRules();
        // One from before, to someone who is no contractor, can be corrected as it is
        $needsContractor = ! ($this->editing && $this->editing->contractor_id === null);

        $this->validate([
            'issuedOn' => ['required', 'date', 'before_or_equal:today'],
            'contractorId' => [Rule::requiredIf($needsContractor), 'nullable', Rule::exists('contractors', 'id')],
            'issuedTo' => [Rule::requiredIf(! $needsContractor && ! $this->contractorId), 'nullable', 'string', 'max:255'],
            'attention' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'regex:'.PhoneNumber::INTERNATIONAL],
            'address' => ['nullable', 'string', 'max:1000'],
            'remarks' => ['nullable', 'string', 'max:2000'],
        ] + $rules, [
            'contractorId.required' => 'Choose the contractor.',
            'issuedOn.before_or_equal' => 'The date can\'t be in the future.',
            'phone.regex' => PhoneNumber::MESSAGE,
        ] + $messages, ['issuedOn' => 'date', 'issuedTo' => 'name'] + $names);
    }

    public function render(): View
    {
        return view('livewire.finance.payment-advices.form')
            ->title($this->editing ? 'Edit Payment Advice '.$this->editing->advice_no : 'New Payment Advice');
    }
}
