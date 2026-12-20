<?php

namespace App\Livewire\OutsourceRenewals;

use App\Livewire\Concerns\SavesViews;
use App\Livewire\Concerns\TagsListRows;
use App\Models\OutsourceRenewal;
use App\Models\PaymentRequest;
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
 * Renewal > Outsource renewal: every renewal of outsource workers' permits, an arrival batch at a time, newest first.
 * Staff with a step of an approval chain (the renewal's or a payment request's) see what is waiting for them first. A
 * renewal opens on its own page (Show).
 */
#[Layout('layouts.app')]
#[Title('Outsource renewal')]
class Index extends Component
{
    use SavesViews;
    use TagsListRows;
    use WithPagination;

    private const SORTABLE = [
        'workorder_no' => 'outsource_renewals.id', 'batch' => 'outsource_renewals.arrival_batch_no', 'submitted_at' => 'outsource_renewals.submitted_at',
    ];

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
        return count(array_filter([isset(OutsourceRenewal::FOLLOW_UPS[$this->followUp]), $this->waiting]));
    }

    public function hasFilters(): bool
    {
        return trim($this->search) !== '' || isset(OutsourceRenewal::STAGES[$this->stage]) || isset(Tag::COLORS[$this->tag])
            || isset(OutsourceRenewal::FOLLOW_UPS[$this->followUp]) || $this->waiting;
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
        return OutsourceRenewal::waitingFor(auth()->user())->orderBy('updated_at')->get(['id', 'workorder_no', 'approval_step']);
    }

    /** Payment requests whose waiting step is the current user's, or approved and to pay for Finance. */
    #[Computed]
    public function paymentsForMe(): Collection
    {
        $user = auth()->user();

        return PaymentRequest::query()->with('renewal:id,workorder_no')
            ->where(fn (Builder $q) => $q->waitingFor($user)
                ->when($user->isSuperAdmin() || ($user->position === 'finance' && $user->canEdit('renewal')), fn (Builder $q) => $q->orWhere('payment_requests.status', 'approved')))
            ->orderBy('updated_at')->get();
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

    /** By workorder no., batch no. ("21" or "Batch 21"), nationality, or a worker's name or passport no. */
    protected function filteredRecords(): Builder
    {
        $column = self::SORTABLE[$this->sortBy] ?? 'outsource_renewals.submitted_at';
        $direction = $this->sortDirection === 'asc' ? 'asc' : 'desc';
        $term = trim($this->search);
        $like = '%'.$term.'%';
        $user = auth()->user();

        return OutsourceRenewal::query()
            ->withCount(['workers as held_count' => fn ($w) => $w->where('stage', 'approved')->whereNotNull('hold_reason')])
            ->withMin('workers as permits_end_on', 'permit_expires_at')
            ->when($term !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('outsource_renewals.workorder_no', 'like', $like)
                ->orWhere('outsource_renewals.nationality', 'like', $like)
                ->when(preg_match('/^(batch\s*)?(\d+)$/i', $term, $batch) === 1, fn ($q) => $q->orWhere('outsource_renewals.arrival_batch_no', (int) $batch[2]))
                ->orWhereHas('workers', fn ($w) => $w->where('name', 'like', $like)->orWhere('passport_no', 'like', $like))))
            ->when(isset(OutsourceRenewal::STAGES[$this->stage]), fn ($q) => $q->atStage($this->stage))
            ->when(isset(Tag::COLORS[$this->tag]), fn ($q) => $q->taggedBy($user, $this->tag))
            ->when(isset(OutsourceRenewal::FOLLOW_UPS[$this->followUp]), fn ($q) => $q->followUp($this->followUp))
            ->when($this->waiting, fn ($q) => $q->where(fn ($q) => $q->waitingFor($user)
                ->orWhereIn('outsource_renewals.id', $this->paymentsForMe->pluck('outsource_renewal_id'))))
            ->orderBy($column, $direction)
            ->orderByDesc('outsource_renewals.id');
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
