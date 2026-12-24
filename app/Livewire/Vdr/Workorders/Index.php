<?php

namespace App\Livewire\Vdr\Workorders;

use App\Livewire\Concerns\ArrangesColumns;
use App\Livewire\Concerns\ExportsList;
use App\Livewire\Concerns\SavesViews;
use App\Livewire\Concerns\TagsListRows;
use App\Livewire\Concerns\VdrFigures;
use App\Models\Tag;
use App\Models\VdrBatch;
use App\Models\VdrWorkorder;
use App\Models\Worker;
use App\Support\Lists\VdrList;
use Flux\Flux;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * VDR > All VDRs: every workorder, each contractor's file for bringing in new foreign workers, with how much of its quota
 * is used. A workorder opens on its own page (Show), with its batches. Those who tick
 * Received or Processed see the batches waiting for it first, and approvers those waiting for their decision. Tabs keep Normal and Outsource workorders apart, as the legacy system's
 * separate modules did. The gear menu exports the list in the queue, or lets each user pick and arrange its columns
 * (VdrList has the list's rules and columns).
 */
#[Layout('layouts.app')]
#[Title('All VDRs')]
class Index extends Component
{
    use ArrangesColumns, ExportsList, SavesViews, TagsListRows, VdrFigures, WithPagination;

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

    /** Workorders with a batch waiting for a status the current user ticks: Received or Processed. */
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
        if (! array_key_exists($column, VdrList::SORTABLE)) {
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

    public function removeFilter(string $filter): void
    {
        if (in_array($filter, self::FILTERS, true)) {
            $this->reset($filter);
            $this->resetPage();
        }
    }

    /** Chips shown under the filter bar: filter => label. */
    public function activeChips(): array
    {
        return array_filter([
            'stage' => isset(VdrBatch::STAGES[$this->stage]) ? 'Batch: '.VdrBatch::STAGES[$this->stage]['label'] : null,
            'tag' => isset(Tag::COLORS[$this->tag]) ? 'Tag: '.Tag::COLORS[$this->tag] : null,
            'quota' => isset(VdrWorkorder::QUOTA_STATES[$this->quota]) ? 'Quota: '.VdrWorkorder::QUOTA_STATES[$this->quota] : null,
            'waiting' => $this->waiting ? 'Waiting for you' : null,
            'dueBack' => $this->dueBack ? 'Due back to CLAB' : null,
        ]);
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

    /**
     * Batches waiting for a status the current user ticks, by the stage they are at (VdrBatch::TICKS), longest waiting first.
     *
     * @return Collection<string, Collection<int, VdrBatch>>
     */
    #[Computed]
    public function waitingForMe(): Collection
    {
        return VdrBatch::waitingFor(auth()->user())->orderBy('updated_at')->get(['id', 'batch_no', 'status'])->groupBy('status')->toBase();
    }

    /**
     * Batches in approval at a step the current user decides, in Notifications, longest waiting first.
     *
     * @return Collection<int, VdrBatch>
     */
    #[Computed]
    public function waitingForDecision(): Collection
    {
        return VdrBatch::waitingForDecisionBy(auth()->user())->orderBy('processed_at')->get(['id', 'batch_no'])->toBase();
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
        return VdrList::query($this->listFilters(), auth()->user())->with(VdrList::relations($this->shownColumns))->withCount('workers', 'batches');
    }

    // ----- Gear menu: Export and Edit columns -----

    protected function listDefinition(): string
    {
        return VdrList::class;
    }

    /** @return array{workerType: string, search: string, quota: string, stage: string, tag: string, waiting: bool, dueBack: bool, sortBy: string, sortDirection: string} */
    protected function listFilters(): array
    {
        return [...$this->only(['workerType', ...self::FILTERS]), 'sortBy' => $this->sortBy, 'sortDirection' => $this->sortDirection];
    }

    protected function exportTab(): string
    {
        return isset(Worker::TYPES[$this->workerType]) ? Worker::TYPES[$this->workerType].' tab' : 'All tab';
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
