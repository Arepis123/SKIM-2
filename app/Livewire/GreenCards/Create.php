<?php

namespace App\Livewire\GreenCards;

use App\Livewire\Concerns\SearchesContractors;
use App\Models\Contractor;
use App\Models\GreenCardReplacement;
use App\Models\OutsourceRenewal;
use App\Models\Worker;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection as BaseCollection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithoutUrlPagination;
use Livewire\WithPagination;

/**
 * Renewal > Green Card > New: green cards to replace for one contractor's workers, Normal or outsource, all for the same
 * reason (GreenCardReplacement::REASONS). Each worker ticked gets a replacement of their own. The workers are listed 10 a
 * page; those ticked stay so on other pages. One in an open renewal can be ticked, with a note: the renewal renews the
 * green card, so staff judge. Opened with ?contractor=ID to start from a contractor.
 */
#[Layout('layouts.app')]
#[Title('New Green Card Replacement')]
class Create extends Component
{
    use SearchesContractors, WithoutUrlPagination, WithPagination;

    /** Workers listed on a page of the table. */
    private const WORKERS_PER_PAGE = 10;

    /** Null for a moment when the picker's x clears it. */
    public ?string $contractorId = '';

    /** What is typed in the contractor picker. */
    public string $contractorSearch = '';

    /** A GreenCardReplacement::REASONS key. */
    public string $reason = 'lost';

    /** The ref. no. of what the contractor paid CLAB: needed for a lost card (GreenCardReplacement::contractorPaysFirst()). */
    public string $paymentRef = '';

    /** Nullable: the date picker sends null when it is cleared. */
    public ?string $openedOn = null;

    public string $note = '';

    /** @var list<string> the IDs of the workers ticked */
    public array $workerIds = [];

    public string $search = '';

    public bool $includeInactive = false;

    public function mount(): void
    {
        $this->openedOn = today()->toDateString();
        $contractor = $this->contractors()->find((int) request()->query('contractor'));
        $this->contractorId = $contractor ? (string) $contractor->id : '';
    }

    /** Another contractor: another list of workers. */
    public function updatedContractorId(): void
    {
        $this->contractorId ??= '';
        $this->reset('workerIds', 'search', 'paymentRef');
        $this->resetValidation();
        $this->resetPage();
        unset($this->contractor, $this->workers);
    }

    public function updatedReason(): void
    {
        abort_unless(isset(GreenCardReplacement::REASONS[$this->reason]), 400);
        $this->resetValidation();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    /** Inactive workers out of the list again: unticked too. */
    public function updatedIncludeInactive(): void
    {
        $this->resetPage();
        $this->workerIds = $this->selectableIds();
    }

    /** Contractors with workers, CLAB too: an outsource worker may be back with it. */
    private function contractors(): Builder
    {
        return Contractor::includingClab()->whereIn('contractors.id', Worker::query()->whereNotNull('contractor_id')->select('contractor_id'));
    }

    #[Computed]
    public function contractorOptions(): Collection
    {
        return $this->contractorOptionsFor($this->contractors(), $this->contractorSearch, (string) $this->contractorId);
    }

    #[Computed]
    public function contractor(): ?Contractor
    {
        return (int) $this->contractorId ? $this->contractors()->find((int) $this->contractorId) : null;
    }

    /** The contractor pays CLAB before this is opened. */
    public function paysFirst(): bool
    {
        return GreenCardReplacement::contractorPaysFirst($this->reason, $this->contractor);
    }

    /** @return LengthAwarePaginator<int, Worker> the contractor's workers, a page at a time: active first, by name */
    #[Computed]
    public function workers(): LengthAwarePaginator
    {
        if (! $this->contractor) {
            return new LengthAwarePaginator([], 0, self::WORKERS_PER_PAGE);
        }
        $term = trim($this->search);

        return Worker::query()->where('contractor_id', $this->contractor->id)
            ->when(! $this->includeInactive, fn (Builder $query) => $query->where('status', 'active'))
            ->when($term !== '', fn (Builder $query) => $query->where(fn (Builder $q) => $q->where('name', 'like', "%{$term}%")
                ->orWhere('passport_no', 'like', "%{$term}%")->orWhere('permit_no', 'like', "%{$term}%")))
            ->orderByRaw("status <> 'active'")->orderBy('name')->orderBy('id')->paginate(self::WORKERS_PER_PAGE);
    }

    /** @return BaseCollection<int, GreenCardReplacement> the replacement still going on of the workers on this page, by worker ID: they can't be ticked */
    #[Computed]
    public function ongoing(): BaseCollection
    {
        return GreenCardReplacement::query()->inProgress()->whereIn('worker_id', $this->workers->getCollection()->pluck('id'))->get()->toBase()->keyBy('worker_id');
    }

    /** @return array<int, true> the workers in an open renewal, by ID */
    #[Computed]
    public function renewing(): array
    {
        return array_fill_keys(OutsourceRenewal::workerIdsInOpenRenewals(), true);
    }

    /** @return list<string> those ticked who can have a replacement opened, and are in the list */
    private function selectableIds(): array
    {
        $ids = array_map('intval', $this->workerIds);
        $can = $ids === [] || ! $this->contractor ? collect() : GreenCardReplacement::workersOf($this->contractor)->whereKey($ids)
            ->when(! $this->includeInactive, fn (Builder $query) => $query->where('status', 'active'))->pluck('workers.id')->flip();

        return collect($ids)->unique()->filter(fn (int $id) => isset($can[$id]))->map(fn (int $id) => (string) $id)->values()->all();
    }

    public function submit()
    {
        $this->paymentRef = trim($this->paymentRef);
        $this->validate([
            'contractorId' => ['required', fn (string $attribute, mixed $value, Closure $fail) => $this->contractor ?: $fail('Choose the contractor.')],
            'reason' => ['required', Rule::in(array_keys(GreenCardReplacement::REASONS))],
            'paymentRef' => [$this->paysFirst() ? 'required' : 'nullable', 'string', 'max:50'],
            'openedOn' => ['required', 'date', 'before_or_equal:today'],
            'note' => ['nullable', 'string', 'max:255'],
            'workerIds' => ['required', 'array', fn (string $attribute, mixed $value, Closure $fail) => count($this->selectableIds()) === count(array_unique($this->workerIds))
                ?: $fail('A worker ticked has another replacement going on since. Reload the page and try again.')],
        ], [
            'contractorId.required' => 'Choose the contractor.',
            'paymentRef.required' => 'Key in the ref. no. of what the contractor paid CLAB.',
            'workerIds.required' => 'Tick at least one worker.',
        ], ['paymentRef' => 'contractor\'s payment ref. no.', 'openedOn' => 'date']);

        $replacements = GreenCardReplacement::openFor(auth()->user(), $this->contractor, array_map('intval', $this->selectableIds()), $this->reason,
            Carbon::parse($this->openedOn), $this->paymentRef, $this->note);

        $one = $replacements->count() === 1;
        session()->flash('toast', ($one ? "Green card replacement {$replacements->first()->workorder_no} opened." : "{$replacements->count()} green card replacements opened.").' Next: request the payment.');

        return $this->redirect($one ? route('green-cards.show', $replacements->first()) : route('green-cards.index'), navigate: true);
    }

    public function render(): View
    {
        return view('livewire.green-cards.create');
    }
}
