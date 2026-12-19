<?php

namespace App\Livewire\Renewals;

use App\Livewire\Concerns\SavesViews;
use App\Livewire\Concerns\TagsListRows;
use App\Models\PermitRenewal;
use App\Models\Tag;
use Flux\Flux;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Renewal > PLKS renewal: every application to renew Normal workers' work permits, from the counter or from e-CLAB
 * (with its eCLAB no.), newest first. Staff with a step of the approval chain see the renewals waiting for them first.
 * The dashboard's rows open it filtered by stage or by what to follow up. A renewal opens on its own page (Show).
 */
#[Layout('layouts.app')]
#[Title('PLKS renewal')]
class Index extends Component
{
    use SavesViews;
    use TagsListRows;
    use WithPagination;

    private const SORTABLE = [
        'workorder_no' => 'permit_renewals.id', 'contractor' => 'contractors.name', 'submitted_at' => 'permit_renewals.submitted_at',
    ];

    private const FILTERS = ['search', 'stage', 'tag', 'followUp', 'waiting'];

    #[Url(except: '')]
    public string $search = '';

    /** A PermitRenewal::STAGES key. */
    #[Url(except: '')]
    public string $stage = '';

    /** A PermitRenewal::FOLLOW_UPS key, from the dashboard. */
    #[Url(except: '')]
    public string $followUp = '';

    /** Renewals waiting for the current user's step. */
    #[Url(except: false)]
    public bool $waiting = false;

    #[Url(except: 'submitted_at')]
    public string $sortBy = 'submitted_at';

    #[Url(except: 'desc')]
    public string $sortDirection = 'desc';

    public function mount(): void
    {
        if (session()->has('toast')) {
            Flux::toast(variant: 'success', text: session('toast'));
        }
    }

    public function updated(string $property): void
    {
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

    /** @return list<string> */
    protected function savedViewFields(): array
    {
        return self::FILTERS;
    }

    /** Filters set in the Filters popover (for its badge). */
    public function advancedFilterCount(): int
    {
        return count(array_filter([isset(PermitRenewal::FOLLOW_UPS[$this->followUp]), $this->waiting]));
    }

    public function hasFilters(): bool
    {
        return trim($this->search) !== '' || isset(PermitRenewal::STAGES[$this->stage]) || isset(Tag::COLORS[$this->tag]) || isset(PermitRenewal::FOLLOW_UPS[$this->followUp]) || $this->waiting;
    }

    /** The callout's button: only the renewals waiting for you. */
    public function showWaiting(): void
    {
        $this->reset(...self::FILTERS);
        $this->waiting = true;
        $this->resetPage();
    }

    /** Renewals whose waiting step is the current user's, longest waiting first. */
    #[Computed]
    public function waitingForMe(): Collection
    {
        return PermitRenewal::waitingFor(auth()->user())->orderBy('updated_at')->get(['id', 'workorder_no', 'approval_step']);
    }

    /** By workorder no., eCLAB no., contractor (name or CLAB ID), or a worker's name or passport no. */
    #[Computed]
    public function renewals(): LengthAwarePaginator
    {
        return $this->filteredRecords()->paginate(10);
    }

    protected function shownRecords(): LengthAwarePaginator
    {
        return $this->renewals;
    }

    /** Every renewal the search and filters leave, in the list's order. */
    protected function filteredRecords(): Builder
    {
        $column = self::SORTABLE[$this->sortBy] ?? 'permit_renewals.submitted_at';
        $direction = $this->sortDirection === 'asc' ? 'asc' : 'desc';
        $term = trim($this->search);
        $like = '%'.$term.'%';

        return PermitRenewal::query()
            ->select('permit_renewals.*')
            ->join('contractors', 'contractors.id', '=', 'permit_renewals.contractor_id')
            ->with('contractor')
            ->withCount(['workers as held_count' => fn ($w) => $w->where('stage', 'approved')->whereNotNull('hold_reason')])
            ->when($term !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('permit_renewals.workorder_no', 'like', $like)
                ->orWhere('permit_renewals.eclab_no', 'like', $like)
                ->orWhere('contractors.name', 'like', $like)
                ->orWhere('contractors.clab_id', 'like', $like)
                ->orWhereHas('workers', fn ($w) => $w->where('name', 'like', $like)->orWhere('passport_no', 'like', $like)->orWhere('new_passport_no', 'like', $like))))
            ->when(isset(PermitRenewal::STAGES[$this->stage]), fn ($q) => $q->atStage($this->stage))
            ->when(isset(Tag::COLORS[$this->tag]), fn ($q) => $q->taggedBy(auth()->user(), $this->tag))
            ->when(isset(PermitRenewal::FOLLOW_UPS[$this->followUp]), fn ($q) => $q->followUp($this->followUp))
            ->when($this->waiting, fn ($q) => $q->waitingFor(auth()->user()))
            ->orderBy($column, $direction)
            ->orderByDesc('permit_renewals.id');
    }

    /** @return array<string, int> renewals at each stage (for the stage filter): after the approval, any worker's stage */
    #[Computed]
    public function stageCounts(): array
    {
        return PermitRenewal::stageCounts();
    }

    public function render()
    {
        $this->fillRowTags();

        return view('livewire.renewals.index');
    }
}
