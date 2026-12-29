<?php

namespace App\Livewire\PaymentRequests;

use App\Livewire\Concerns\PicksWorkersByContractor;
use App\Livewire\Concerns\SearchesContractors;
use App\Models\Contractor;
use App\Models\OutsourceRenewal;
use App\Models\OutsourceRenewalWorker;
use App\Models\PaymentRequest;
use App\Models\PermitRenewal;
use App\Models\PermitRenewalWorker;
use App\Models\Receipt;
use App\Models\Worker;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithoutUrlPagination;
use Livewire\WithPagination;

/**
 * Renewal > Payment Requests > New (/payment-requests/create?type=…&for=…&renewal=…&contractor=…): what CLAB is to pay for
 * the workers ticked. A page, not a modal, as a batch is often 20 workers or more (the user, 23 Dec 2026). Which workers
 * can be ticked follows from the renewal's kind and the purpose (PaymentRequest::KINDS, PURPOSES):
 *
 * - Outsource: those of the renewal chosen, for any purpose.
 * - PLKS, Lanjutan or a green card: those who wait for it in every PLKS renewal, or in the one chosen.
 * - PLKS, FOMEMA: the Normal workers of the contractor chosen, straight from Labour as there is no renewal yet, with what
 *   the contractor paid for them (paidThrough): 10 a page, those ticked staying so on other pages.
 *
 * In the first two the workers are a card a contractor (PicksWorkersByContractor). The amount is set, one a worker, or
 * each worker's own (PaymentRequest::amountsVary()), filled in by SKIM for a PLKS Lanjutan. The requests SKIM will make,
 * split at RM 50,000, show as the workers are ticked.
 */
#[Layout('layouts.app')]
#[Title('New Payment Request')]
class Create extends Component
{
    use PicksWorkersByContractor, SearchesContractors, WithoutUrlPagination, WithPagination;

    /** Normal workers listed on a page of the table (PLKS FOMEMA). */
    private const WORKERS_PER_PAGE = 10;

    /** Renewals the renewal picker offers. */
    private const RENEWAL_OPTIONS = 20;

    /** Where the contractor paid for a PLKS FOMEMA request: with a CLAB receipt, or in e-CLAB. */
    public const PAID_THROUGH = ['receipt' => 'CLAB receipt', 'eclab' => 'e-CLAB'];

    /** A PaymentRequest::KINDS key. */
    #[Url(as: 'type')]
    public string $kind = 'plks';

    /** A PaymentRequest::PURPOSES key. */
    #[Url(as: 'for')]
    public string $purpose = 'fomema';

    /** The renewal whose workers are listed: an outsource one is needed; PLKS, all of them when none is chosen. Null when the picker's x clears it. */
    #[Url(as: 'renewal', except: '')]
    public ?string $renewalId = '';

    /** What is typed in the renewal picker. */
    public string $renewalSearch = '';

    /** The page the form was opened from: the renewal's, or the list. */
    #[Locked]
    public string $backUrl = '';

    /** One amount a worker (an outsource Lanjutan). */
    public string $amount = '';

    /** @var array<int|string, string|null> each worker's own amount, by the ID they are ticked by */
    public array $workerAmounts = [];

    // ----- PLKS FOMEMA -----

    /** Null when the picker's x clears it. */
    #[Url(as: 'contractor', except: '')]
    public ?string $contractorId = '';

    public string $contractorSearch = '';

    /** @var list<string> the Labour worker IDs ticked, on every page of the list */
    public array $workerIds = [];

    public string $search = '';

    /** List the contractor's inactive Normal workers too. */
    public bool $includeInactive = false;

    /** A PAID_THROUGH key. */
    public string $paidThrough = 'receipt';

    /** The CLAB receipt the contractor paid with. */
    public ?string $receiptId = '';

    public string $eclabReceiptNo = '';

    public function mount(): void
    {
        $this->kind = isset(PaymentRequest::KINDS[$this->kind]) ? $this->kind : 'plks';
        $this->purpose = isset(PaymentRequest::PURPOSES[$this->purpose]) ? $this->purpose : 'fomema';
        if ($this->isPlksFomema() || ! $this->renewal) {
            $this->renewalId = '';
        }
        if (! $this->isPlksFomema() || ! $this->contractor) {
            $this->contractorId = '';
        }

        $this->backUrl = match (true) {
            $this->renewal instanceof OutsourceRenewal => route('outsource-renewals.show', ['renewal' => $this->renewal, 'tab' => 'payments']),
            $this->renewal instanceof PermitRenewal => route('renewals.show', ['renewal' => $this->renewal, 'tab' => 'payments']),
            default => route('payment-requests.index'),
        };
        $this->startAfresh();
    }

    // ----- What it is for -----

    public function updatedKind(): void
    {
        abort_unless(isset(PaymentRequest::KINDS[$this->kind]), 400);
        $this->reset('renewalId', 'renewalSearch', 'contractorId', 'contractorSearch');
        $this->startAfresh();
    }

    /** A renewal chosen stays: it is asked for one purpose after another. A PLKS FOMEMA request has none. */
    public function updatedPurpose(): void
    {
        abort_unless(isset(PaymentRequest::PURPOSES[$this->purpose]), 400);
        if ($this->isPlksFomema()) {
            $this->reset('renewalId', 'renewalSearch');
        }
        $this->startAfresh();
    }

    public function updatedRenewalId(): void
    {
        $this->renewalId ??= '';
        $this->startAfresh();
    }

    public function updatedContractorId(): void
    {
        $this->contractorId ??= '';
        $this->startAfresh();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    /** Inactive workers out of the list again: unticked too. */
    public function updatedIncludeInactive(): void
    {
        $this->resetPage();
        if (! $this->includeInactive) {
            $this->workerIds = $this->selectableIds($this->workerIds);
        }
    }

    /** The workers' list for what is chosen now, with the amounts to offer and nothing left of the one before. */
    private function startAfresh(): void
    {
        $this->resetValidation();
        $this->resetPage();
        $this->reset('workerIds', 'search', 'includeInactive', 'workerAmounts', 'paidThrough', 'receiptId', 'eclabReceiptNo');
        unset($this->renewal, $this->contractor, $this->workers, $this->groups);

        $amount = PaymentRequest::defaultAmount($this->purpose);
        $this->amount = $amount !== null ? number_format($amount, 2, '.', '') : '';
        // Every worker of an outsource renewal, unless FOMEMA's of several contractors
        $this->ticks = self::ticksFor($this->groups, $this->kind === 'outsource' && ! $this->isForFomema());

        if ($this->kind === 'plks' && $this->purpose === 'lanjutan') {
            $this->workerAmounts = $this->lanjutanAmounts();
        }
    }

    /** @return array<int, string> what Immigration charge for each worker listed, by renewal worker ID; '' where SKIM can't tell */
    private function lanjutanAmounts(): array
    {
        $known = [];

        return $this->workers->mapWithKeys(function (PermitRenewalWorker $worker) use (&$known) {
            $specialPass = $worker->renewal->isSpecialPass();
            $key = $worker->nationality.'|'.$worker->renewal_year.'|'.(int) $specialPass;
            $known[$key] ??= (string) (($amount = PaymentRequest::lanjutanAmount($worker->nationality, $worker->renewal_year, $specialPass)) !== null ? number_format($amount, 2, '.', '') : '');

            return [$worker->id => $known[$key]];
        })->all();
    }

    public function isForFomema(): bool
    {
        return in_array($this->purpose, PaymentRequest::FOMEMA_PURPOSES, true);
    }

    /** Before there is a renewal, for a contractor's Normal workers. */
    public function isPlksFomema(): bool
    {
        return $this->kind === 'plks' && $this->isForFomema();
    }

    // ----- Workers of renewals: outsource, and PLKS Lanjutan and green cards -----

    /** The renewal chosen, still open. */
    #[Computed]
    public function renewal(): OutsourceRenewal|PermitRenewal|null
    {
        $renewal = (int) $this->renewalId ? $this->renewalsOpen()->find((int) $this->renewalId) : null;

        return $renewal instanceof OutsourceRenewal && ! $renewal->isOpen() ? null : $renewal;
    }

    /** @return Collection<int, OutsourceRenewal|PermitRenewal> up to RENEWAL_OPTIONS by workorder no., batch or contractor, the newest first, and the one chosen */
    #[Computed]
    public function renewalOptions(): Collection
    {
        $term = '%'.trim($this->renewalSearch).'%';
        $plks = $this->kind === 'plks';

        $options = $this->renewalsOpen()
            // Only those with a worker who waits for it
            ->when($plks, fn (Builder $query) => $query->whereIn('id', PermitRenewalWorker::waitingToBePaidFor($this->purpose)->select('permit_renewal_id')))
            ->when(trim($this->renewalSearch) !== '', fn (Builder $query) => $query->where(fn (Builder $q) => $q->where('workorder_no', 'like', $term)
                ->when($plks, fn (Builder $q) => $q->orWhereHas('contractor', fn (Builder $contractor) => $contractor->where('name', 'like', $term)->orWhere('clab_id', 'like', $term)),
                    fn (Builder $q) => $q->orWhere('arrival_batch_no', 'like', $term))))
            ->latest('submitted_at')->latest('id')->limit(self::RENEWAL_OPTIONS)->get();

        return $this->renewal && ! $options->contains('id', $this->renewal->id) ? $options->prepend($this->renewal) : $options;
    }

    private function renewalsOpen(): Builder
    {
        return $this->kind === 'plks' ? PermitRenewal::query()->inProgress()->with('contractor') : OutsourceRenewal::query()->inProgress();
    }

    /** @return Collection<int, OutsourceRenewalWorker|PermitRenewalWorker> the renewals' workers who can be on a request for the purpose chosen */
    #[Computed]
    public function workers(): Collection
    {
        return match (true) {
            $this->isPlksFomema() => collect(),
            $this->kind === 'plks' => PermitRenewalWorker::waitingToBePaidFor($this->purpose)
                ->when($this->renewal, fn (Builder $query) => $query->where('permit_renewal_id', $this->renewal->id))
                ->with('renewal.contractor', 'paymentRequests')->orderBy('name')->orderBy('id')->get()
                ->filter(fn (PermitRenewalWorker $worker) => $worker->canBeInPaymentFor($this->purpose))->values(),
            $this->renewal !== null => $this->outsourceWorkers()->filter(fn (OutsourceRenewalWorker $worker) => $worker->canBeInPaymentFor($this->purpose))->values(),
            default => collect(),
        };
    }

    /** @return array<string, array{name: string, workers: Collection<int, OutsourceRenewalWorker|PermitRenewalWorker>}> */
    #[Computed]
    public function groups(): array
    {
        return self::byContractor($this->workers);
    }

    /** An outsource FOMEMA checkup: the workers still before FWCMS, on no request, left out as not registered on FOMEMA yet. */
    #[Computed]
    public function unregistered(): int
    {
        if ($this->kind !== 'outsource' || $this->purpose !== 'fomema' || ! $this->renewal) {
            return 0;
        }

        return $this->outsourceWorkers()
            ->filter(fn (OutsourceRenewalWorker $w) => $w->isBeforeFwcms() && $w->fomema_registered_at === null && ! $w->hasPaymentFor('fomema'))->count();
    }

    /** @return Collection<int, OutsourceRenewalWorker> */
    private function outsourceWorkers(): Collection
    {
        return $this->renewal->loadMissing('workers.paymentRequests', 'workers.labourWorker.contractor', 'workers.contractor')->workers;
    }

    // ----- PLKS FOMEMA: a contractor's Normal workers, once it has paid -----

    /** Contractors with Normal workers, active or not. */
    #[Computed]
    public function contractorOptions(): EloquentCollection
    {
        return $this->contractorOptionsFor(
            Contractor::query()->whereIn('contractors.id', Worker::where('type', 'normal')->select('contractor_id')),
            $this->contractorSearch, (string) $this->contractorId);
    }

    #[Computed]
    public function contractor(): ?Contractor
    {
        return (int) $this->contractorId ? Contractor::find((int) $this->contractorId) : null;
    }

    /** @return Builder<Worker> the contractor's Normal workers: the active ones, and the inactive ones when asked */
    private function normalWorkers(): Builder
    {
        return Worker::query()->where('type', 'normal')->where('contractor_id', $this->contractor?->id)
            ->when(! $this->includeInactive, fn (Builder $query) => $query->where('status', 'active'));
    }

    /** The workers to choose from, a page at a time: active first, then the most urgent permit (no permit date on record: last). */
    #[Computed]
    public function normalWorkersPage(): LengthAwarePaginator
    {
        $term = '%'.trim($this->search).'%';

        return $this->normalWorkers()
            ->when(trim($this->search) !== '', fn (Builder $query) => $query->where(fn (Builder $q) => $q->where('name', 'like', $term)
                ->orWhere('passport_no', 'like', $term)->orWhere('permit_no', 'like', $term)))
            ->orderByRaw("status <> 'active'")->orderByRaw('permit_expires_at is null')->orderBy('permit_expires_at')->orderBy('name')->orderBy('id')
            ->paginate(self::WORKERS_PER_PAGE);
    }

    /** @return Collection<int, PaymentRequest> the requests for the purpose that the workers on this page are on, by worker ID (PaymentRequest::latestFomemaFor) */
    #[Computed]
    public function earlierRequests(): Collection
    {
        return PaymentRequest::latestFomemaFor($this->purpose, $this->normalWorkersPage->getCollection()->pluck('id'));
    }

    /** @return Collection<int, Receipt> what the contractor paid CLAB for FOMEMA and isn't used up */
    #[Computed]
    public function receipts(): Collection
    {
        return $this->contractor ? PaymentRequest::fomemaReceipts($this->purpose, $this->contractor->id) : collect();
    }

    /** The other requests on the e-CLAB receipt no. typed: SKIM can't tell how many workers it covers, so staff check. */
    #[Computed]
    public function eclabReceiptUses(): Collection
    {
        $no = trim($this->eclabReceiptNo);

        return $this->paidThrough !== 'eclab' || $no === '' ? collect()
            : PaymentRequest::where('eclab_receipt_no', $no)->where('purpose', $this->purpose)->whereNotIn('status', PaymentRequest::DROPPED_STAGES)->orderBy('id')->get();
    }

    /**
     * Those of $ids that can be ticked still.
     *
     * @param  list<int|string>  $ids
     * @return list<string>
     */
    private function selectableIds(array $ids): array
    {
        if (! $this->contractor || $ids === []) {
            return [];
        }
        $can = $this->normalWorkers()->whereKey(array_map('intval', $ids))
            ->whereIn('id', PaymentRequest::fomemaWorkers($this->purpose, $this->contractor->id)->select('workers.id'))->pluck('id')->flip();

        return array_values(array_filter(array_map('strval', $ids), fn (string $id) => isset($can[(int) $id])));
    }

    // ----- The requests -----

    /** @return list<string> the IDs ticked: Labour worker IDs for a PLKS FOMEMA request, else renewal worker IDs */
    public function picked(): array
    {
        return $this->isPlksFomema() ? array_values(array_unique(array_map('strval', $this->workerIds))) : $this->tickedIds();
    }

    public function amountsVary(): bool
    {
        return PaymentRequest::amountsVary($this->purpose, $this->kind);
    }

    /**
     * What the requests would be, as SKIM splits the workers ticked at RM 50,000 a request: each one's contractor (null for
     * more than one), workers, fee and total.
     *
     * @return list<array{contractor: ?string, count: int, fee: float, total: float}>
     */
    #[Computed]
    public function plan(): array
    {
        $amounts = $this->amounts();
        $fee = PaymentRequest::requestFee($this->purpose);
        $names = $this->isPlksFomema() ? null : $this->workers->mapWithKeys(fn (OutsourceRenewalWorker|PermitRenewalWorker $w) => [$w->id => $w->contractorName()]);

        return collect(PaymentRequest::split($amounts, $fee))->map(function (array $ids) use ($amounts, $fee, $names) {
            $contractors = $names === null ? collect([$this->contractor?->name]) : $names->only($ids)->unique();

            return [
                'contractor' => $contractors->count() === 1 ? $contractors->first() : null,
                'count' => count($ids),
                'fee' => $fee,
                'total' => round(array_sum(array_intersect_key($amounts, array_flip($ids))) + $fee, 2),
            ];
        })->all();
    }

    /**
     * @return array<int, float> each worker ticked, in the list's order => their amount: the set one, the one keyed in for
     *                           every worker, or their own; 0 for one not keyed in
     */
    private function amounts(): array
    {
        $picked = $this->picked();
        $set = PaymentRequest::setAmount($this->purpose);
        $ids = $this->isPlksFomema() ? $picked : $this->workers->pluck('id')->map(fn (int $id) => (string) $id)->intersect($picked)->all();

        return collect($ids)->mapWithKeys(fn (string $id) => [(int) $id => round((float) match (true) {
            $set !== null => $set,
            $this->amountsVary() => $this->workerAmounts[$id] ?? 0,
            default => $this->amount,
        }, 2)])->all();
    }

    public function submit()
    {
        $most = PaymentRequest::LIMIT - PaymentRequest::requestFee($this->purpose);
        $picked = $this->picked();
        $this->validate([
            'kind' => ['required', Rule::in(array_keys(PaymentRequest::KINDS))],
            'purpose' => ['required', Rule::in(array_keys(PaymentRequest::PURPOSES))],
            ...($this->isPlksFomema() ? $this->fomemaRules() : [
                'renewalId' => $this->kind === 'outsource' ? ['required', fn (string $attribute, mixed $value, Closure $fail) => $this->renewal ?: $fail('This renewal is no longer open. Choose another.')] : ['nullable'],
                ...$this->tickRules($this->workers),
            ]),
            'amount' => ! $this->amountsVary() && PaymentRequest::setAmount($this->purpose) === null ? ['required', 'numeric', 'gt:0', 'max:'.$most] : ['nullable'],
            ...($this->amountsVary() ? collect($picked)->mapWithKeys(fn (string $id) => ["workerAmounts.{$id}" => ['required', 'numeric', 'gt:0', 'max:'.$most]])->all() : []),
        ], [
            'renewalId.required' => 'Choose the renewal.',
            'contractorId.required' => 'Choose the contractor.',
            'workerIds.required' => 'Tick at least one worker.',
            'ticks.*.*.in' => 'A worker ticked is on another request since. Reload the page and try again.',
            'workerAmounts.*.required' => 'Key in their amount.',
            'receiptId.required' => 'Choose the receipt the contractor paid with.',
            'eclabReceiptNo.required' => 'Key in the e-CLAB receipt no.',
        ], ['amount' => 'amount a worker', 'workerAmounts.*' => 'amount', 'eclabReceiptNo' => 'e-CLAB receipt no.']);

        $by = auth()->user();
        $requests = match (true) {
            $this->isPlksFomema() => PaymentRequest::askForFomema($by, $this->purpose, $this->contractor, $this->amounts(),
                $this->paidThrough === 'receipt' ? $this->receipts->firstWhere('id', (int) $this->receiptId) : null,
                $this->paidThrough === 'eclab' ? $this->eclabReceiptNo : null),
            $this->kind === 'plks' => PermitRenewal::requestPayment($by, $this->purpose, $this->amounts()),
            default => $this->renewal->requestPayment($by, $this->purpose, $this->amounts()),
        };

        session()->flash('toast', $requests->count() === 1
            ? "Payment request {$requests->first()->reference_no} ({$requests->first()->amountLabel()}) sent for approval."
            : "{$requests->count()} payment requests sent for approval, as one is at most RM ".number_format(PaymentRequest::LIMIT).': '.$requests->pluck('reference_no')->join(', ', ' and ').'.');

        return $this->redirect($requests->count() === 1 ? route('payment-requests.show', $requests->first()) : route('payment-requests.index'), navigate: true);
    }

    /**
     * A PLKS FOMEMA request: the contractor, its workers still free to be on one, and what it paid for them.
     *
     * @return array<string, list<mixed>>
     */
    private function fomemaRules(): array
    {
        return [
            'contractorId' => ['required', fn (string $attribute, mixed $value, Closure $fail) => $this->contractor ?: $fail('Choose the contractor.')],
            'workerIds' => ['required', 'array', fn (string $attribute, mixed $value, Closure $fail) => count($this->selectableIds($this->workerIds)) === count($this->workerIds)
                ?: $fail('A worker ticked is on another request since. Reload the page and try again.')],
            'workerAmounts' => ['array', fn (string $attribute, mixed $value, Closure $fail) => ($names = $this->withoutAmount())->isEmpty()
                ?: $fail('Key in the amount of '.$names->join(', ', ' and ').'.')],
            'paidThrough' => ['required', Rule::in(array_keys(self::PAID_THROUGH))],
            'receiptId' => $this->paidThrough !== 'receipt' ? ['nullable'] : ['required', function (string $attribute, mixed $value, Closure $fail) {
                $receipt = $this->receipts->firstWhere('id', (int) $value);
                $problem = $receipt && $this->contractor ? PaymentRequest::receiptProblem($receipt, $this->purpose, $this->contractor, $this->amounts()) : 'Choose the receipt the contractor paid with.';
                if ($problem) {
                    $fail($problem);
                }
            }],
            'eclabReceiptNo' => $this->paidThrough !== 'eclab' ? ['nullable'] : ['required', 'string', 'max:50'],
        ];
    }

    /** @return Collection<int, string> the names of the workers ticked for an appeal with no amount yet, on any page of the list */
    private function withoutAmount(): Collection
    {
        $ids = $this->amountsVary() ? array_keys(array_filter($this->amounts(), fn (float $amount) => $amount <= 0)) : [];

        return $ids === [] ? collect() : Worker::whereKey($ids)->orderBy('name')->pluck('name');
    }

    public function render(): View
    {
        return view('livewire.payment-requests.create');
    }
}
