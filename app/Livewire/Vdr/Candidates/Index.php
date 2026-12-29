<?php

namespace App\Livewire\Vdr\Candidates;

use App\Livewire\Concerns\SavesViews;
use App\Livewire\Concerns\ViewOnlyInModule;
use App\Models\VdrBiodata;
use Flux\Flux;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * VDR > Candidates: everyone who can be applied for in a batch, or has been, with the batch they are in. Staff add
 * them one by one (Form) or upload a file (Import), correct them until their batch is received, and delete one who is
 * in no batch (VdrBiodata has the rules).
 */
#[Layout('layouts.app')]
#[Title('Candidates')]
class Index extends Component implements ViewOnlyInModule
{
    use SavesViews;
    use WithPagination;

    private const SORTABLE = [
        'name' => 'vdr_biodata.name', 'passport_no' => 'vdr_biodata.passport_no', 'nationality' => 'vdr_biodata.nationality',
        'passport_expires_at' => 'vdr_biodata.passport_expires_at', 'received_at' => 'vdr_biodata.received_at',
    ];

    private const FILTERS = ['search', 'country', 'type', 'state'];

    #[Url(except: '')]
    public string $search = '';

    /** One of VdrBiodata::COUNTRIES. */
    #[Url(except: '')]
    public string $country = '';

    /** A VdrBiodata::TYPES key. */
    #[Url(except: '')]
    public string $type = '';

    /** A VdrBiodata::STATES key. */
    #[Url(except: '')]
    public string $state = '';

    #[Url(except: 'received_at')]
    public string $sortBy = 'received_at';

    #[Url(except: 'desc')]
    public string $sortDirection = 'desc';

    /** The candidate to delete. */
    public ?int $deletingId = null;

    public function viewOnlyModule(): string
    {
        return 'vdr';
    }

    public function viewOnlyActions(): array
    {
        return ['sort', 'clearFilters', 'saveView', 'applyView', 'deleteView', 'gotoPage', 'nextPage', 'previousPage', 'setPage'];
    }

    public function viewOnlyProperties(): array
    {
        return [...self::FILTERS, 'viewName'];
    }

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

    /** @return list<string> the search and filters */
    protected function savedViewFields(): array
    {
        return self::FILTERS;
    }

    public function hasFilters(): bool
    {
        return trim($this->search) !== '' || in_array($this->country, VdrBiodata::COUNTRIES, true) || isset(VdrBiodata::TYPES[$this->type]) || isset(VdrBiodata::STATES[$this->state]);
    }

    /** The candidates the search, country and biodata leave: name, passport no. or reference no. */
    private function query(): Builder
    {
        $term = '%'.trim($this->search).'%';

        return VdrBiodata::query()
            ->when(trim($this->search) !== '', fn (Builder $q) => $q->whereAny(['name', 'passport_no', 'reference_no'], 'like', $term))
            ->when(in_array($this->country, VdrBiodata::COUNTRIES, true), fn (Builder $q) => $q->where('nationality', $this->country))
            ->when(isset(VdrBiodata::TYPES[$this->type]), fn (Builder $q) => $q->where('type', $this->type));
    }

    #[Computed]
    public function candidates(): LengthAwarePaginator
    {
        return $this->query()
            ->with(['contractor', 'recruiter', 'batchWorker.batch.approvalRequest.steps'])
            ->when(isset(VdrBiodata::STATES[$this->state]), fn (Builder $q) => $q->inState($this->state))
            ->orderBy(self::SORTABLE[$this->sortBy] ?? 'vdr_biodata.received_at', $this->sortDirection === 'asc' ? 'asc' : 'desc')
            ->orderByDesc('vdr_biodata.id')
            ->paginate(15);
    }

    /** @return array<string, int> candidates in each state (for the filter), with the search and other filters applied */
    #[Computed]
    public function stateCounts(): array
    {
        return collect(VdrBiodata::STATES)->map(fn (string $label, string $state) => $this->query()->inState($state)->count())->all();
    }

    /** Asks first. */
    public function startDelete(int $id): void
    {
        abort_if(VdrBiodata::findOrFail($id)->batchWorker()->exists(), 400);
        $this->deletingId = $id;
        Flux::modal('candidate-delete')->show();
    }

    public function delete(): void
    {
        $candidate = VdrBiodata::findOrFail($this->deletingId);
        $why = $candidate->remove();

        Flux::modal('candidate-delete')->close();
        $why === null
            ? Flux::toast(variant: 'success', text: "Candidate {$candidate->name} ({$candidate->reference_no}) deleted.")
            : Flux::toast(variant: 'warning', text: $why);
        $this->reset('deletingId');
        unset($this->candidates, $this->stateCounts);
    }

    public function render(): View
    {
        return view('livewire.vdr.candidates.index', [
            'deleting' => $this->deletingId ? VdrBiodata::find($this->deletingId) : null,
        ]);
    }
}
