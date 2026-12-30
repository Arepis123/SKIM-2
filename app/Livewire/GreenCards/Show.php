<?php

namespace App\Livewire\GreenCards;

use App\Livewire\Concerns\ViewOnlyInModule;
use App\Models\GreenCardReplacement;
use App\Models\PaymentRequest;
use Carbon\CarbonInterface;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Green card replacement details: whose card and why, how far it is, and its payment requests. Its next step is the
 * button on top: ask for the money (PaymentRequests\Create); once Finance transferred it, Processed GC/TP; then the CIDB
 * temporary pass, the end. Cancelled here too, before the money is asked for.
 */
#[Layout('layouts.app')]
#[Title('Green Card Replacement Details')]
class Show extends Component implements ViewOnlyInModule
{
    public GreenCardReplacement $replacement;

    /** When the step in the form was done. Nullable: the date picker sends null when it is cleared. */
    public ?string $actionDate = null;

    public string $proformaInvoice = '';

    /** The date on the TP: when the green card now expires. */
    public ?string $cardValidUntil = null;

    public string $cancelReason = '';

    public function viewOnlyModule(): string
    {
        return GreenCardReplacement::MODULE;
    }

    public function viewOnlyActions(): array
    {
        return [];
    }

    public function viewOnlyProperties(): array
    {
        return [];
    }

    public function mount(): void
    {
        if (session()->has('toast')) {
            Flux::toast(variant: 'success', text: session('toast'));
        }
    }

    /** Open the form of its next step: gc_transferred or gc_processed. */
    public function startStep(): void
    {
        $step = $this->replacement->refresh()->nextStep();
        abort_unless(in_array($step, ['gc_transferred', 'gc_processed'], true), 400);

        $this->reset('proformaInvoice', 'cardValidUntil');
        $this->resetValidation();
        $this->actionDate = today()->toDateString();
        Flux::modal($step === 'gc_transferred' ? 'replacement-process' : 'replacement-tp')->show();
    }

    public function process(): void
    {
        abort_unless($this->replacement->refresh()->nextStep() === 'gc_transferred', 400);
        $this->validate([
            'actionDate' => $this->dateRules($this->replacement->greenCardTransferredOn()),
            'proformaInvoice' => ['nullable', 'string', 'max:255'],
        ], [], ['actionDate' => 'date processed', 'proformaInvoice' => 'proforma invoice no.']);

        $this->replacement->processGreenCard(auth()->user(), Carbon::parse($this->actionDate), $this->proformaInvoice);

        Flux::modal('replacement-process')->close();
        Flux::toast(variant: 'success', text: 'Processed GC/TP. Next: record the CIDB temporary pass. Add the receipt to the payment request.');
    }

    public function recordTp(): void
    {
        abort_unless($this->replacement->refresh()->nextStep() === 'gc_processed', 400);
        $this->validate([
            'actionDate' => $this->dateRules($this->replacement->gc_processed_at),
            'cardValidUntil' => ['required', 'date', 'after:actionDate'],
        ], [], ['actionDate' => 'date received', 'cardValidUntil' => 'green card expiry date']);

        $this->replacement->recordTp(auth()->user(), Carbon::parse($this->actionDate), Carbon::parse($this->cardValidUntil));

        Flux::modal('replacement-tp')->close();
        Flux::toast(variant: 'success', text: "Green card replacement {$this->replacement->workorder_no} is complete.");
    }

    /** @return list<string> from the day of the step before up to today */
    private function dateRules(CarbonInterface $from): array
    {
        return ['required', 'date', 'before_or_equal:today', 'after_or_equal:'.$from->toDateString()];
    }

    public function startCancel(): void
    {
        abort_unless($this->replacement->refresh()->canCancel(), 400);
        $this->reset('cancelReason');
        $this->resetValidation();
        Flux::modal('replacement-cancel')->show();
    }

    public function cancel(): void
    {
        $this->validate(['cancelReason' => ['required', 'string', 'max:255']], [], ['cancelReason' => 'reason']);

        $this->replacement->cancel(auth()->user(), $this->cancelReason);

        Flux::modal('replacement-cancel')->close();
        Flux::toast(variant: 'success', text: "Green card replacement {$this->replacement->workorder_no} cancelled.");
    }

    /**
     * How far it is, a step after another, those to come without a date.
     *
     * @return list<array{title: string, date: ?CarbonInterface, detail: ?string}>
     */
    private function progress(): array
    {
        $replacement = $this->replacement;
        $payment = $replacement->paymentFor('green_card');
        $step = fn (string $title, ?CarbonInterface $date, ?string ...$details): array => ['title' => $title, 'date' => $date, 'detail' => $date ? implode(' · ', array_filter($details)) ?: null : null];

        $steps = [$step('Opened', $replacement->opened_at, "By {$replacement->created_by}")];
        if ($replacement->stage === 'cancelled') {
            return [...$steps, $step('Cancelled', $replacement->cancelled_at, "By {$replacement->cancelled_by}", $replacement->cancel_reason)];
        }

        return [...$steps,
            $step('Payment requested', $payment?->created_at, $payment ? "{$payment->reference_no} by {$payment->requested_by}" : null),
            $step('Money transferred', $payment?->paid_at, $payment ? "To {$payment->requested_by}" : null),
            $step('Processed GC/TP', $replacement->gc_processed_at, "By {$replacement->gc_processed_by}", $replacement->proforma_invoice),
            $step('TP CIDB received', $replacement->tp_received_at, "By {$replacement->tp_received_by}", $replacement->green_card_expires_at ? 'Valid until '.$replacement->green_card_expires_at->format('d M Y') : null),
        ];
    }

    public function render(): View
    {
        $this->replacement->load('contractor', 'worker', 'paymentRequests');
        $edits = auth()->user()->can('edit-module', GreenCardReplacement::MODULE);

        return view('livewire.green-cards.show', [
            'progress' => $this->progress(),
            'payments' => $this->replacement->paymentRequests()->with(PaymentRequest::forList())->latest('payment_requests.id')->get(),
            'nextStep' => $edits ? $this->replacement->nextStep() : null,
            'canAsk' => $edits && $this->replacement->canAskForPayment(),
            'canCancel' => $edits && $this->replacement->canCancel(),
        ]);
    }
}
