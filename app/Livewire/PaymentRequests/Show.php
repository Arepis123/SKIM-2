<?php

namespace App\Livewire\PaymentRequests;

use App\Livewire\Concerns\TakesReceiptFiles;
use App\Livewire\Concerns\ViewOnlyInModule;
use App\Models\ApprovalRequest;
use App\Models\PaymentRequest;
use App\Models\PaymentRequestFile;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Payment request details: its workers with their amounts, the renewals they are in, the contractor's e-CLAB payment (a
 * PLKS FOMEMA one) or the receipts staff uploaded (a green card claim), and its approval. Approved, those on the Mark as
 * paid list mark it paid here; one returned for correction is sent again, and one no longer wanted cancelled.
 * ?action=paid or cancel opens that straight away, from the list's row menu.
 */
#[Layout('layouts.app')]
#[Title('Payment Request Details')]
class Show extends Component implements ViewOnlyInModule
{
    use TakesReceiptFiles;

    public PaymentRequest $paymentRequest;

    /** Nullable: the date picker sends null when it is cleared. */
    public ?string $paidOn = null;

    public string $paymentRef = '';

    public string $cancelReason = '';

    /** Receipt waiting for "Delete" to be confirmed. */
    public ?int $deletingFileId = null;

    public function viewOnlyModule(): string
    {
        return PaymentRequest::MODULE;
    }

    public function viewOnlyActions(): array
    {
        return ['downloadFile'];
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
        return $this->paymentRequest->canMarkPaid(auth()->user()) && $this->paymentRequest->goesOn();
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
        Flux::toast(variant: 'success', text: "Payment request {$this->paymentRequest->reference_no} paid".match (true) {
            $this->paymentRequest->purpose === 'lanjutan' => '. Its workers wait for Immigration\'s result.',
            $this->paymentRequest->isClaim() => " back to {$this->paymentRequest->requested_by}.",
            default => '.',
        });
    }

    // ----- A green card claim's receipts -----

    public function uploadFiles(): void
    {
        $this->paymentRequest->refresh();
        abort_unless($this->paymentRequest->canAddFiles(auth()->user()), 403);
        $this->validate(['files' => ['required', 'array', 'max:'.self::MAX_FILES], 'files.*' => self::receiptRules()],
            ['files.required' => 'Choose at least one file.'], ['files.*' => 'file']);

        $count = count($this->files);
        foreach ($this->files as $file) {
            PaymentRequestFile::store($this->paymentRequest, $file, auth()->user());
        }

        $this->resetFiles();
        Flux::modal('payment-receipts')->close();
        Flux::toast(variant: 'success', text: $count.' '.str('receipt')->plural($count).' uploaded.');
    }

    public function downloadFile(int $id)
    {
        return $this->paymentRequest->files()->findOrFail($id)->download();
    }

    public function confirmDeleteFile(int $id): void
    {
        abort_unless($this->paymentRequest->files()->findOrFail($id)->canBeDeletedBy(auth()->user()), 403);

        $this->deletingFileId = $id;
        Flux::modal('payment-receipt-delete')->show();
    }

    public function deleteFile(): void
    {
        $this->paymentRequest->refresh();
        $file = $this->paymentRequest->files()->findOrFail($this->deletingFileId);
        abort_unless($file->canBeDeletedBy(auth()->user()), 403);

        Storage::delete($file->path);
        $file->delete();

        $this->reset('deletingFileId');
        Flux::modal('payment-receipt-delete')->close();
        Flux::toast(text: "{$file->file_name} deleted.");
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
        $this->paymentRequest->load('contractor', 'renewal', 'files', 'lines.contractor', 'lines.permitRenewalWorker.renewal.contractor',
            'lines.outsourceRenewalWorker.labourWorker.contractor', 'lines.outsourceRenewalWorker.contractor', 'lines.outsourceRenewalWorker.renewal',
            ...collect(['approvalRequest', 'approvalRequests'])->crossJoin(['requester', ...ApprovalRequest::WITH_APPROVERS])->map(fn (array $path) => implode('.', $path)));

        return view('livewire.payment-requests.show', [
            'canMarkPaid' => $this->canMarkPaid(),
            'canSendAgain' => $this->canSendAgain(),
            'canCancel' => $this->paymentRequest->canCancel(auth()->user()),
            'canAddFiles' => $this->paymentRequest->canAddFiles(auth()->user()),
        ]);
    }
}
