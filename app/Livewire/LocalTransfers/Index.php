<?php

namespace App\Livewire\LocalTransfers;

use App\Livewire\Concerns\LocalTransferFigures;
use App\Livewire\Concerns\SavesViews;
use App\Livewire\Concerns\TagsListRows;
use App\Models\ApprovalRequest;
use App\Models\LocalTransfer;
use App\Models\LocalTransferWorker;
use App\Models\Tag;
use App\Models\Worker;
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
 * Local Transfer > All local transfers: moving workers from one CLAB contractor to another, in three tabs.
 * Contractors: each transfer, from one contractor to another. Workers: every worker in a transfer.
 * Activity: what has happened to transfers, newest first. Each transfer opens on its own page (Show), where
 * staff do the handover or cancel it. The module on one screen is Local Transfer > Dashboard.
 */
#[Layout('layouts.app')]
#[Title('All local transfers')]
class Index extends Component
{
    use LocalTransferFigures, SavesViews, TagsListRows, WithPagination;

    public const TABS = ['contractors', 'workers', 'activity'];

    private const SORTABLE = [
        'reference_no' => 'local_transfers.reference_no', 'from' => 'from_contractors.name', 'to' => 'to_contractors.name',
        'workers_count' => 'local_transfers.workers_count', 'submitted_at' => 'local_transfers.submitted_at', 'completed_at' => 'local_transfers.completed_at',
    ];

    /** Filters on each tab, and the paginator each one resets. */
    /** Rows on a page of the Workers tab. */
    private const WORKERS_PER_PAGE = 15;

    private const FILTERS = [
        'page' => ['search', 'status', 'tag', 'workerType', 'overdue', 'dueBack'],
        'workersPage' => ['workerSearch', 'workerStatus'],
        'activityPage' => ['activitySearch', 'event'],
    ];

    #[Url(except: 'contractors')]
    public string $tab = 'contractors';

    // ----- Contractors tab -----

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $status = '';

    #[Url(as: 'worker_type', except: '')]
    public string $workerType = '';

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

        if (session()->has('toast')) {
            Flux::toast(variant: 'success', text: session('toast'));
        }
    }

    public function updated(string $property): void
    {
        foreach (self::FILTERS as $pageName => $filters) {
            if (in_array($property, $filters, true)) {
                $this->resetPage($pageName);
            }
        }
    }

    public function sort(string $column): void
    {
        if (! array_key_exists($column, self::SORTABLE)) {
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

    /** @return list<string> the Contractors tab's filters: saved views are on that tab only */
    protected function savedViewFields(): array
    {
        return self::FILTERS['page'];
    }

    /** How many transfers are in each stage (for the status filters). */
    #[Computed]
    public function statusCounts(): array
    {
        return LocalTransfer::query()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status')->all();
    }

    // ----- Contractors tab -----

    public function hasFilters(): bool
    {
        return $this->search !== '' || $this->status !== '' || isset(Tag::COLORS[$this->tag]) || $this->advancedFilterCount() > 0;
    }

    /** Filters set in the Filters popover (for its badge). */
    public function advancedFilterCount(): int
    {
        return count(array_filter([isset(Worker::TYPES[$this->workerType]), $this->overdue, $this->dueBack]));
    }

    public function activeChips(): array
    {
        return array_filter([
            'status' => isset(LocalTransfer::STAGES[$this->status]) ? 'Status: '.LocalTransfer::STAGES[$this->status]['label'] : null,
            'tag' => isset(Tag::COLORS[$this->tag]) ? 'Tag: '.Tag::COLORS[$this->tag] : null,
            'workerType' => isset(Worker::TYPES[$this->workerType]) ? 'Worker type: '.Worker::TYPES[$this->workerType] : null,
            'overdue' => $this->overdue ? 'Open over '.LocalTransfer::OVERDUE_AFTER.' days' : null,
            'dueBack' => $this->dueBack ? 'Due back to CLAB' : null,
        ]);
    }

    /** The callout's button: show only the transfers whose workers are due back to CLAB. */
    public function showDueBack(): void
    {
        $this->reset(...self::FILTERS['page']);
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

    /** Every transfer the search and filters leave, in the list's order. */
    protected function filteredRecords(): Builder
    {
        $column = self::SORTABLE[$this->sortBy] ?? 'local_transfers.submitted_at';
        $direction = $this->sortDirection === 'asc' ? 'asc' : 'desc';
        $term = '%'.trim($this->search).'%';

        return LocalTransfer::query()
            ->select('local_transfers.*')
            // Joined only to search or sort by the contractors: counting every transfer is quicker without them.
            ->when(trim($this->search) !== '' || str_contains($column, '_contractors.'), fn ($q) => $q
                ->join('contractors as from_contractors', 'from_contractors.id', '=', 'local_transfers.from_contractor_id')
                ->join('contractors as to_contractors', 'to_contractors.id', '=', 'local_transfers.to_contractor_id'))
            ->with('fromContractor', 'toContractor', 'workers')
            ->when(trim($this->search) !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('local_transfers.reference_no', 'like', $term)
                ->orWhere('from_contractors.name', 'like', $term)
                ->orWhere('from_contractors.clab_id', 'like', $term)
                ->orWhere('to_contractors.name', 'like', $term)
                ->orWhere('to_contractors.clab_id', 'like', $term)))
            ->when(isset(LocalTransfer::STAGES[$this->status]), fn ($q) => $q->where('local_transfers.status', $this->status))
            ->when(isset(Tag::COLORS[$this->tag]), fn ($q) => $q->taggedBy(auth()->user(), $this->tag))
            ->when(isset(Worker::TYPES[$this->workerType]), fn ($q) => $q->where('local_transfers.worker_type', $this->workerType))
            ->when($this->overdue, fn ($q) => $q->open()->whereDate('local_transfers.submitted_at', '<', today()->subDays(LocalTransfer::OVERDUE_AFTER)))
            ->when($this->dueBack, fn ($q) => $q->dueBackToClab())
            ->orderBy($column, $direction)
            ->orderByDesc('local_transfers.id');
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
            ->with('worker', 'transfer.fromContractor', 'transfer.toContractor')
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

        $transfers = LocalTransfer::with('requestedBy', 'fromContractor', 'toContractor', 'approvalRequest.requester', 'approvalRequest.decider')
            ->findMany($onPage->pluck('transfer_id'))->keyBy('id');
        $events = $onPage->map(fn (object $row) => collect($transfers[$row->transfer_id]->activity())->firstWhere('type', $row->type));

        return new LengthAwarePaginator($events, $rows->count(), 20, $page, ['pageName' => 'activityPage']);
    }

    /** How many events of each kind (for the event filter): every transfer was requested once. */
    #[Computed]
    public function eventCounts(): array
    {
        $decisions = ApprovalRequest::where('subject_type', 'local_transfer')->whereIn('status', ['approved', 'rejected'])
            ->whereHasMorph('subject', [LocalTransfer::class])
            ->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        $hou = LocalTransfer::whereNotNull('hou_outcome')->selectRaw('hou_outcome, count(*) as total')->groupBy('hou_outcome')->pluck('total', 'hou_outcome');

        return [
            'requested' => array_sum($this->statusCounts),
            'verified' => $hou['verified'] ?? 0,
            'approved' => $decisions['approved'] ?? 0,
            'rejected' => ($decisions['rejected'] ?? 0) + ($hou['rejected'] ?? 0),
            'contract' => LocalTransfer::whereNotNull('contract_generated_at')->count(),
            'transferred' => $this->statusCounts['completed'] ?? 0,
            'cancelled' => $this->statusCounts['cancelled'] ?? 0,
        ];
    }

    public function render()
    {
        if ($this->tab === 'contractors') {
            $this->fillRowTags();
        }

        return view('livewire.local-transfers.index');
    }
}
