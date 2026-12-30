<?php

namespace App\Livewire\Finance\Receipts;

use App\Livewire\Concerns\KeysInFees;
use App\Models\Contractor;
use App\Models\PaymentAdvice;
use App\Models\Receipt;
use App\Support\ReceiptFees;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Finance > New receipt (/finance/receipts/create), or correcting one (/finance/receipts/{receipt}/edit), as on legacy's
 * Payment Receipt form: what it is for and its fees (KeysInFees), and how it was paid. A new receipt that looks like one
 * already issued is asked about first. ?contractor= starts with that contractor, and ?advice= with a payment advice that
 * was paid: its payer, workers and fees. For a contractor with advices waiting for payment, they are offered.
 *
 * The payer is a contractor, always chosen, and the receipt is in its name; or a company that isn't one, so without a
 * record in SKIM: staff key in its name, and its TIN and ROC if they have them (Finance, 30 Dec 2026).
 */
#[Layout('layouts.app')]
class Form extends Component
{
    use KeysInFees;

    public const PAYERS = ['contractor' => 'CLAB contractor', 'other' => 'Not a CLAB contractor'];

    /** The receipt being corrected, or null for a new one. */
    #[Locked]
    public ?int $editingId = null;

    /** The payment advice a new receipt is for. */
    #[Locked]
    public ?int $adviceId = null;

    public ?string $receivedOn = null;

    /** A PAYERS key. */
    public string $payerIs = 'contractor';

    /** The company's name, for a payer who isn't a contractor. */
    public string $receivedFrom = '';

    /** Empty for the contractor's own. */
    public string $address = '';

    public string $payerTin = '';

    public string $payerRoc = '';

    public ?string $paidBy = null;

    public string $paymentRef = '';

    public ?string $paidOn = null;

    public string $discount = '';

    public string $discountReason = '';

    public string $remarks = '';

    /** Asked whether it was already issued: the receipts it looks like are shown. */
    public bool $asking = false;

    public function mount(?Receipt $receipt = null): void
    {
        if (! $receipt?->exists) {
            $this->receivedOn = today()->toDateString();

            if ($advice = PaymentAdvice::find((int) request()->query('advice'))) {
                // Paid or withdrawn since: its page says so
                $advice->isWaiting() ? $this->useAdvice($advice->id) : $this->redirect(route('finance.advices.show', $advice));
            } elseif ($contractor = Contractor::find((int) request()->query('contractor'))) {
                $this->contractorId = (string) $contractor->id;
            }

            return;
        }

        abort_if($receipt->isCancelled(), 403, 'A cancelled receipt can\'t be changed.');

        $this->fill([
            'editingId' => $receipt->id,
            'receivedOn' => $receipt->received_on->toDateString(),
            'paidBy' => $receipt->paid_by,
            'paymentRef' => (string) $receipt->payment_ref,
            'paidOn' => $receipt->paid_on?->toDateString(),
            'discount' => (float) $receipt->discount ? $receipt->discount : '',
            'discountReason' => (string) $receipt->discount_reason,
            'remarks' => (string) $receipt->remarks,
            'payerTin' => (string) $receipt->payer_tin,
            'payerRoc' => (string) $receipt->payer_roc,
        ]);
        $this->fillFees($receipt);
        $this->fillPayer($receipt->received_from, $receipt->address);
    }

    #[Computed]
    public function editing(): ?Receipt
    {
        return $this->editingId ? Receipt::find($this->editingId) : null;
    }

    /** The advice's type too, before there is a receipt. */
    protected function typeToKeep(): ?string
    {
        return $this->editing?->payment_type ?? $this->advice?->payment_type;
    }

    // ----- What a choice fills in -----

    /** The payment advice the new receipt is for, or the one the receipt being corrected was issued from. */
    #[Computed]
    public function advice(): ?PaymentAdvice
    {
        return $this->editing ? $this->editing->paymentAdvice : ($this->adviceId ? PaymentAdvice::find($this->adviceId) : null);
    }

    /** @return Collection<int, PaymentAdvice> the contractor's advices waiting for payment, to issue the receipt from */
    #[Computed]
    public function waitingAdvices(): Collection
    {
        return $this->editing || $this->adviceId || ! $this->contractorId ? collect()
            : PaymentAdvice::withStatus('waiting')->where('contractor_id', (int) $this->contractorId)->latest('number')->limit(5)->get();
    }

    /** Fills the receipt in from a payment advice, in place of what was keyed in. */
    public function useAdvice(int $id): void
    {
        $advice = PaymentAdvice::withStatus('waiting')->with('lines')->findOrFail($id);

        $this->adviceId = $advice->id;
        $this->fillFees($advice);
        $this->fillPayer($advice->issued_to, $advice->address);

        // Amounts still at today's rates go on following the workers, in case fewer are paid for; SST is today's
        foreach ($this->lines as $fee => $line) {
            $usual = $this->suggestion($fee);
            $this->lines[$fee]['sst'] = (float) $advice->sst_percent === $this->fees->rate('sst_percent') ? $line['sst'] : $this->fees->sstOn($fee, $line['amount']);
            $this->lines[$fee]['auto'] = $usual !== null && $usual['amount'] === $line['amount'] && $usual['sst'] === $this->lines[$fee]['sst'];
        }
        $this->resetValidation();
        unset($this->advice, $this->waitingAdvices);
    }

    /** The receipt isn't for that payment advice after all: what it filled in stays. */
    public function leaveAdvice(): void
    {
        $this->adviceId = null;
        unset($this->advice, $this->waitingAdvices);
    }

    /** Another contractor than its payment advice's: it isn't for that advice. One to nobody in the list says nothing of it. */
    public function updatedContractorId(): void
    {
        if ($this->advice?->contractor_id && (string) $this->advice->contractor_id !== (string) $this->contractorId) {
            $this->leaveAdvice();
        }
        $this->resetValidation('contractorId');
        unset($this->contractor);
    }

    // ----- The payer -----

    /** The other kind of payer starts empty; one who isn't a contractor has no advice of a contractor's. */
    public function updatedPayerIs(): void
    {
        $this->payerIs = isset(self::PAYERS[$this->payerIs]) ? $this->payerIs : 'contractor';
        $this->reset('contractorId', 'contractorSearch', 'receivedFrom', 'address', 'payerTin', 'payerRoc');
        $this->updatedContractorId();
        $this->resetValidation(['receivedFrom', 'address', 'payerTin', 'payerRoc']);
    }

    #[Computed]
    public function contractor(): ?Contractor
    {
        return $this->contractorId ? Contractor::includingClab()->find((int) $this->contractorId) : null;
    }

    /** @return array{received_from: string, address: ?string, payer_tin: ?string, payer_roc: ?string} who the receipt is printed as received from */
    public function payer(): array
    {
        $address = trim($this->address);
        $number = fn (string $keyedIn): ?string => $this->payerIs === 'other' ? (mb_strtoupper(trim($keyedIn)) ?: null) : null;

        return [
            'received_from' => $this->payerIs === 'other' ? trim($this->receivedFrom) : ($this->keptName() ?? (string) $this->contractor?->name),
            'address' => $address !== '' ? $address : ($this->payerIs === 'other' || $this->keptName() !== null ? null : $this->contractorAddress()),
            'payer_tin' => $number($this->payerTin),
            'payer_roc' => $number($this->payerRoc),
        ];
    }

    /**
     * The name on a receipt being corrected, when it isn't its contractor's: someone else paid, on one from before 30 Dec
     * 2026, or the contractor has a new name since. It stays, unless another contractor is chosen.
     */
    public function keptName(): ?string
    {
        $receipt = $this->editing;

        return $receipt?->contractor_id && (string) $receipt->contractor_id === (string) $this->contractorId && $receipt->received_from !== $this->contractor?->name
            ? $receipt->received_from
            : null;
    }

    private function contractorAddress(): ?string
    {
        return implode("\n", $this->contractor?->hqAddressLines() ?? []) ?: null;
    }

    /** From an advice or receipt: a contractor's address only when it differs from its own. */
    private function fillPayer(string $name, ?string $address): void
    {
        unset($this->contractor);
        $this->payerIs = $this->contractorId ? 'contractor' : 'other';

        $this->receivedFrom = $this->payerIs === 'other' ? $name : '';
        $this->address = $this->payerIs === 'contractor' && (string) $address === (string) $this->contractorAddress() ? '' : (string) $address;
    }

    // ----- Shown -----

    /** @return array{amount: string, sst: string, total: string} as keyed in so far */
    public function totals(): array
    {
        return Receipt::totals($this->lines, $this->discount);
    }

    /** @return Collection<int, Receipt> receipts this one looks like issued a second time, asked about before it is issued */
    #[Computed]
    public function lookalikes(): Collection
    {
        return $this->receivedOn === null ? collect() : Receipt::lookingLike([
            'contractor_id' => $this->contractor?->id,
            'received_from' => $this->payer()['received_from'],
            'payment_type' => $this->paymentType, 'received_on' => $this->receivedOn, 'payment_ref' => trim($this->paymentRef) ?: null,
            'total' => $this->totals()['total'],
        ]);
    }

    // ----- Saving -----

    /** Issues the receipt, or saves the correction. $anyway: staff have seen the receipts it looks like. */
    public function submit(bool $anyway = false): void
    {
        $this->check();

        if ($this->editing === null && ! $anyway && $this->lookalikes->isNotEmpty()) {
            $this->asking = true;
            Flux::modal('receipt-lookalikes')->show();

            return;
        }

        $discount = (float) $this->discount;
        $details = [
            'payment_advice_id' => $this->adviceId,
            'received_on' => $this->receivedOn,
            'paid_by' => $this->paidBy,
            'payment_ref' => trim($this->paymentRef) ?: null,
            'paid_on' => $this->paidOn ?: null,
            'discount' => $discount,
            'discount_reason' => $discount > 0 ? trim($this->discountReason) : null,
            'remarks' => trim($this->remarks) ?: null,
        ] + $this->payer() + $this->feeDetails();
        $lines = $this->linesToSave();

        if ($receipt = $this->editing) {
            $receipt->correct($details, $lines);
            session()->flash('toast', "Receipt {$receipt->receipt_no} saved.");
        } else {
            $receipt = Receipt::issue($details, $lines, auth()->user());
            $advice = $receipt->paymentAdvice;
            session()->flash('toast', "Receipt {$receipt->receipt_no} issued.".($advice?->subject?->receipt_no === $receipt->receipt_no ? " Its no. is filled in on {$advice->subjectLabel()}." : ''));
        }

        $this->redirect(route('finance.receipts.show', $receipt), navigate: true);
    }

    private function check(): void
    {
        $this->cleanLines();
        $isContractor = $this->payerIs !== 'other';
        if (! $isContractor) {
            $this->contractorId = null;
        }
        [$rules, $messages, $names] = $this->feeRules();
        $reference = Receipt::METHODS[$this->paidBy]['ref'] ?? null;
        $total = ReceiptFees::rm(ReceiptFees::sen($this->totals()['total']) + ReceiptFees::sen($this->discount));

        $this->validate([
            'receivedOn' => ['required', 'date', 'before_or_equal:today'],
            'contractorId' => [Rule::requiredIf($isContractor), 'nullable', Rule::exists('contractors', 'id')],
            'receivedFrom' => [Rule::requiredIf(! $isContractor), 'nullable', 'string', 'max:255'],
            'payerTin' => ['nullable', 'string', 'max:30'],
            'payerRoc' => ['nullable', 'string', 'max:30'],
            'address' => ['nullable', 'string', 'max:1000'],
            'paidBy' => ['required', Rule::in(array_keys(Receipt::METHODS))],
            'paymentRef' => [Rule::requiredIf($reference !== null), 'nullable', 'string', 'max:255'],
            'paidOn' => ['nullable', 'date', 'before_or_equal:today'],
            'discount' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:'.$total],
            'discountReason' => [Rule::requiredIf((float) $this->discount > 0), 'nullable', 'string', 'max:255'],
            'remarks' => ['nullable', 'string', 'max:2000'],
        ] + $rules, [
            'contractorId.required' => 'Choose the contractor, or “Not a CLAB contractor”.',
            'receivedOn.before_or_equal' => 'The receipt date can\'t be in the future.',
            'paidOn.before_or_equal' => 'The payment date can\'t be in the future.',
            'discount.max' => 'The discount can\'t be more than the fees.',
            'discountReason.required' => 'Say why there is a discount.',
        ] + $messages, [
            'receivedOn' => 'receipt date', 'receivedFrom' => 'company name', 'payerTin' => 'TIN number', 'payerRoc' => 'ROC number', 'paidBy' => 'paid by', 'paidOn' => 'payment date',
            'paymentRef' => $reference ? mb_strtolower($reference) : 'payment reference', 'discountReason' => 'reason',
        ] + $names);
    }

    public function render(): View
    {
        return view('livewire.finance.receipts.form')
            ->title($this->editing ? 'Edit Receipt '.$this->editing->receipt_no : 'New Receipt');
    }
}
