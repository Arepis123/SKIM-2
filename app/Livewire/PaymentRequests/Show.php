<?php

namespace App\Livewire\PaymentRequests;

use App\Livewire\Concerns\ViewOnlyInModule;
use App\Models\ApprovalRequest;
use App\Models\PaymentRequest;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Payment request details: its workers with their amounts, the renewals they are in, what the contractor paid it with (a
 * PLKS FOMEMA one) and its approval. Approved, those on the Mark as paid list mark it paid here; one returned for
 * correction is sent again, and one no longer wanted cancelled. ?action=paid or cancel opens that straight away, from the
 * list's row menu.
 */
#[Layout('layouts.app')]
#[Title('Payment Request Details')]
class Show extends Component implements ViewOnlyInModule
{
    public PaymentRequest $paymentRequest;

    /** Nullable: the date picker sends null when it is cleared. */
    public ?string $paidOn = null;

    public string $paymentRef = '';

    public string $cancelReason = '';

    public function viewOnlyModule(): string
    {
        return PaymentRequest::MODULE;
    }

    public function viewOnlyActions(): array
    {
        return [];
    }

    public function viewOnlyProperties(): array
    {
        return [];
    }

    public function mount(PaymentRequest $paymentRequest): void
    {
        $this->paymentRequest = $paymentRequest;

        if (session()->has('toast')) {
            Flux::toast(variant: 'success', text: session('toast'));
        }

        match (request()->query('action')) {
            'paid' => $this->canMarkPaid() ? $this->startPaid() : null,
            'cancel' => $paymentRequest->canCancel(auth()->user()) ? $this->startCancel() : null,
            default => null,
        };
    }

    private function canMarkPaid(): bool
    {
        return $this->paymentRequest->canMarkPaid(auth()->user()) && $this->paymentRequest->goesOn() && $this->paymentRequest->receiptGone() === null;
    }

    private function canSendAgain(): bool
    {
        return $this->paymentRequest->isDraft() && auth()->user()->canEdit(PaymentRequest::MODULE) && $this->paymentRequest->goesOn();
    }

    /** One returned for correction goes to its approval steps again, from the first. */
    public function sendAgain(): void
    {
        abort_unless($this->canSendAgain(), 403);
        $why = $this->paymentRequest->sendForApproval(auth()->user());
        Flux::toast(variant: $why === null ? 'success' : 'warning',
            text: $why ?? "Payment request {$this->paymentRequest->reference_no} sent for approval again. Next: {$this->paymentRequest->approvalRequest->sentToLabel()}.");
    }

    public function startPaid(): void
    {
        abort_unless($this->canMarkPaid(), 403);
        $this->reset('paymentRef');
        $this->resetValidation();
        $this->paidOn = today()->toDateString();
        Flux::modal('payment-paid')->show();
    }

    public function markPaid(): void
    {
        $this->paymentRequest->refresh();
        abort_unless($this->canMarkPaid(), 403);
        $approvedAt = $this->paymentRequest->approvalRequest?->decided_at;
        $this->validate([
            'paidOn' => ['required', 'date', 'before_or_equal:today', ...($approvedAt ? ['after_or_equal:'.$approvedAt->toDateString()] : [])],
            'paymentRef' => ['nullable', 'string', 'max:100'],
        ], [], ['paidOn' => 'payment date', 'paymentRef' => 'payment ref. no.']);

        $this->paymentRequest->markPaid(auth()->user(), Carbon::parse($this->paidOn), $this->paymentRef);

        Flux::modal('payment-paid')->close();
        Flux::toast(variant: 'success', text: "Payment request {$this->paymentRequest->reference_no} paid.".match ($this->paymentRequest->purpose) {
            'lanjutan' => ' Its workers wait for Immigration\'s result.',
            'green_card' => ' Its workers wait for the TP CIDB.',
            default => '',
        });
    }

    public function startCancel(): void
    {
        abort_unless($this->paymentRequest->canCancel(auth()->user()), 403);
        $this->reset('cancelReason');
        $this->resetValidation();
        Flux::modal('payment-cancel')->show();
    }

    public function cancel(): void
    {
        $this->paymentRequest->refresh();
        abort_unless($this->paymentRequest->canCancel(auth()->user()), 403);
        $this->validate(['cancelReason' => ['required', 'string', 'max:255']], [], ['cancelReason' => 'reason']);

        $this->paymentRequest->cancel(auth()->user(), $this->cancelReason);

        Flux::modal('payment-cancel')->close();
        Flux::toast(variant: 'success', text: "Payment request {$this->paymentRequest->reference_no} cancelled.".($this->paymentRequest->onceRejected() ? ' Its workers can go on another request.' : ''));
    }

    public function render(): View
    {
        $this->paymentRequest->load('contractor', 'receipt', 'renewal', 'lines.permitRenewalWorker.renewal.contractor',
            'lines.outsourceRenewalWorker.labourWorker.contractor', 'lines.outsourceRenewalWorker.contractor', 'lines.outsourceRenewalWorker.renewal',
            ...collect(['approvalRequest', 'approvalRequests'])->crossJoin(['requester', ...ApprovalRequest::WITH_APPROVERS])->map(fn (array $path) => implode('.', $path)));

        return view('livewire.payment-requests.show', [
            'canMarkPaid' => $this->canMarkPaid(),
            'canSendAgain' => $this->canSendAgain(),
            'canCancel' => $this->paymentRequest->canCancel(auth()->user()),
        ]);
    }
}
