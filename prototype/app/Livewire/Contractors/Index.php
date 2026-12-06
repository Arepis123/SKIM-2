<?php

namespace App\Livewire\Contractors;

use App\Models\Contractor;
use Flux\Flux;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
#[Title('Contractors')]
class Index extends Component
{
    use WithPagination;

    /** Columns users may sort by (guards against arbitrary column names). */
    private const SORTABLE = ['clab_id', 'name', 'state', 'pic_name', 'workers', 'status', 'registered_at', 'cidb_grade', 'cidb_expires_at', 'membership_status', 'membership_expires_at'];

    /** Filters in the "Filters" popover (counted on its badge). */
    private const ADVANCED_FILTERS = ['membership', 'state', 'grade', 'expiring'];

    /** Everything a saved view remembers. */
    private const VIEW_FIELDS = ['search', 'status', 'membership', 'state', 'grade', 'expiring'];

    /** Prototype: saved views live in the session rather than the database. */
    private const VIEWS_SESSION_KEY = 'contractors.saved_views';

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $status = '';

    #[Url(except: '')]
    public string $membership = '';

    #[Url(except: '')]
    public string $state = '';

    #[Url(except: '')]
    public string $grade = '';

    #[Url(except: false)]
    public bool $expiring = false;

    #[Url(except: 'registered_at')]
    public string $sortBy = 'registered_at';

    #[Url(except: 'desc')]
    public string $sortDirection = 'desc';

    /** Name typed into the "Save view" modal. */
    public string $viewName = '';

    public function updated(string $property): void
    {
        if (in_array($property, self::VIEW_FIELDS, true)) {
            $this->resetPage();
        }
    }

    public function sort(string $column): void
    {
        if (! in_array($column, self::SORTABLE, true)) {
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
        if (in_array($filter, self::VIEW_FIELDS, true)) {
            $this->reset($filter);
            $this->resetPage();
        }
    }

    public function clearFilters(): void
    {
        $this->reset(...self::VIEW_FIELDS);
        $this->resetPage();
    }

    public function saveView(): void
    {
        $this->validate(['viewName' => ['required', 'string', 'max:40']], [], ['viewName' => 'view name']);

        $views = $this->savedViews;
        $views[] = ['id' => (string) Str::ulid(), 'name' => trim($this->viewName), 'filters' => $this->currentFilters()];
        session([self::VIEWS_SESSION_KEY => $views]);

        $this->reset('viewName');
        unset($this->savedViews);
        Flux::modal('save-view')->close();
    }

    public function applyView(string $id): void
    {
        $view = collect($this->savedViews)->firstWhere('id', $id);

        if ($view) {
            $this->clearFilters();
            $this->fill(array_intersect_key($view['filters'], array_flip(self::VIEW_FIELDS)));
        }
    }

    public function deleteView(string $id): void
    {
        session([self::VIEWS_SESSION_KEY => collect($this->savedViews)->reject(fn ($v) => $v['id'] === $id)->values()->all()]);
        unset($this->savedViews);
    }

    #[Computed]
    public function savedViews(): array
    {
        return session(self::VIEWS_SESSION_KEY, []);
    }

    /** The saved view whose filters match the current ones exactly, if any. */
    #[Computed]
    public function activeViewId(): ?string
    {
        return collect($this->savedViews)->firstWhere('filters', $this->currentFilters())['id'] ?? null;
    }

    public function hasFilters(): bool
    {
        return $this->currentFilters() !== $this->defaultFilters();
    }

    public function advancedFilterCount(): int
    {
        return collect(self::ADVANCED_FILTERS)->filter(fn ($f) => (bool) $this->{$f})->count();
    }

    /** Chips shown under the filter bar: filter => label. */
    public function activeChips(): array
    {
        return array_filter([
            'status' => isset(Contractor::STATUSES[$this->status]) ? 'Status: '.Contractor::STATUSES[$this->status]['label'] : null,
            'membership' => isset(Contractor::MEMBERSHIP_STATUSES[$this->membership]) ? 'Membership: '.Contractor::MEMBERSHIP_STATUSES[$this->membership]['label'] : null,
            'state' => $this->state !== '' ? 'HQ: '.$this->state : null,
            'grade' => $this->grade !== '' ? 'CIDB: '.$this->grade : null,
            'expiring' => $this->expiring ? 'Expiring within 60 days' : null,
        ]);
    }

    #[Computed]
    public function contractors()
    {
        $sortBy = in_array($this->sortBy, self::SORTABLE, true) ? $this->sortBy : 'registered_at';
        $direction = $this->sortDirection === 'asc' ? 'asc' : 'desc';

        return Contractor::query()
            ->when($this->search !== '', function ($query) {
                $term = '%'.trim($this->search).'%';
                $query->where(fn ($q) => $q
                    ->where('clab_id', 'like', $term)
                    ->orWhere('name', 'like', $term)
                    ->orWhere('registration_no', 'like', $term)
                    ->orWhere('ssm_no', 'like', $term)
                    ->orWhere('pic_name', 'like', $term)
                    ->orWhere('hq_city', 'like', $term)
                    ->orWhere('address_line_1', 'like', $term)
                    ->orWhere('address_line_2', 'like', $term)
                    ->orWhere('postcode', 'like', $term)
                    ->orWhere('email', 'like', $term)
                    ->orWhere('state', 'like', $term));
            })
            ->when(array_key_exists($this->status, Contractor::STATUSES), fn ($q) => $q->where('status', $this->status))
            ->when(array_key_exists($this->membership, Contractor::MEMBERSHIP_STATUSES), fn ($q) => $q->where('membership_status', $this->membership))
            ->when($this->state !== '', fn ($q) => $q->where('state', $this->state))
            ->when($this->grade !== '', fn ($q) => $q->where('cidb_grade', $this->grade))
            ->when($this->expiring, fn ($q) => $q->where(fn ($q) => $q
                ->whereBetween('cidb_expires_at', [today(), today()->addDays(60)])
                ->orWhereBetween('membership_expires_at', [today(), today()->addDays(60)])))
            ->orderBy($sortBy, $direction)
            ->orderBy('id')
            ->paginate(10);
    }

    #[Computed]
    public function states(): array
    {
        return Contractor::query()->distinct()->orderBy('state')->pluck('state')->all();
    }

    #[Computed]
    public function grades(): array
    {
        return Contractor::query()->distinct()->orderBy('cidb_grade')->pluck('cidb_grade')->all();
    }

    #[Computed]
    public function membershipCounts(): array
    {
        return Contractor::query()->selectRaw('membership_status, count(*) as total')->groupBy('membership_status')->pluck('total', 'membership_status')->all();
    }

    #[Computed]
    public function statusCounts(): array
    {
        return Contractor::query()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status')->all();
    }

    private function currentFilters(): array
    {
        return array_map(fn ($f) => $this->{$f}, array_combine(self::VIEW_FIELDS, self::VIEW_FIELDS));
    }

    private function defaultFilters(): array
    {
        return ['search' => '', 'status' => '', 'membership' => '', 'state' => '', 'grade' => '', 'expiring' => false];
    }

    public function render()
    {
        return view('livewire.contractors.index');
    }
}
