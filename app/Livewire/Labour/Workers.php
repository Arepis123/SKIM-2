<?php

namespace App\Livewire\Labour;

use App\Livewire\Concerns\ArrangesColumns;
use App\Livewire\Concerns\ExportsList;
use App\Livewire\Concerns\SavesViews;
use App\Models\Worker;
use App\Support\Lists\WorkerList;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Labour > All labours: every foreign worker on record with CLAB, across all contractors. The gear menu exports the list
 * in the queue, or lets each user pick and arrange its columns (WorkerList has the list's rules and columns).
 */
#[Layout('layouts.app')]
#[Title('All Labours')]
class Workers extends Component
{
    use ArrangesColumns, ExportsList, SavesViews, WithPagination;

    /** Filters in the "Filters" popover (counted on its badge). */
    private const ADVANCED_FILTERS = ['substatus', 'type', 'nationality', 'passport', 'limit', 'expiring', 'reportDue', 'added', 'clab'];

    private const FILTERS = ['search', 'status', 'substatus', 'type', 'nationality', 'passport', 'limit', 'expiring', 'reportDue', 'added', 'clab'];

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $status = '';

    #[Url(except: '')]
    public string $substatus = '';

    #[Url(except: '')]
    public string $type = '';

    #[Url(except: '')]
    public string $nationality = '';

    /** A Worker::PASSPORT_EXPIRY band (the Labour dashboard links here). */
    #[Url(except: '')]
    public string $passport = '';

    /** A Worker::WORK_LIMIT tone: past the 13-year limit, or reaching it within 12 months. */
    #[Url(except: '')]
    public string $limit = '';

    #[Url(except: false)]
    public bool $expiring = false;

    /** Still active two months after the permit expired: CLAB lodges a police report for them (export the list for it). */
    #[Url(as: 'report_due', except: false)]
    public bool $reportDue = false;

    /** Only workers CLAB holds (returned, waiting for a new contractor). */
    #[Url(except: false)]
    public bool $clab = false;

    /** Only records added since the first of this month (the Labour dashboard links here). */
    #[Url(except: false)]
    public bool $added = false;

    #[Url(except: 'name')]
    public string $sortBy = 'name';

    #[Url(except: 'asc')]
    public string $sortDirection = 'asc';

    public function updated(string $property): void
    {
        if (in_array($property, self::FILTERS, true)) {
            $this->resetPage();
        }
    }

    public function sort(string $column): void
    {
        if (! array_key_exists($column, WorkerList::SORTABLE)) {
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
        if (in_array($filter, self::FILTERS, true)) {
            $this->reset($filter);
            $this->resetPage();
        }
    }

    public function clearFilters(): void
    {
        $this->reset(...self::FILTERS);
        $this->resetPage();
    }

    /** @return list<string> */
    protected function savedViewFields(): array
    {
        return self::FILTERS;
    }

    public function hasFilters(): bool
    {
        return $this->search !== '' || $this->status !== '' || $this->advancedFilterCount() > 0;
    }

    public function advancedFilterCount(): int
    {
        return collect(self::ADVANCED_FILTERS)->filter(fn ($f) => (bool) $this->{$f})->count();
    }

    /** Chips shown under the filter bar: filter => label. */
    public function activeChips(): array
    {
        return array_filter([
            'status' => isset(Worker::STATUSES[$this->status]) ? 'Status: '.Worker::STATUSES[$this->status]['label'] : null,
            'substatus' => $this->substatus !== '' ? 'Substatus: '.$this->substatus : null,
            'type' => isset(Worker::TYPES[$this->type]) ? 'Type: '.Worker::TYPES[$this->type] : null,
            'nationality' => $this->nationality !== '' ? 'Nationality: '.$this->nationality : null,
            'passport' => isset(Worker::PASSPORT_EXPIRY[$this->passport]) ? 'Passport expires: '.Worker::PASSPORT_EXPIRY[$this->passport]['label'] : null,
            'limit' => isset(Worker::WORK_LIMIT[$this->limit]) ? '13-year limit: '.Worker::WORK_LIMIT[$this->limit]['label'] : null,
            'expiring' => $this->expiring ? 'Permit or passport expiring within 60 days' : null,
            'reportDue' => $this->reportDue ? 'Police report due' : null,
            'added' => $this->added ? 'Added this month' : null,
            'clab' => $this->clab ? 'Held by CLAB' : null,
        ]);
    }

    /** One page of workers: the page's ids are found first, then only those workers are loaded. */
    #[Computed]
    public function workers(): LengthAwarePaginator
    {
        $page = WorkerList::query($this->listFilters(), auth()->user())->paginate(10, [WorkerList::ID]);
        $workers = WorkerList::load($page->pluck('id'), $this->shownColumns);

        return $page->through(fn (Worker $row) => $workers[$row->id]);
    }

    #[Computed]
    public function statusCounts(): array
    {
        return Worker::query()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status')->all();
    }

    #[Computed]
    public function nationalities(): array
    {
        return Worker::query()->distinct()->orderBy('nationality')->pluck('nationality')->all();
    }

    // ----- Gear menu: Export and Edit columns -----

    protected function listDefinition(): string
    {
        return WorkerList::class;
    }

    /** @return array{search: string, status: string, substatus: string, type: string, nationality: string, passport: string, limit: string, expiring: bool, reportDue: bool, added: bool, clab: bool, sortBy: string, sortDirection: string} */
    protected function listFilters(): array
    {
        return [...$this->only(self::FILTERS), 'sortBy' => $this->sortBy, 'sortDirection' => $this->sortDirection];
    }
}
