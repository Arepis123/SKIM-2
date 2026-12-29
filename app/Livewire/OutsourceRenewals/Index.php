<?php

namespace App\Livewire\OutsourceRenewals;

use App\Livewire\Concerns\ArrangesColumns;
use App\Livewire\Concerns\ExportsList;
use App\Livewire\Concerns\SavesViews;
use App\Livewire\Concerns\TagsListRows;
use App\Models\OutsourceRenewal;
use App\Models\PaymentRequest;
use App\Models\Tag;
use App\Support\Lists\OutsourceRenewalList;
use Flux\Flux;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection as BaseCollection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Renewal > Outsource renewal: every renewal of outsource workers' permits, an arrival batch at a time, newest first.
 * Staff who mark renewals as processed or payments as paid, and approvers, see how many wait for them above it. A renewal
 * opens on its own page (Show). The gear menu exports the list in the queue, or lets each user pick and arrange its
 * columns (OutsourceRenewalList has the list's rules and columns).
 */
#[Layout('layouts.app')]
#[Title('Outsource Renewal')]
class Index extends Component
{
    use ArrangesColumns, ExportsList, SavesViews, TagsListRows, WithPagination;

    private const FILTERS = ['search', 'stage', 'tag', 'followUp', 'waiting'];

    #[Url(except: '')]
    public string $search = '';

    /** An OutsourceRenewal::STAGES key. */
    #[Url(except: '')]
    public string $stage = '';

    /** An OutsourceRenewal::FOLLOW_UPS key, from the dashboard. */
    #[Url(except: '')]
    public string $followUp = '';

    /** Renewals waiting for the current user's step, or with a payment request waiting for it. */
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
        if (! array_key_exists($column, OutsourceRenewalList::SORTABLE)) {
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
        return count(array_filter([isset(OutsourceRenewal::FOLLOW_UPS[$this->followUp]), $this->waiting]));
    }

    public function hasFilters(): bool
    {
        return trim($this->search) !== '' || isset(OutsourceRenewal::STAGES[$this->stage]) || isset(Tag::COLORS[$this->tag])
            || isset(OutsourceRenewal::FOLLOW_UPS[$this->followUp]) || $this->waiting;
    }

    /** @return array<string, string> the filters set, besides the search: for the export's notice */
    public function activeChips(): array
    {
        return array_filter([
            'stage' => isset(OutsourceRenewal::STAGES[$this->stage]) ? 'Stage: '.OutsourceRenewal::STAGES[$this->stage]['label'] : null,
            'tag' => isset(Tag::COLORS[$this->tag]) ? 'Tag: '.Tag::COLORS[$this->tag] : null,
            'followUp' => OutsourceRenewal::FOLLOW_UPS[$this->followUp] ?? null,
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

    /** Renewals with FOMEMA started for the current user to process, and rejected ones for them to close off, longest waiting first. */
    #[Computed]
    public function waitingForMe(): Collection
    {
        return OutsourceRenewal::waitingFor(auth()->user())->orderBy('updated_at')->get(['id', 'workorder_no', 'status']);
    }

    /** Payment requests approved, for the current user to mark paid, longest waiting first. */
    #[Computed]
    public function paymentsForMe(): Collection
    {
        return PaymentRequest::toPayBy(auth()->user())->orderBy('updated_at')->get(['id', 'reference_no']);
    }

    /**
     * What is in approval at a step the current user decides, in Notifications, by reference: renewals, then payment requests.
     *
     * @return BaseCollection<int, string>
     */
    #[Computed]
    public function waitingForDecision(): BaseCollection
    {
        return OutsourceRenewal::waitingForDecisionBy(auth()->user())->orderBy('processed_at')->pluck('workorder_no')->toBase()
            ->concat(PaymentRequest::waitingForDecisionBy(auth()->user())->orderBy('updated_at')->pluck('reference_no'));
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
        return OutsourceRenewalList::query($this->listFilters(), auth()->user())->with(OutsourceRenewalList::relations($this->shownColumns));
    }

    // ----- Gear menu: Export and Edit columns -----

    protected function listDefinition(): string
    {
        return OutsourceRenewalList::class;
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
        return OutsourceRenewal::stageCounts();
    }

    public function render()
    {
        $this->fillRowTags();

        return view('livewire.outsource-renewals.index');
    }
}
