<?php

namespace App\Livewire\LocalTransfers;

use App\Livewire\Concerns\ArrangesColumns;
use App\Livewire\Concerns\ExportsList;
use App\Livewire\Concerns\LocalTransferFigures;
use App\Livewire\Concerns\SavesViews;
use App\Livewire\Concerns\TagsListRows;
use App\Models\LocalTransfer;
use App\Models\LocalTransferWorker;
use App\Models\Tag;
use App\Models\Worker;
use App\Support\Lists\LocalTransferList;
use Flux\Flux;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Local Transfer > All local transfers: moving workers from one CLAB contractor to another, one row per transfer.
 * Tabs keep Normal and Outsource transfers apart, as on All VDRs. Each transfer opens on its own page (Show), where
 * staff do the handover or cancel it. The gear menu exports the list in the queue, or lets each user pick and arrange
 * its columns (LocalTransferList has the list's rules and columns). The module on one screen is Local Transfer > Dashboard.
 *
 * The Workers tab (every worker in a transfer) and the Activity tab (what has happened to transfers) are hidden for
 * now: their queries and views (tabs/workers, tabs/activity) stay, to show again by adding them to TABS.
 */
#[Layout('layouts.app')]
#[Title('All Local Transfers')]
class Index extends Component
{
    use ArrangesColumns, ExportsList, LocalTransferFigures, SavesViews, TagsListRows, WithPagination;

    /** The tabs that can be open: 'workers' and 'activity' are hidden for now. */
    public const TABS = ['contractors'];

    /** Rows on a page of the Workers tab. */
    private const WORKERS_PER_PAGE = 15;

    /** Filters on each tab, and the paginator each one resets. */
    private const FILTERS = [
        'page' => ['search', 'status', 'tag', 'overdue', 'dueBack'],
        'workersPage' => ['workerSearch', 'workerStatus'],
        'activityPage' => ['activitySearch', 'event'],
    ];

    #[Url(except: 'contractors')]
    public string $tab = 'contractors';

    /** The worker type tab: "all", or a Worker::TYPES key. */
    #[Url(as: 'worker_type', except: 'all')]
    public string $workerType = 'all';

    // ----- Contractors tab -----

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $status = '';

    #[Url(except: false)]
    public bool $overdue = false;

    /** Outsourced workers due back to CLAB within 60 days, or overdue. */
    #[Url(as: 'due_back', except: false)]
    public bool $dueBack = false;

    #[Url(except: 'submitted_at')]
    public string $sortBy = 'submitted_at';

    #[Url(except: 'desc')]
    public string $sortDirection = 'desc';

    // ----- Workers tab -----

    #[Url(as: 'worker_search', except: '')]
    public string $workerSearch = '';

    #[Url(as: 'worker_status', except: '')]
    public string $workerStatus = '';

    // ----- Activity tab -----

    #[Url(as: 'activity_search', except: '')]
    public string $activitySearch = '';

    #[Url(except: '')]
    public string $event = '';

    public function mount(): void
    {
        if (! in_array($this->tab, self::TABS, true)) {
            $this->tab = 'contractors';
        }

        if (! isset(Worker::TYPES[$this->workerType])) {
            $this->workerType = 'all';
        }

        if (session()->has('toast')) {
            Flux::toast(variant: 'success', text: session('toast'));
        }
    }

    public function updated(string $property): void
    {
        if ($property === 'workerType') {
            if (! isset(Worker::TYPES[$this->workerType])) {
                $this->workerType = 'all';
            }

            $this->resetPage();
        }

        foreach (self::FILTERS as $pageName => $filters) {
            if (in_array($property, $filters, true)) {
                $this->resetPage($pageName);
            }
        }
    }

    public function sort(string $column): void
    {
        if (! array_key_exists($column, LocalTransferList::SORTABLE)) {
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
        if (in_array($filter, self::FILTERS['page'], true)) {
            $this->reset($filter);
            $this->resetPage();
        }
    }

    /** Clear the filters on one tab's paginator ('page', 'workersPage' or 'activityPage'). */
    public function clearFilters(string $pageName = 'page'): void
    {
        if (isset(self::FILTERS[$pageName])) {
            $this->reset(...self::FILTERS[$pageName]);
            $this->resetPage($pageName);
        }
    }

    /** @return list<string> the worker type tab and the Contractors tab's filters: saved views are on that tab only */
    protected function savedViewFields(): array
    {
        return ['workerType', ...self::FILTERS['page']];
    }

    /** @return array<string, int> transfers of each worker type, and in all (the worker type tabs) */
    #[Computed]
    public function typeCounts(): array
    {
        $counts = LocalTransfer::query()->selectRaw('worker_type, count(*) as total')->groupBy('worker_type')->pluck('total', 'worker_type')->all();

        return ['all' => array_sum($counts)] + $counts;
    }

    /** @return array<string, int> transfers in the worker type tab at each stage (for the status filter) */
    #[Computed]
    public function statusCounts(): array
    {
        return LocalTransfer::query()
            ->when(isset(Worker::TYPES[$this->workerType]), fn ($q) => $q->where('worker_type', $this->workerType))
            ->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status')->all();
    }

    // ----- Contractors tab -----

    public function hasFilters(): bool
    {
        return $this->search !== '' || $this->status !== '' || isset(Tag::COLORS[$this->tag]) || $this->advancedFilterCount() > 0;
    }

    /** Filters set in the Filters popover (for its badge). */
    public function advancedFilterCount(): int
    {
        return count(array_filter([$this->overdue, $this->dueBack]));
    }

    public function activeChips(): array
    {
        return array_filter([
            'status' => isset(LocalTransfer::STAGES[$this->status]) ? 'Status: '.LocalTransfer::STAGES[$this->status]['label'] : null,
            'tag' => isset(Tag::COLORS[$this->tag]) ? 'Tag: '.Tag::COLORS[$this->tag] : null,
            'overdue' => $this->overdue ? 'Open over '.LocalTransfer::OVERDUE_AFTER.' days' : null,
            'dueBack' => $this->dueBack ? 'Due back to CLAB' : null,
        ]);
    }

    /** The callout's button: show only the transfers whose workers are due back to CLAB. */
    public function showDueBack(): void
    {
        $this->reset('workerType', ...self::FILTERS['page']);
        $this->dueBack = true;
        $this->tab = 'contractors';
        $this->resetPage();
    }

    #[Computed]
    public function transfers(): LengthAwarePaginator
    {
        return $this->filteredRecords()->paginate(10);
    }

    protected function shownRecords(): LengthAwarePaginator
    {
        return $this->transfers;
    }

    /** Every transfer the worker type tab, search and filters leave, in the list's order. */
    protected function filteredRecords(): Builder
    {
        return LocalTransferList::query($this->listFilters(), auth()->user())->with([...LocalTransferList::relations($this->shownColumns), 'workers']);
    }

    // ----- Gear menu: Export and Edit columns -----

    protected function listDefinition(): string
    {
        return LocalTransferList::class;
    }

    /** @return array{workerType: string, search: string, status: string, tag: string, overdue: bool, dueBack: bool, sortBy: string, sortDirection: string} */
    protected function listFilters(): array
    {
        return [
            'workerType' => $this->workerType, 'search' => $this->search, 'status' => $this->status, 'tag' => $this->tag,
            'overdue' => $this->overdue, 'dueBack' => $this->dueBack, 'sortBy' => $this->sortBy, 'sortDirection' => $this->sortDirection,
        ];
    }

    protected function exportTab(): string
    {
        return isset(Worker::TYPES[$this->workerType]) ? Worker::TYPES[$this->workerType].' tab' : 'All tab';
    }

    // ----- Workers tab -----

    #[Computed]
    public function transferWorkers(): LengthAwarePaginator
    {
        $search = trim($this->workerSearch);
        $term = '%'.$search.'%';
        $status = isset(LocalTransfer::STAGES[$this->workerStatus]) ? $this->workerStatus : null;
        $total = null;

        $rows = LocalTransferWorker::query()
            ->select('local_transfer_worker.*')
            ->join('workers', 'workers.id', '=', 'local_transfer_worker.worker_id')
            ->join('local_transfers', 'local_transfers.id', '=', 'local_transfer_worker.local_transfer_id')
            ->with('worker', 'transfer.fromContractor', 'transfer.toContractor', 'transfer.approvalRequest.steps')
            ->when($search !== '', fn ($q) => $q
                ->join('contractors as from_contractors', 'from_contractors.id', '=', 'local_transfers.from_contractor_id')
                ->join('contractors as to_contractors', 'to_contractors.id', '=', 'local_transfers.to_contractor_id')
                ->where(fn ($q) => $q
                    ->where('workers.name', 'like', $term)
                    ->orWhere('workers.passport_no', 'like', $term)
                    ->orWhere('workers.permit_no', 'like', $term)
                    ->orWhere('local_transfers.reference_no', 'like', $term)
                    ->orWhere('from_contractors.name', 'like', $term)
                    ->orWhere('to_contractors.name', 'like', $term)))
            ->when($status, fn ($q) => $q->where('local_transfers.status', $status))
            ->orderByDesc('local_transfers.submitted_at')
            ->orderByDesc('local_transfers.id')
            ->orderBy('workers.name');

        if ($search === '') {
            // Every worker of every transfer is listed, newest transfer first, so page N comes from the newest
            // N × 15 transfers at most: only their workers are sorted, and the total is counted without the workers.
            $newest = LocalTransfer::has('workers')->when($status, fn ($q) => $q->where('status', $status))
                ->orderByDesc('submitted_at')->orderByDesc('id')->limit($this->getPage('workersPage') * self::WORKERS_PER_PAGE)->select('id');
            $rows->joinSub($newest, 'newest', 'newest.id', '=', 'local_transfer_worker.local_transfer_id');
            $total = LocalTransferWorker::join('local_transfers', 'local_transfers.id', '=', 'local_transfer_worker.local_transfer_id')
                ->when($status, fn ($q) => $q->where('local_transfers.status', $status))
                ->count();
        }

        return $rows->paginate(self::WORKERS_PER_PAGE, pageName: 'workersPage', total: $total);
    }

    // ----- Activity tab -----

    /** Every event on every transfer, newest first, filtered and paged here (they come from several tables). */
    #[Computed]
    public function activity(): LengthAwarePaginator
    {
        // The events are sorted and paged in the database; only the transfers on this page are loaded.
        $rows = DB::query()->fromSub(LocalTransfer::eventRows($this->event, trim($this->activitySearch)), 'events');
        $page = $this->getPage('activityPage');
        $onPage = (clone $rows)->orderByDesc('day')->orderByDesc('time')->orderByDesc('step')->orderBy('transfer_id')
            ->forPage($page, 20)->get();

        $transfers = LocalTransfer::with('requestedBy', 'fromContractor', 'toContractor', 'approvalRequests.steps', 'doneMarks')
            ->findMany($onPage->pluck('transfer_id'))->keyBy('id');
        // One kind of event can happen more than once (returned, sent again): the one at that time
        $events = $onPage->map(function (object $row) use ($transfers): array {
            $same = collect($transfers[$row->transfer_id]->activity())->where('type', $row->type);

            return $same->first(fn (array $event) => $event['at']->format('Y-m-d H:i:s') === "{$row->day} {$row->time}") ?? $same->first();
        });

        return new LengthAwarePaginator($events, $rows->count(), 20, $page, ['pageName' => 'activityPage']);
    }

    /** @return array<string, int> how many events of each kind (for the event filter) */
    #[Computed]
    public function eventCounts(): array
    {
        return DB::query()->fromSub(LocalTransfer::eventRows(), 'events')->selectRaw('type, count(*) as total')->groupBy('type')->pluck('total', 'type')->all();
    }

    public function render()
    {
        if ($this->tab === 'contractors') {
            $this->fillRowTags();
        }

        return view('livewire.local-transfers.index');
    }
}
