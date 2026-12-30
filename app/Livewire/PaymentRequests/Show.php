<?php

namespace App\Livewire\PaymentRequests;

use App\Livewire\Concerns\TakesReceiptFiles;
use App\Livewire\Concerns\ViewOnlyInModule;
use App\Models\ApprovalRequest;
use App\Models\PaymentRequest;
use App\Models\PaymentRequestWorker;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Payment request details, of Renewal or VDR: its workers with their amounts, the renewals (replacements, VDR batches) they are in, the contractor's e-CLAB payment (a
 * PLKS FOMEMA one) or the proforma invoices and receipts (one for green cards), and its approval. Approved, those on the
 * Mark as paid list mark it paid here, for green cards the money transferred; staff then pay CIDB, and add the invoice
 * and the receipt (saveProof()). One returned for correction is sent again, and one no longer wanted cancelled.
 * ?action=paid, proof or cancel opens that straight away, from the list's row menu.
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

    // ----- Green cards: what is given once CIDB is paid -----

    /** @var list<string> the applications the invoice is for, by their key in proofApplications() */
    public array $proofFor = [];

    public string $proformaInvoice = '';

    /** When the green cards were processed and paid in CIMS, for those not marked so yet. */
    public ?string $processedOn = null;

    /** Receipt waiting for "Delete" to be confirmed. */
    public ?int $deletingFileId = null;

    public function viewOnlyModule(): string
    {
        return $this->paymentRequest->module();
    }

    public function viewOnlyActions(): array
    {
        return ['downloadFile'];
    }

    public function viewOnlyProperties(): array
    {
        return [];
    }

    /** $module: renewal or vdr (User::MODULES), from the route: one of the other isn't found there. */
    public function mount(PaymentRequest $paymentRequest, ?string $module = null): void
    {
        abort_if($module !== null && $module !== $paymentRequest->module(), 404);
        $this->paymentRequest = $paymentRequest;

        if (session()->has('toast')) {
            Flux::toast(variant: 'success', text: session('toast'));
        }

        match (request()->query('action')) {
            'paid' => $this->canMarkPaid() ? $this->startPaid() : null,
            'proof' => $paymentRequest->canAddProof(auth()->user()) ? $this->startProof() : null,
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
        return $this->paymentRequest->isDraft() && auth()->user()->canEdit($this->paymentRequest->module()) && $this->paymentRequest->goesOn();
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
        ], [], ['paidOn' => $this->paymentRequest->isAdvance() ? 'transfer date' : 'payment date', 'paymentRef' => 'payment ref. no.']);

        $this->paymentRequest->markPaid(auth()->user(), Carbon::parse($this->paidOn), $this->paymentRef);

        Flux::modal('payment-paid')->close();
        Flux::toast(variant: 'success', text: "Payment request {$this->paymentRequest->reference_no} ".match (true) {
            $this->paymentRequest->purpose === 'lanjutan' => $this->paymentRequest->isVdr() ? 'paid. Its workers wait for their PLKS.' : 'paid. Its workers wait for Immigration\'s result.',
            $this->paymentRequest->isAdvance() => "transferred to {$this->paymentRequest->requested_by}. Next: they pay CIDB in CIMS.",
            default => 'paid.',
        });
    }

    // ----- Green cards: the proforma invoices and the receipts -----

    /**
     * The applications on the request (a replacement by its worker), one for each proforma invoice if an application has
     * more, with how many of its workers are still to be marked Processed GC/TP. Without a VDR worker who left, whose green
     * card will not come.
     *
     * @return Collection<string, array{name: string, workorder: string, invoice: ?string, ids: list<int>, toProcess: int}>
     */
    private function proofApplications(): Collection
    {
        return $this->paymentRequest->lines->filter(fn (PaymentRequestWorker $line) => $line->renewalWorker() !== null && ($line->isInvoiceToCome() || $line->proformaInvoice() !== null))
            ->groupBy(fn (PaymentRequestWorker $line) => "r{$line->renewal()->id}-".substr(md5((string) $line->proformaInvoice()), 0, 8))
            ->map(fn (Collection $lines) => [
                'name' => match ($this->paymentRequest->kind) {
                    'plks', 'vdr' => $lines->first()->contractorName(),
                    'outsource' => $lines->first()->renewal()->batchLabel(),
                    default => $lines->first()->name,
                },
                'workorder' => PaymentRequest::numberOf($lines->first()->renewal()),
                'invoice' => $lines->first()->proformaInvoice(),
                'ids' => $lines->map(fn (PaymentRequestWorker $line) => $line->renewalWorker()->id)->values()->all(),
                'toProcess' => $lines->filter(fn (PaymentRequestWorker $line) => $line->isGreenCardToProcess())->count(),
            ])->sortBy(fn (array $application) => ($application['invoice'] !== null ? '1' : '0').$application['workorder']);
    }

    /** CIDB is paid in CIMS: the proforma invoice, for every application still without one to start with, and the receipts. */
    public function startProof(): void
    {
        abort_unless($this->paymentRequest->canAddProof(auth()->user()), 403);
        $this->resetFiles();
        $this->reset('proformaInvoice');
        $this->resetValidation();
        $this->proofFor = $this->proofApplications()->filter(fn (array $application) => $application['invoice'] === null)->keys()->all();
        $this->processedOn = today()->toDateString();
        Flux::modal('payment-proof')->show();
    }

    /** One without the other can be saved too: the rest is added later. */
    public function saveProof(): void
    {
        $this->paymentRequest->refresh();
        abort_unless($this->paymentRequest->canAddProof(auth()->user()), 403);
        $applications = $this->proofApplications();
        $ticked = $applications->only($this->proofFor);
        $this->proformaInvoice = trim($this->proformaInvoice);
        [$one, $many] = $this->paymentRequest->isVdr() ? ['a batch', 'batches'] : ['an application', 'applications'];

        $this->validate([
            'proofFor' => ['array', Rule::requiredIf($this->proformaInvoice !== '')],
            'proofFor.*' => [Rule::in($applications->keys())],
            'proformaInvoice' => [Rule::requiredIf($ticked->isNotEmpty()), 'string', 'max:255'],
            'processedOn' => $ticked->sum('toProcess') > 0
                ? ['required', 'date', 'before_or_equal:today', 'after_or_equal:'.$this->paymentRequest->paid_at->toDateString()] : ['nullable'],
            'files' => ['array', Rule::requiredIf($this->proofFor === []), 'max:'.self::MAX_FILES],
            'files.*' => self::receiptRules(),
        ], [
            'proofFor.required' => "Tick the {$many} on this invoice.",
            'proofFor.*.in' => "The invoice of {$one} ticked was changed since. Close this and try again.",
            'proformaInvoice.required' => "Key in the proforma invoice no., or untick the {$many} to add a receipt only.",
            'files.required' => "Choose a receipt, or tick the {$many} on an invoice.",
        ], ['proformaInvoice' => 'proforma invoice no.', 'processedOn' => 'date processed', 'files.*' => 'file']);

        $this->paymentRequest->addProof(auth()->user(), $this->proformaInvoice, $ticked->sum('toProcess') > 0 ? Carbon::parse($this->processedOn) : null,
            $ticked->pluck('ids')->flatten()->all(), $this->files);

        $this->resetFiles();
        Flux::modal('payment-proof')->close();
        Flux::toast(variant: 'success', text: $this->paymentRequest->isReceiptToCome()
            ? "Saved. Still to come: {$this->stillToCome()}."
            : "Payment request {$this->paymentRequest->reference_no} is completed.");
    }

    /** "the receipt", "the proforma invoice of 3 workers", or both: what a request whose money is transferred waits for. */
    private function stillToCome(): string
    {
        $without = $this->paymentRequest->lines->filter(fn (PaymentRequestWorker $line) => $line->isInvoiceToCome())->count();

        return collect([
            $without === 0 ? null : 'the proforma invoice'.($without < $this->paymentRequest->workers_count ? " of {$without} ".str('worker')->plural($without) : ''),
            $this->paymentRequest->files->isEmpty() ? 'the receipt' : null,
        ])->filter()->join(' and ');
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
            'lines.outsourceRenewalWorker.labourWorker.contractor', 'lines.outsourceRenewalWorker.contractor', 'lines.outsourceRenewalWorker.renewal', 'lines.greenCardReplacement.contractor', 'lines.vdrBatchWorker.batch.workorder.contractor',
            ...collect(['approvalRequest', 'approvalRequests'])->crossJoin(['requester', ...ApprovalRequest::WITH_APPROVERS])->map(fn (array $path) => implode('.', $path)));

        return view('livewire.payment-requests.show', [
            'canMarkPaid' => $this->canMarkPaid(),
            'canSendAgain' => $this->canSendAgain(),
            'canCancel' => $this->paymentRequest->canCancel(auth()->user()),
            'canAddProof' => $this->paymentRequest->canAddProof(auth()->user()),
            'proofApplications' => $this->paymentRequest->canAddProof(auth()->user()) ? $this->proofApplications() : collect(),
            'stillToCome' => $this->paymentRequest->isReceiptToCome() ? $this->stillToCome() : null,
        ]);
    }
}
