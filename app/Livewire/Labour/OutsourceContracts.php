<?php

namespace App\Livewire\Labour;

use App\Livewire\Concerns\ViewOnlyInModule;
use App\Models\OutsourceRenewal;
use App\Support\OutsourceContract;
use App\Support\PlacementContracts;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Labour > Outsource Contracts: every outsource worker with a contractor, or about to go to one, by where CLAB's contract
 * placing them stands (PlacementContracts): none yet, a new one to make since their renewal, ended, made and waiting for
 * the handover, or running. Staff tick workers without one, pick the start date and the length, and SKIM makes the
 * contracts, each as its VDR batch, local transfer or renewal would, to print for both parties to sign. A worker's
 * contract is made here only by those who may change that module too.
 */
#[Layout('layouts.app')]
#[Title('Outsource Contracts')]
class OutsourceContracts extends Component implements ViewOnlyInModule
{
    use WithPagination;

    private const PER_PAGE = 25;

    private const SORTABLE = ['name', 'contractor', 'since', 'ends_at'];

    /** A PlacementContracts::STATUSES key. */
    #[Url(except: 'none')]
    public string $tab = 'none';

    /** Worker, passport no., contractor, or the no. of the VDR batch, local transfer or renewal. */
    #[Url(except: '')]
    public string $search = '';

    #[Url(as: 'contractor', except: '')]
    public string $contractorId = '';

    /** A SORTABLE column, or '' for the tab's own order: by contractor, or by when the contract ends. */
    #[Url(except: '')]
    public string $sortBy = '';

    #[Url(except: 'asc')]
    public string $sortDirection = 'asc';

    /** @var list<string> the workers ticked (PlacementContracts::key()) */
    public array $picked = [];

    public string $startsOn = '';

    public string $months = '';

    /** @var list<array{contractor: string, workers: int, url: string}> the contracts just made, to print */
    public array $made = [];

    /** @var list<string> as the page last had it: see tickWholeTransfers() */
    private array $pickedBefore = [];

    public function viewOnlyModule(): string
    {
        return 'labour';
    }

    public function viewOnlyActions(): array
    {
        return ['sort', 'clearFilters', 'gotoPage', 'nextPage', 'previousPage', 'setPage'];
    }

    public function viewOnlyProperties(): array
    {
        return ['tab', 'search', 'contractorId'];
    }

    public function mount(): void
    {
        $this->tab = isset(PlacementContracts::STATUSES[$this->tab]) ? $this->tab : 'none';
        $this->startsOn = today()->toDateString();
        $this->months = (string) OutsourceContract::MONTHS;
    }

    public function hydrate(): void
    {
        $this->pickedBefore = $this->picked;
    }

    public function updatedTab(): void
    {
        $this->tab = isset(PlacementContracts::STATUSES[$this->tab]) ? $this->tab : 'none';
        $this->reset('contractorId', 'picked', 'sortBy', 'sortDirection');
        $this->resetPage();
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'contractorId'], true)) {
            $this->resetPage();
        }
    }

    public function sort(string $column): void
    {
        if (! in_array($column, self::SORTABLE, true)) {
            return;
        }
        $this->sortDirection = $this->sortedBy() === $column && $this->sortDirection === 'asc' ? 'desc' : 'asc';
        $this->sortBy = $column;
        $this->resetPage();
    }

    /** The column the list is sorted by: the one chosen, or the tab's own. */
    public function sortedBy(): string
    {
        return in_array($this->sortBy, self::SORTABLE, true) ? $this->sortBy
            : (in_array($this->tab, ['ended', 'running'], true) ? 'ends_at' : 'contractor');
    }

    public function clearFilters(): void
    {
        $this->reset('search', 'contractorId');
        $this->resetPage();
    }

    public function hasFilters(): bool
    {
        return trim($this->search) !== '' || $this->contractorId !== '';
    }

    /** @return array<string, int> how many workers each tab has */
    #[Computed]
    public function counts(): array
    {
        return PlacementContracts::counts();
    }

    /** @return Collection<int, object{id: int, name: string, workers: int}> the contractors of the tab's workers */
    #[Computed]
    public function contractors(): Collection
    {
        return PlacementContracts::rows()->where('status', $this->tab)
            ->selectRaw('contractor_id as id, contractor as name, count(*) as workers')
            ->groupBy('contractor_id', 'contractor')->orderBy('contractor')->get();
    }

    /** The tab's workers the search and the contractor leave. */
    private function found(): Builder
    {
        $term = '%'.trim($this->search).'%';

        return PlacementContracts::rows()->where('status', $this->tab)
            ->when($this->contractorId !== '', fn (Builder $q) => $q->where('contractor_id', (int) $this->contractorId))
            ->when(trim($this->search) !== '', fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->where('name', 'like', $term)->orWhere('passport_no', 'like', $term)->orWhere('contractor', 'like', $term)->orWhere('reference', 'like', $term)));
    }

    #[Computed]
    public function rows(): LengthAwarePaginator
    {
        $direction = $this->sortDirection === 'desc' ? 'desc' : 'asc';
        // One waiting for the handover has no end yet: its planned start instead
        $column = $this->sortedBy() === 'ends_at' && $this->tab === 'planned' ? 'starts_at' : $this->sortedBy();
        $rows = $this->found()->orderBy($column, $direction)->orderBy('contractor')->orderBy('name')->orderBy('kind')->orderBy('source_id')->paginate(self::PER_PAGE);
        PlacementContracts::withRecords($rows->getCollection());

        return $rows;
    }

    /** @return list<int> workers in an open renewal: their new contract usually waits for it */
    #[Computed]
    public function inRenewal(): array
    {
        return OutsourceRenewal::workerIdsInOpenRenewals();
    }

    /** Whether the user may make $row's contract: it is made in the row's module (PlacementContracts::KINDS), and here. */
    public function canMake(object $row): bool
    {
        return in_array($row->status, PlacementContracts::TO_MAKE, true) && auth()->user()->canEdit('labour')
            && auth()->user()->canEdit(PlacementContracts::KINDS[$row->kind]);
    }

    // ----- Making contracts -----

    /** Tick every worker found, on all pages. */
    public function pickAll(): void
    {
        $this->picked = $this->found()->get(['kind', 'source_id', 'status'])->filter($this->canMake(...))->map(PlacementContracts::key(...))->values()->all();
    }

    public function clearPicked(): void
    {
        $this->picked = [];
        $this->pickedBefore = [];
    }

    /**
     * The workers ticked whose contract is still to make, and the user may make, by contractor.
     *
     * @return Collection<int, object>
     */
    #[Computed]
    public function pickedRows(): Collection
    {
        return PlacementContracts::withRecords(PlacementContracts::toMake($this->picked)->filter($this->canMake(...))->values());
    }

    /** The ticked worker who can start on a contract last, and so the first day the contracts may start; null if any day will do. */
    #[Computed]
    public function lastToStart(): ?object
    {
        return $this->pickedRows->filter(fn (object $row): bool => PlacementContracts::earliestStart($row) !== null)
            ->sortByDesc(fn (object $row): int => PlacementContracts::earliestStart($row)->getTimestamp())->first();
    }

    public function earliestStart(): ?Carbon
    {
        return $this->lastToStart ? PlacementContracts::earliestStart($this->lastToStart) : null;
    }

    /** The last day of the contracts as chosen, or null while the date or the length isn't valid. */
    #[Computed]
    public function contractEnd(): ?Carbon
    {
        $startsOn = $this->startDate();
        $months = (int) $this->months;

        return $startsOn && $months >= 1 && $months <= OutsourceContract::MAX_MONTHS ? OutsourceContract::end($startsOn, $months) : null;
    }

    public function startDate(): ?Carbon
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->startsOn) ? rescue(fn () => Carbon::parse($this->startsOn), null, false) : null;
    }

    /** Open the window, starting today, or on the first day every ticked worker can start. */
    public function startMaking(): void
    {
        $this->tickWholeTransfers();
        if ($this->pickedRows->isEmpty()) {
            $this->clearPicked();
            Flux::toast(variant: 'warning', text: 'Tick at least one worker with no contract yet.');

            return;
        }
        $this->picked = $this->pickedRows->map(PlacementContracts::key(...))->all();
        $this->resetValidation();
        $this->startsOn = max(today(), $this->earliestStart() ?? today())->toDateString();
        $this->months = (string) OutsourceContract::MONTHS;
        Flux::modal('make-contracts')->show();
    }

    public function make(): void
    {
        $rows = $this->pickedRows;
        $earliest = $this->earliestStart();

        $this->validate([
            'picked' => ['required', 'array', function (string $attribute, mixed $value, \Closure $fail) use ($rows): void {
                if ($rows->count() !== count(array_unique($this->picked))) {
                    $fail('One of the workers has a contract made already, or can no longer have one. Close this, check the list and try again.');
                }
            }],
            'startsOn' => ['required', 'date', ...($earliest ? ['after_or_equal:'.$earliest->toDateString()] : []),
                'before_or_equal:'.today()->addDays(PlacementContracts::STARTS_WITHIN_DAYS)->toDateString()],
            'months' => ['required', 'integer', 'min:1', 'max:'.OutsourceContract::MAX_MONTHS],
        ], [
            'picked.required' => 'Tick at least one worker.',
            'startsOn.after_or_equal' => "{$this->lastToStart?->name} can't start before {$earliest?->format('d M Y')}. Pick a later date or leave them out.",
            'startsOn.before_or_equal' => 'The contract must start within '.PlacementContracts::STARTS_WITHIN_DAYS.' days.',
            'months.max' => 'A contract runs '.OutsourceContract::MAX_MONTHS.' months at most.',
        ], ['startsOn' => 'start date', 'months' => 'contract length']);

        $startsOn = Carbon::parse($this->startsOn);
        $end = OutsourceContract::end($startsOn, (int) $this->months);
        if ($end->lt(today())) {
            $this->addError('startsOn', "The contract would have ended already, on {$end->format('d M Y')}.");

            return;
        }
        if ($problem = PlacementContracts::limitProblem($rows, $end)) {
            $this->addError('months', $problem);

            return;
        }

        $this->made = PlacementContracts::make(auth()->user(), $startsOn, (int) $this->months, $this->picked);
        $this->clearPicked();
        $this->resetPage();
        unset($this->rows, $this->counts, $this->contractors, $this->pickedRows, $this->lastToStart);
        Flux::modal('make-contracts')->close();

        $workers = array_sum(array_column($this->made, 'workers'));
        Flux::toast(variant: 'success', text: count($this->made) === 1
            ? "Contract made for {$workers} ".str('worker')->plural($workers).'. Print it for both parties to sign.'
            : count($this->made)." contracts made for {$workers} workers. Print them for both parties to sign.");
    }

    /** A local transfer has one contract: ticking or unticking one of its workers does the rest of them too. */
    private function tickWholeTransfers(): void
    {
        $isTransfer = fn (string $key): bool => str_starts_with($key, 'transfer-');
        $added = array_filter(array_diff($this->picked, $this->pickedBefore), $isTransfer);
        $removed = array_filter(array_diff($this->pickedBefore, $this->picked), $isTransfer);
        $this->pickedBefore = $this->picked;
        if ($added === [] && $removed === []) {
            return;
        }

        $transfers = PlacementContracts::rows()->where('kind', 'transfer')->get(['kind', 'source_id', 'parent_id'])
            ->groupBy('parent_id')->map(fn (Collection $rows): array => $rows->map(PlacementContracts::key(...))->all());
        $wholeOf = fn (array $keys): array => $transfers->filter(fn (array $whole): bool => array_intersect($whole, $keys) !== [])->flatten()->all();

        $this->picked = array_values(array_diff(array_unique([...$this->picked, ...$wholeOf($added)]), $wholeOf($removed)));
        $this->pickedBefore = $this->picked;
        unset($this->pickedRows, $this->lastToStart);
    }

    public function render(): View
    {
        $this->tickWholeTransfers();

        return view('livewire.labour.outsource-contracts');
    }
}
