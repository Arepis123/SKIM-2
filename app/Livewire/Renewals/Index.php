<?php

namespace App\Livewire\Renewals;

use App\Livewire\Concerns\ArrangesColumns;
use App\Livewire\Concerns\ExportsList;
use App\Livewire\Concerns\SavesViews;
use App\Livewire\Concerns\TagsListRows;
use App\Models\PermitRenewal;
use App\Models\Tag;
use App\Support\Lists\PermitRenewalList;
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
 * (with its eCLAB no.), newest first. Staff who mark renewals as processed, and approvers, see how many wait for them
 * above it. The dashboard's rows open it filtered by stage or by what to follow up. A renewal opens on its own page
 * (Show). The gear menu exports the list in the queue, or lets each user pick and arrange its columns
 * (PermitRenewalList has the list's rules and columns).
 */
#[Layout('layouts.app')]
#[Title('PLKS Renewal')]
class Index extends Component
{
    use ArrangesColumns, ExportsList, SavesViews, TagsListRows, WithPagination;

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
        if (! array_key_exists($column, PermitRenewalList::SORTABLE)) {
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

    /** @return array<string, string> the filters set, besides the search: for the export's notice */
    public function activeChips(): array
    {
        return array_filter([
            'stage' => isset(PermitRenewal::STAGES[$this->stage]) ? 'Stage: '.PermitRenewal::STAGES[$this->stage]['label'] : null,
            'tag' => isset(Tag::COLORS[$this->tag]) ? 'Tag: '.Tag::COLORS[$this->tag] : null,
            'followUp' => PermitRenewal::FOLLOW_UPS[$this->followUp] ?? null,
            'waiting' => $this->waiting ? 'Waiting for you' : null,
        ]);
    }

    /** The callout's button: only the renewals waiting for you. */
    public function showWaiting(): void
    {
        $this->reset(...self::FILTERS);
        $this->waiting = true;
        $this->resetPage();
    }

    /** Drafts ready for the current user to process, and rejected ones for them to close off, longest waiting first. */
    #[Computed]
    public function waitingForMe(): Collection
    {
        return PermitRenewal::waitingFor(auth()->user())->orderBy('updated_at')->get(['id', 'workorder_no', 'status']);
    }

    /** Renewals in approval at a step the current user decides, in Notifications, longest waiting first. */
    #[Computed]
    public function waitingForDecision(): Collection
    {
        return PermitRenewal::waitingForDecisionBy(auth()->user())->orderBy('processed_at')->get(['id', 'workorder_no']);
    }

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
        return PermitRenewalList::query($this->listFilters(), auth()->user())->with(PermitRenewalList::relations($this->shownColumns));
    }

    // ----- Gear menu: Export and Edit columns -----

    protected function listDefinition(): string
    {
        return PermitRenewalList::class;
    }

    /** @return array{search: string, stage: string, tag: string, followUp: string, waiting: bool, sortBy: string, sortDirection: string} */
    protected function listFilters(): array
    {
        return [
            'search' => $this->search, 'stage' => $this->stage, 'tag' => $this->tag, 'followUp' => $this->followUp,
            'waiting' => $this->waiting, 'sortBy' => $this->sortBy, 'sortDirection' => $this->sortDirection,
        ];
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
