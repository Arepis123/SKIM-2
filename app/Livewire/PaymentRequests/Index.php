<?php

namespace App\Livewire\PaymentRequests;

use App\Livewire\Concerns\SearchesContractors;
use App\Models\Contractor;
use App\Models\PaymentRequest;
use App\Models\PaymentRequestWorker;
use App\Models\VdrWorkorder;
use App\Models\Worker;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection as SupportCollection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Renewal > Payment Requests and VDR > Payment Requests (module): what CLAB pays out for the workers of its PLKS and
 * outsource renewals and for green cards replaced, or for new workers (PaymentRequest), newest first. A row opens the
 * request (Show), where it is marked paid, sent again or cancelled, and given the invoice and the receipt of green cards;
 * its menu goes straight to one of those. New ones are asked for on a page of their own (Create).
 */
#[Layout('layouts.app')]
#[Title('Payment Requests')]
class Index extends Component
{
    use SearchesContractors, WithPagination;

    /** renewal or vdr (User::MODULES), from the route. */
    #[Locked]
    public string $module = 'renewal';

    #[Url(except: '')]
    public string $search = '';

    /** A PaymentRequest::kindsIn() key of the module. */
    #[Url(as: 'type', except: '')]
    public string $kind = '';

    /** A PaymentRequest::PURPOSES key. */
    #[Url(as: 'for', except: '')]
    public string $purpose = '';

    /**
     * A PaymentRequest::STAGES key, 'open': those not paid yet, at any stage, 'receipt_to_come': for green cards, the money
     * transferred and the invoice or the receipt still to come, or 'receipt_from_me': those of them the user asked for.
     */
    #[Url(except: '')]
    public string $status = '';

    /** Null for a moment when the picker's x clears it. */
    #[Url(as: 'contractor', except: '')]
    public ?string $contractorId = '';

    /** What is typed in the contractor picker. */
    public string $contractorSearch = '';

    public function mount(string $module = 'renewal'): void
    {
        $this->module = $module;

        if (session()->has('toast')) {
            Flux::toast(variant: 'success', text: session('toast'));
        }
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'kind', 'purpose', 'status', 'contractorId'], true)) {
            $this->contractorId ??= '';
            $this->resetPage();
        }
    }

    public function clearFilters(): void
    {
        $this->reset('search', 'kind', 'purpose', 'status', 'contractorId', 'contractorSearch');
        $this->resetPage();
    }

    public function hasFilters(): bool
    {
        return trim($this->search) !== '' || $this->kind !== '' || $this->purpose !== '' || $this->status !== '' || (string) $this->contractorId !== '';
    }

    /** @return SupportCollection<int, string> the reference nos. of those approved, for the current user to pay and mark paid, longest waiting first */
    #[Computed]
    public function toPay(): SupportCollection
    {
        return PaymentRequest::inModule($this->module)->toPayBy(auth()->user())->orderBy('updated_at')->pluck('reference_no');
    }

    /** @return SupportCollection<int, string> the reference nos. of those in approval at a step the current user decides, in Notifications */
    #[Computed]
    public function waitingForDecision(): SupportCollection
    {
        return PaymentRequest::inModule($this->module)->waitingForDecisionBy(auth()->user())->orderBy('updated_at')->pluck('reference_no');
    }

    /** @return SupportCollection<int, string> the reference nos. of the user's own for green cards, the money transferred to them, without all invoices and a receipt yet, longest waiting first */
    #[Computed]
    public function receiptToCome(): SupportCollection
    {
        return PaymentRequest::inModule($this->module)->receiptToComeFrom(auth()->user())->orderBy('paid_at')->orderBy('id')->pluck('reference_no');
    }

    /** A callout's button: only those it is about. */
    public function showOnly(string $status): void
    {
        $this->clearFilters();
        $this->status = $status;
    }

    /** The contractors of workers on a request, CLAB too. */
    #[Computed]
    public function contractorOptions(): Collection
    {
        $lines = fn () => PaymentRequestWorker::query()->whereHas('paymentRequest', fn (Builder $request) => $request->inModule($this->module));

        return $this->contractorOptionsFor(
            Contractor::includingClab()->where(fn (Builder $q) => $q
                ->whereIn('contractors.id', PaymentRequest::inModule($this->module)->whereNotNull('contractor_id')->select('contractor_id'))
                ->when($this->module === 'vdr',
                    fn (Builder $q) => $q->orWhereIn('contractors.id', VdrWorkorder::whereHas('workers', fn (Builder $worker) => $worker->whereIn('vdr_batch_workers.id', $lines()->select('vdr_batch_worker_id')))->select('contractor_id')),
                    fn (Builder $q) => $q->orWhereIn('contractors.id', $lines()->whereNotNull('contractor_id')->select('contractor_id'))
                        ->orWhereIn('contractors.id', Worker::query()->whereNotNull('contractor_id')
                            ->whereIn('id', $lines()->whereNotNull('worker_id')->select('worker_id'))->select('contractor_id')))),
            $this->contractorSearch, (string) $this->contractorId);
    }

    #[Computed]
    public function requests(): LengthAwarePaginator
    {
        $term = '%'.trim($this->search).'%';

        return PaymentRequest::inModule($this->module)->with(PaymentRequest::forList())
            ->when(isset(PaymentRequest::kindsIn($this->module)[$this->kind]), fn (Builder $query) => $query->where('kind', $this->kind))
            ->when(isset(PaymentRequest::PURPOSES[$this->purpose]), fn (Builder $query) => $query->where('purpose', $this->purpose))
            ->when($this->status === 'open', fn (Builder $query) => $query->whereIn('status', PaymentRequest::OPEN_STAGES))
            ->when($this->status === 'receipt_to_come', fn (Builder $query) => $query->receiptToCome())
            ->when($this->status === 'receipt_from_me', fn (Builder $query) => $query->receiptToComeFrom(auth()->user()))
            ->when(isset(PaymentRequest::STAGES[$this->status]), fn (Builder $query) => $query->where('status', $this->status))
            ->when((int) $this->contractorId, fn (Builder $query, int $id) => $query->forContractor($id))
            ->when(trim($this->search) !== '', fn (Builder $query) => $query->where(fn (Builder $q) => $q
                ->where('reference_no', 'like', $term)
                ->orWhere('payment_ref', 'like', $term)
                ->orWhereHas('renewal', fn (Builder $renewal) => $renewal->where('workorder_no', 'like', $term))
                ->orWhereHas('lines', fn (Builder $line) => $line->where(fn (Builder $l) => $l->where('name', 'like', $term)->orWhere('passport_no', 'like', $term)
                    ->orWhere('eclab_payment_ref', 'like', $term)
                    ->orWhereHas('permitRenewalWorker', fn (Builder $worker) => $worker->where('proforma_invoice', 'like', $term)
                        ->orWhereHas('renewal', fn (Builder $renewal) => $renewal->where('workorder_no', 'like', $term)))
                    ->orWhereHas('outsourceRenewalWorker', fn (Builder $worker) => $worker->where('proforma_invoice', 'like', $term)
                        ->orWhereHas('renewal', fn (Builder $renewal) => $renewal->where('workorder_no', 'like', $term)))
                    ->orWhereHas('greenCardReplacement', fn (Builder $replacement) => $replacement->where('proforma_invoice', 'like', $term)->orWhere('workorder_no', 'like', $term))
                    ->orWhereHas('vdrBatchWorker', fn (Builder $worker) => $worker->where('proforma_invoice', 'like', $term)
                        ->orWhereHas('batch', fn (Builder $batch) => $batch->where('batch_no', 'like', $term)
                            ->orWhereHas('workorder', fn (Builder $workorder) => $workorder->where('workorder_no', 'like', $term))))))))
            ->latest('id')->paginate(15);
    }

    public function render(): View
    {
        return view('livewire.payment-requests.index');
    }
}
