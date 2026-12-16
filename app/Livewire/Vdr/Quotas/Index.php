<?php

namespace App\Livewire\Vdr\Quotas;

use App\Livewire\Concerns\SavesViews;
use App\Models\VdrQuota;
use Flux\Flux;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * VDR > Quota: every quota approval and its balance, in three tabs as on the legacy Quota page (VdrQuota::KINDS):
 * CLAB's own quotas, each contractor's quota (client) and each workorder's Act 446 approval. Staff add CLAB's
 * quotas and correct any quota on a page of its own (Form); a client quota and its 446 approval come with a new workorder.
 */
#[Layout('layouts.app')]
#[Title('Quota')]
class Index extends Component
{
    use SavesViews;
    use WithPagination;

    private const SORTABLE = ['id' => 'vdr_quotas.id', 'approved_at' => 'vdr_quotas.approved_at', 'expires_at' => 'vdr_quotas.expires_at'];

    private const FILTERS = ['search', 'state'];

    /** A VdrQuota::KINDS key: the tab. */
    #[Url(except: 'clab')]
    public string $kind = 'clab';

    #[Url(except: '')]
    public string $search = '';

    /** A VdrQuota::STATES key. */
    #[Url(except: '')]
    public string $state = '';

    #[Url(except: 'id')]
    public string $sortBy = 'id';

    #[Url(except: 'desc')]
    public string $sortDirection = 'desc';

    public function mount(): void
    {
        if (! isset(VdrQuota::KINDS[$this->kind])) {
            $this->kind = 'clab';
        }

        if (session()->has('toast')) {
            Flux::toast(variant: 'success', text: session('toast'));
        }
    }

    public function updated(string $property): void
    {
        if ($property === 'kind') {
            $this->kind = isset(VdrQuota::KINDS[$this->kind]) ? $this->kind : 'clab';
            $this->reset(...self::FILTERS);
            $this->resetPage();
        }

        if (in_array($property, self::FILTERS, true)) {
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

    /** @return list<string> the tab (CLAB or contractor quotas) and its filters */
    protected function savedViewFields(): array
    {
        return ['kind', ...self::FILTERS];
    }

    public function hasFilters(): bool
    {
        return trim($this->search) !== '' || isset(VdrQuota::STATES[$this->state]);
    }

    /** The tab's quotas: search, filter, sort, with the places each has used. */
    private function query(): Builder
    {
        $term = '%'.trim($this->search).'%';

        return VdrQuota::ofKind($this->kind)
            ->leftJoin('vdr_workorders', 'vdr_workorders.id', '=', 'vdr_quotas.vdr_workorder_id')
            ->leftJoin('contractors', 'contractors.id', '=', DB::raw('coalesce(vdr_workorders.contractor_id, vdr_quotas.contractor_id)'))
            ->when(trim($this->search) !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('vdr_quotas.approval_no', 'like', $term)
                ->orWhere('vdr_quotas.remarks', 'like', $term)
                ->orWhere('vdr_workorders.workorder_no', 'like', $term)
                ->orWhere('contractors.name', 'like', $term)
                ->orWhere('contractors.clab_id', 'like', $term)));
    }

    #[Computed]
    public function quotas()
    {
        $column = self::SORTABLE[$this->sortBy] ?? 'vdr_quotas.id';

        return $this->query()
            ->withUsed()
            ->with('workorder.contractor', 'contractor')
            ->when(isset(VdrQuota::STATES[$this->state]), fn ($q) => $q->inState($this->state))
            ->orderBy($column, $this->sortDirection === 'asc' ? 'asc' : 'desc')
            ->orderByDesc('vdr_quotas.id')
            ->paginate(15);
    }

    /** @return array<string, int> quotas of this tab in each state (for the filter), with the search applied */
    #[Computed]
    public function stateCounts(): array
    {
        return collect(VdrQuota::STATES)->map(fn ($label, string $state) => $this->query()->inState($state)->count())->all();
    }

    /** @return array<string, int> quotas of each kind (the tabs) */
    #[Computed]
    public function kindCounts(): array
    {
        return VdrQuota::query()->selectRaw('kind, count(*) as total')->groupBy('kind')->pluck('total', 'kind')->all();
    }

    /**
     * The figures above the tabs: places left in valid quotas of each kind, and quotas expiring with places unused.
     *
     * @return array<string, int>
     */
    #[Computed]
    public function stats(): array
    {
        $open = VdrQuota::openByKind();
        $left = fn (string $kind) => $open[$kind]['places'] ?? 0;
        $quotas = fn (string $kind) => $open[$kind]['quotas'] ?? 0;

        return [
            'clab' => $left('clab'), 'clabQuotas' => $quotas('clab'),
            'client' => $left('client'), 'clientQuotas' => $quotas('client'),
            'act446' => $left('act446'), 'act446Quotas' => $quotas('act446'),
            'expiring' => VdrQuota::inState('expiring')->count(),
        ];
    }

    public function render()
    {
        return view('livewire.vdr.quotas.index');
    }
}
