<?php

namespace App\Livewire\OutsourceRenewals;

use App\Models\ArrivalBatch;
use App\Models\OutsourceRenewal;
use App\Models\Worker;
use Flux\Flux;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithoutUrlPagination;
use Livewire\WithPagination;

/**
 * New outsource renewal: Extension pick an arrival batch, and its outsource workers not in an open renewal are listed,
 * those whose permits end within OutsourceRenewal::DUE_WITHIN_MONTHS ticked. Searching lists every outsource worker who
 * can be renewed, so one from another batch can join. Inactive workers are listed when asked. One renewal holds one
 * nationality: workers of two are saved, once staff confirm, as one draft each. Opened with ?batch=N from the dashboard.
 */
#[Layout('layouts.app')]
#[Title('New Outsource Renewal')]
class Create extends Component
{
    use WithoutUrlPagination, WithPagination;

    private const WORKERS_PER_PAGE = 25;

    /** The arrival batch no., or '' for none. */
    public string $batchNo = '';

    public string $openedAt = '';

    /** @var list<string> selected worker IDs */
    public array $workerIds = [];

    /** Searches every outsource worker who can be renewed, any batch. */
    public string $search = '';

    public bool $includeInactive = false;

    public function mount(): void
    {
        $this->openedAt = today()->toDateString();

        if ($batch = ArrivalBatch::where('no', (int) request()->query('batch'))->first()) {
            $this->chooseBatch((string) $batch->no);
        }
    }

    public function updatedBatchNo(): void
    {
        $this->chooseBatch((string) $this->batchNo);
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    /** Inactive workers out of the list again: out of the selection too. */
    public function updatedIncludeInactive(): void
    {
        $this->resetPage();
        if (! $this->includeInactive) {
            $this->workerIds = OutsourceRenewal::eligibleWorkers()->whereKey(array_map('intval', $this->workerIds))->pluck('workers.id')->map(fn ($id) => (string) $id)->all();
        }
    }

    /** Another batch: its workers due now are ticked. */
    private function chooseBatch(string $no): void
    {
        $this->batchNo = $no;
        $this->reset('search');
        $this->resetPage();
        unset($this->batch);

        $this->workerIds = $this->batch
            ? $this->batchWorkers()->get()->filter(fn (Worker $worker) => OutsourceRenewal::isDue($worker))->pluck('id')->map(fn ($id) => (string) $id)->values()->all()
            : [];
    }

    #[Computed]
    public function batch(): ?ArrivalBatch
    {
        return $this->batchNo !== '' ? ArrivalBatch::where('no', (int) $this->batchNo)->first() : null;
    }

    /**
     * Arrival batches with workers who can be renewed: how many, how many due now, and when their permits end first.
     * Those due soonest first.
     *
     * @return Collection<int, object{no: int, entered_on: string, workers: int, due: int, ends_on: ?string}>
     */
    #[Computed]
    public function batchOptions(): Collection
    {
        return OutsourceRenewal::eligibleWorkers($this->includeInactive)->whereNotNull('workers.arrival_batch_no')
            ->join('arrival_batches', 'arrival_batches.no', '=', 'workers.arrival_batch_no')
            ->selectRaw('arrival_batches.no, arrival_batches.entered_on, count(*) as workers, min(workers.permit_expires_at) as ends_on')
            ->selectRaw('sum(case when workers.permit_expires_at is null or workers.permit_expires_at <= ? then 1 else 0 end) as due', [OutsourceRenewal::dueBy()->toDateString()])
            ->groupBy('arrival_batches.no', 'arrival_batches.entered_on')
            ->orderByRaw('sum(case when workers.permit_expires_at is null or workers.permit_expires_at <= ? then 1 else 0 end) = 0', [OutsourceRenewal::dueBy()->toDateString()])
            ->orderByRaw('min(workers.permit_expires_at)')->orderBy('arrival_batches.no')
            ->toBase()->get();
    }

    /** The batch's workers who can be renewed. */
    private function batchWorkers(): Builder
    {
        return OutsourceRenewal::eligibleWorkers($this->includeInactive)->where('workers.arrival_batch_no', $this->batch?->no);
    }

    /**
     * The workers to choose from, a page at a time: the batch's, or with a search, any outsource worker's who can be
     * renewed. The most urgent permit first.
     */
    #[Computed]
    public function workers(): LengthAwarePaginator
    {
        $term = trim($this->search);

        if ($term === '' && ! $this->batch) {
            return new LengthAwarePaginator([], 0, self::WORKERS_PER_PAGE);
        }

        return ($term !== '' ? OutsourceRenewal::eligibleWorkers($this->includeInactive) : $this->batchWorkers())
            ->with('contractor')
            ->when($term !== '', fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->where('workers.name', 'like', "%{$term}%")
                ->orWhere('workers.passport_no', 'like', "%{$term}%")
                ->orWhere('workers.permit_no', 'like', "%{$term}%")))
            ->orderByRaw("workers.status <> 'active'")->orderByRaw('workers.permit_expires_at is null')->orderBy('workers.permit_expires_at')->orderBy('workers.name')->orderBy('workers.id')
            ->paginate(self::WORKERS_PER_PAGE);
    }

    /**
     * The workers picked, by nationality: one renewal each.
     *
     * @return Collection<string, Collection<int, Worker>>
     */
    #[Computed]
    public function renewalsToOpen(): Collection
    {
        return Worker::whereKey(array_map('intval', $this->workerIds))->orderBy('name')->get()->groupBy('nationality');
    }

    /** The picked workers from other batches than the one chosen. */
    #[Computed]
    public function fromOtherBatches(): int
    {
        return $this->renewalsToOpen->flatten(1)->filter(fn (Worker $worker) => $worker->arrival_batch_no !== $this->batch?->no)->count();
    }

    /** Saved as a draft; workers of more than one nationality as one draft each, once staff confirm ($split). */
    public function submit(bool $split = false)
    {
        $ids = array_values(array_unique(array_map('intval', $this->workerIds)));

        $this->validate([
            'batchNo' => ['nullable', 'integer', 'exists:arrival_batches,no'],
            'openedAt' => ['required', 'date', 'before_or_equal:today'],
            'workerIds' => ['required', 'array', 'min:1', function (string $attribute, mixed $value, \Closure $fail) use ($ids) {
                if (OutsourceRenewal::eligibleWorkers(true)->whereKey($ids)->count() !== count($ids)) {
                    $fail('One of the selected workers can no longer be in this renewal. Check the list and try again.');
                }
            }],
        ], ['workerIds.required' => 'Select at least one worker.'], ['batchNo' => 'arrival batch', 'openedAt' => 'date opened']);

        $groups = $this->renewalsToOpen;
        if ($groups->count() > 1 && ! $split) {
            Flux::modal('outsource-split')->show();

            return null;
        }

        $renewals = OutsourceRenewal::open(auth()->user(), Carbon::parse($this->openedAt), $this->batch?->no, $groups->flatten(1));

        if ($renewals->count() > 1) {
            session()->flash('toast', "Opened {$renewals->count()} drafts, one for each nationality: ".$renewals->pluck('workorder_no')->join(', ', ' and ').'.');

            return $this->redirect(route('outsource-renewals.index', ['stage' => 'draft']), navigate: true);
        }

        $renewal = $renewals->first();
        session()->flash('toast', "Outsource renewal {$renewal->workorder_no} opened as a draft with {$renewal->workers_count} ".str('worker')->plural($renewal->workers_count).'.');

        return $this->redirect(route('outsource-renewals.show', $renewal), navigate: true);
    }

    public function render()
    {
        return view('livewire.outsource-renewals.create');
    }
}
