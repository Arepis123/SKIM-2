<?php

namespace App\Livewire\Contractors;

use App\Livewire\Concerns\ArrangesColumns;
use App\Livewire\Concerns\ExportsList;
use App\Livewire\Concerns\SavesViews;
use App\Models\Contractor;
use App\Support\Lists\ContractorList;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Contractor > All contractors. The gear menu exports the list in the queue, or lets each user pick and arrange its
 * columns (ContractorList has the list's rules and columns).
 */
#[Layout('layouts.app')]
#[Title('Contractors')]
class Index extends Component
{
    use ArrangesColumns, ExportsList, SavesViews, WithPagination;

    /** Filters in the "Filters" popover (counted on its badge). */
    private const ADVANCED_FILTERS = ['membership', 'cidb', 'state', 'grade', 'expiring'];

    /** Everything a saved view remembers. */
    private const VIEW_FIELDS = ['search', 'status', 'membership', 'cidb', 'state', 'grade', 'expiring'];

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $status = '';

    #[Url(except: '')]
    public string $membership = '';

    /** CIDB membership, a key of Contractor::CIDB_STATUSES (by its expiry date). */
    #[Url(except: '')]
    public string $cidb = '';

    #[Url(except: '')]
    public string $state = '';

    #[Url(except: '')]
    public string $grade = '';

    #[Url(except: false)]
    public bool $expiring = false;

    #[Url(except: 'registered_at')]
    public string $sortBy = 'registered_at';

    #[Url(except: 'desc')]
    public string $sortDirection = 'desc';

    public function updated(string $property): void
    {
        if (in_array($property, self::VIEW_FIELDS, true)) {
            $this->resetPage();
        }
    }

    public function sort(string $column): void
    {
        if (! array_key_exists($column, ContractorList::SORTABLE)) {
            return;
        }

        if ($this->sortBy === $column) {
            $this->sortDirection = $this->sortDirection === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sortBy = $column;
            $this->sortDirection = 'asc';
        }

        $this->resetPage();
    }

    public function removeFilter(string $filter): void
    {
        if (in_array($filter, self::VIEW_FIELDS, true)) {
            $this->reset($filter);
            $this->resetPage();
        }
    }

    public function clearFilters(): void
    {
        $this->reset(...self::VIEW_FIELDS);
        $this->resetPage();
    }

    public function hasFilters(): bool
    {
        return $this->currentViewFilters() !== $this->defaultFilters();
    }

    public function advancedFilterCount(): int
    {
        return collect(self::ADVANCED_FILTERS)->filter(fn ($f) => (bool) $this->{$f})->count();
    }

    /** Chips shown under the filter bar: filter => label. */
    public function activeChips(): array
    {
        return array_filter([
            'status' => isset(Contractor::STATUSES[$this->status]) ? 'Status: '.Contractor::STATUSES[$this->status]['label'] : null,
            'membership' => isset(Contractor::MEMBERSHIP_STATUSES[$this->membership]) ? 'CLAB membership: '.Contractor::MEMBERSHIP_STATUSES[$this->membership]['label'] : null,
            'cidb' => isset(Contractor::CIDB_STATUSES[$this->cidb]) ? 'CIDB membership: '.Contractor::CIDB_STATUSES[$this->cidb]['label'] : null,
            'state' => $this->state !== '' ? 'HQ: '.$this->state : null,
            'grade' => $this->grade !== '' ? 'CIDB: '.$this->grade : null,
            'expiring' => $this->expiring ? 'Expiring within 60 days' : null,
        ]);
    }

    #[Computed]
    public function contractors(): LengthAwarePaginator
    {
        return ContractorList::query($this->listFilters(), auth()->user())->with(ContractorList::relations($this->shownColumns))->paginate(10);
    }

    #[Computed]
    public function states(): array
    {
        return Contractor::query()->distinct()->orderBy('state')->pluck('state')->all();
    }

    #[Computed]
    public function grades(): array
    {
        return Contractor::query()->distinct()->orderBy('cidb_grade')->pluck('cidb_grade')->all();
    }

    #[Computed]
    public function membershipCounts(): array
    {
        return Contractor::query()->selectRaw('membership_status, count(*) as total')->groupBy('membership_status')->pluck('total', 'membership_status')->all();
    }

    /** @return array<string, int> contractors by CIDB membership, for the filter's options */
    #[Computed]
    public function cidbCounts(): array
    {
        return collect(Contractor::CIDB_STATUSES)->map(fn (array $status, string $key): int => Contractor::cidbStatus($key)->count())->all();
    }

    #[Computed]
    public function statusCounts(): array
    {
        return Contractor::query()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status')->all();
    }

    /** @return list<string> */
    protected function savedViewFields(): array
    {
        return self::VIEW_FIELDS;
    }

    private function defaultFilters(): array
    {
        return ['search' => '', 'status' => '', 'membership' => '', 'cidb' => '', 'state' => '', 'grade' => '', 'expiring' => false];
    }

    // ----- Gear menu: Export and Edit columns -----

    protected function listDefinition(): string
    {
        return ContractorList::class;
    }

    /** @return array{search: string, status: string, membership: string, cidb: string, state: string, grade: string, expiring: bool, sortBy: string, sortDirection: string} */
    protected function listFilters(): array
    {
        return [...$this->only(self::VIEW_FIELDS), 'sortBy' => $this->sortBy, 'sortDirection' => $this->sortDirection];
    }

    public function render()
    {
        return view('livewire.contractors.index');
    }
}
