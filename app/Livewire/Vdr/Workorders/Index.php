<?php

namespace App\Livewire\Vdr\Workorders;

use App\Livewire\Concerns\SavesViews;
use App\Livewire\Concerns\TagsListRows;
use App\Livewire\Concerns\VdrFigures;
use App\Models\Tag;
use App\Models\VdrBatch;
use App\Models\VdrWorkorder;
use App\Models\Worker;
use Flux\Flux;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * VDR > All VDRs: every workorder, each contractor's file for bringing in new foreign workers, with how much of its quota
 * is used. A workorder opens on its own page (Show), with its batches. Staff with a step of the approval chain
 * see the batches waiting for them first. Tabs keep Normal and Outsource workorders apart, as the legacy system's
 * separate modules did.
 */
#[Layout('layouts.app')]
#[Title('All VDRs')]
class Index extends Component
{
    use SavesViews;
    use TagsListRows;
    use VdrFigures;
    use WithPagination;

    private const SORTABLE = [
        'workorder_no' => 'vdr_workorders.id', 'contractor' => 'contractors.name',
        'submitted_at' => 'vdr_workorders.submitted_at', 'expires_at' => 'vdr_quotas.expires_at',
    ];

    private const FILTERS = ['search', 'quota', 'stage', 'tag', 'waiting', 'dueBack'];

    /** The tab: "all", or a Worker::TYPES key. */
    #[Url(as: 'worker_type', except: 'all')]
    public string $workerType = 'all';

    #[Url(except: '')]
    public string $search = '';

    /** A VdrWorkorder::QUOTA_STATES key. */
    #[Url(except: '')]
    public string $quota = '';

    /** Workorders with a batch at this stage (a VdrBatch::STAGES key). */
    #[Url(except: '')]
    public string $stage = '';

    /** Workorders with a batch waiting for the current user's step. */
    #[Url(except: false)]
    public bool $waiting = false;

    /** Workorders with an outsource batch whose workers are due back with CLAB within 60 days, or overdue. */
    #[Url(as: 'due_back', except: false)]
    public bool $dueBack = false;

    #[Url(except: 'submitted_at')]
    public string $sortBy = 'submitted_at';

    #[Url(except: 'desc')]
    public string $sortDirection = 'desc';

    public function mount(): void
    {
        if (! isset(Worker::TYPES[$this->workerType])) {
            $this->workerType = 'all';
        }

        if (session()->has('toast')) {
            Flux::toast(variant: 'success', text: session('toast'));
        }
    }

    public function updated(string $property): void
    {
        if ($property === 'workerType' && ! isset(Worker::TYPES[$this->workerType])) {
            $this->workerType = 'all';
        }

        if ($property === 'workerType' || in_array($property, self::FILTERS, true)) {
            $this->resetPage();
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

    public function clearFilters(): void
    {
        $this->reset(...self::FILTERS);
        $this->resetPage();
    }

    /** @return list<string> the tab (worker type) and its filters */
    protected function savedViewFields(): array
    {
        return ['workerType', ...self::FILTERS];
    }

    /** Filters set in the Filters popover (for its badge). */
    public function advancedFilterCount(): int
    {
        return count(array_filter([isset(VdrWorkorder::QUOTA_STATES[$this->quota]), $this->waiting, $this->dueBack]));
    }

    public function hasFilters(): bool
    {
        return trim($this->search) !== '' || isset(VdrWorkorder::QUOTA_STATES[$this->quota]) || isset(VdrBatch::STAGES[$this->stage]) || isset(Tag::COLORS[$this->tag]) || $this->waiting || $this->dueBack;
    }

    /** The callout's button: only the workorders with a batch waiting for you. */
    public function showWaiting(): void
    {
        $this->reset('workerType', ...self::FILTERS);
        $this->waiting = true;
        $this->resetPage();
    }

    /** The callout's button: only the workorders with outsourced workers due back to CLAB. */
    public function showDueBack(): void
    {
        $this->reset('workerType', ...self::FILTERS);
        $this->dueBack = true;
        $this->resetPage();
    }

    /** Outsource batches whose workers are due back with CLAB within 60 days, or overdue, soonest first. */
    #[Computed]
    public function dueBackBatches()
    {
        return VdrBatch::dueBackToClab()->orderBy('contract_ends_at')->get(['id', 'batch_no', 'contract_ends_at']);
    }

    /** Batches whose waiting step is the current user's, longest waiting first. */
    #[Computed]
    public function waitingForMe()
    {
        return VdrBatch::waitingFor(auth()->user())->with('workorder.contractor')->orderBy('updated_at')->get();
    }

    #[Computed]
    public function workorders(): LengthAwarePaginator
    {
        return $this->filteredRecords()->paginate(10);
    }

    protected function shownRecords(): LengthAwarePaginator
    {
        return $this->workorders;
    }

    /** Every workorder the tab, search and filters leave, in the list's order. */
    protected function filteredRecords(): Builder
    {
        $column = self::SORTABLE[$this->sortBy] ?? 'vdr_workorders.submitted_at';
        $direction = $this->sortDirection === 'asc' ? 'asc' : 'desc';
        $term = '%'.trim($this->search).'%';

        return VdrWorkorder::query()
            ->select('vdr_workorders.*')
            ->join('contractors', 'contractors.id', '=', 'vdr_workorders.contractor_id')
            ->leftJoin('vdr_quotas', fn ($join) => $join->on('vdr_quotas.vdr_workorder_id', '=', 'vdr_workorders.id')->where('vdr_quotas.kind', 'client'))
            ->with('contractor', 'quota', 'act446Quota', 'latestBatch')
            ->withCount('workers', 'batches')
            ->when(isset(Worker::TYPES[$this->workerType]), fn ($q) => $q->where('vdr_workorders.worker_type', $this->workerType))
            ->when(trim($this->search) !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('vdr_workorders.workorder_no', 'like', $term)
                ->orWhere('contractors.name', 'like', $term)
                ->orWhere('contractors.clab_id', 'like', $term)
                ->orWhere('vdr_quotas.approval_no', 'like', $term)))
            ->when(isset(VdrWorkorder::QUOTA_STATES[$this->quota]), fn ($q) => $q->quotaState($this->quota))
            ->when(isset(VdrBatch::STAGES[$this->stage]), fn ($q) => $q->whereHas('batches', fn ($q) => $q->where('status', $this->stage)))
            ->when(isset(Tag::COLORS[$this->tag]), fn ($q) => $q->taggedBy(auth()->user(), $this->tag))
            ->when($this->waiting, fn ($q) => $q->whereHas('batches', fn ($q) => $q->waitingFor(auth()->user())))
            ->when($this->dueBack, fn ($q) => $q->whereHas('batches', fn ($q) => $q->dueBackToClab()))
            ->orderBy($column, $direction)
            ->orderByDesc('vdr_workorders.id');
    }

    /** @return array<string, int> workorders of each worker type, and in all (the tabs) */
    #[Computed]
    public function typeCounts(): array
    {
        $counts = VdrWorkorder::query()->selectRaw('worker_type, count(*) as total')->groupBy('worker_type')->pluck('total', 'worker_type')->all();

        return ['all' => array_sum($counts)] + $counts;
    }

    /** Workorders in the tab whose quota is in each state (for the quota filter). */
    #[Computed]
    public function quotaCounts(): array
    {
        return collect(VdrWorkorder::QUOTA_STATES)->map(fn ($label, string $state) => VdrWorkorder::quotaState($state)
            ->when(isset(Worker::TYPES[$this->workerType]), fn ($q) => $q->where('worker_type', $this->workerType))
            ->count())->all();
    }

    /** Workorders in the tab with a batch at each stage (for the stage filter). */
    #[Computed]
    public function stageCounts(): array
    {
        return VdrBatch::query()
            ->when(isset(Worker::TYPES[$this->workerType]), fn ($q) => $q->whereHas('workorder', fn ($q) => $q->where('worker_type', $this->workerType)))
            ->selectRaw('status, count(distinct vdr_workorder_id) as total')->groupBy('status')->pluck('total', 'status')->all();
    }

    public function render()
    {
        $this->fillRowTags();

        return view('livewire.vdr.workorders.index');
    }
}
