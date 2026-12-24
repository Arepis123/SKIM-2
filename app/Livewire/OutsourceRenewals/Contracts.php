<?php

namespace App\Livewire\OutsourceRenewals;

use App\Models\OutsourceRenewal;
use App\Models\OutsourceRenewalWorker;
use App\Support\OutsourceContract;
use Flux\Flux;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithoutUrlPagination;
use Livewire\WithPagination;

/**
 * New contracts for renewed outsource workers: each worker an outsource renewal renewed who is with a contractor and
 * has no contract with them since the ePass (OutsourceRenewal::contractsToMake()), all ticked. Staff pick the start
 * date and the length (usually 12 months), and SKIM makes one contract a contractor
 * (OutsourceRenewal::makeContracts()), printed for both parties to sign. Opened with ?renewal=ID from a renewal's page:
 * that renewal's workers only.
 */
#[Layout('layouts.app')]
#[Title('New Contracts')]
class Contracts extends Component
{
    use WithoutUrlPagination, WithPagination;

    private const WORKERS_PER_PAGE = 25;

    /** The latest start date: as for a local transfer's contract. */
    private const STARTS_WITHIN_DAYS = 90;

    /** The renewal whose workers are listed, or '' for every renewal's. */
    #[Url(as: 'renewal', except: '')]
    public string $renewalId = '';

    /** Worker name, passport no. or contractor. */
    public string $search = '';

    public string $startsOn = '';

    public string $months = '';

    /** @var list<string> selected renewal worker IDs */
    public array $workerIds = [];

    /** @var list<array{contract_id: int, contractor: string, workers: int}> the contracts just made, to print */
    public array $made = [];

    public function mount(): void
    {
        $this->startsOn = today()->toDateString();
        $this->months = (string) OutsourceContract::MONTHS;
        $this->chooseRenewal($this->renewalId);
    }

    public function updatedRenewalId(): void
    {
        $this->chooseRenewal($this->renewalId);
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    /** Another renewal, or all: its workers are ticked. An unknown one is all. */
    private function chooseRenewal(string $id): void
    {
        $this->renewalId = ctype_digit($id) && OutsourceRenewal::whereKey((int) $id)->exists() ? $id : '';
        $this->reset('search');
        $this->resetPage();
        unset($this->renewal);

        $this->workerIds = $this->toMake()->pluck('outsource_renewal_workers.id')->map(fn ($id) => (string) $id)->all();
    }

    #[Computed]
    public function renewal(): ?OutsourceRenewal
    {
        return $this->renewalId !== '' ? OutsourceRenewal::find((int) $this->renewalId) : null;
    }

    /**
     * The workers whose new contract is still to make: the renewal's chosen, or every renewal's.
     *
     * @return Builder<OutsourceRenewalWorker>
     */
    private function toMake(): Builder
    {
        return OutsourceRenewal::contractsToMake()
            ->when($this->renewal, fn (Builder $q) => $q->where('outsource_renewal_workers.outsource_renewal_id', $this->renewal->id));
    }

    /**
     * Renewals with workers whose new contract is still to make, and how many.
     *
     * @return Collection<int, object{id: int, workorder_no: string, workers: int}>
     */
    #[Computed]
    public function renewalOptions(): Collection
    {
        return OutsourceRenewal::contractsToMake()
            ->join('outsource_renewals', 'outsource_renewals.id', '=', 'outsource_renewal_workers.outsource_renewal_id')
            ->selectRaw('outsource_renewals.id, outsource_renewals.workorder_no, count(*) as workers')
            ->groupBy('outsource_renewals.id', 'outsource_renewals.workorder_no')
            ->orderBy('outsource_renewals.workorder_no')
            ->toBase()->get();
    }

    /** The workers listed, a page at a time, by contractor: each contractor's are one contract. */
    #[Computed]
    public function lines(): LengthAwarePaginator
    {
        $term = trim($this->search);

        return $this->toMake()
            ->join('contractors', 'contractors.id', '=', 'workers.contractor_id')
            ->select('outsource_renewal_workers.*')
            ->with(['labourWorker.contractor', 'renewal:id,workorder_no'])
            ->when($term !== '', fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->where('outsource_renewal_workers.name', 'like', "%{$term}%")
                ->orWhere('outsource_renewal_workers.passport_no', 'like', "%{$term}%")
                ->orWhere('contractors.name', 'like', "%{$term}%")))
            ->orderBy('contractors.name')->orderBy('outsource_renewal_workers.name')->orderBy('outsource_renewal_workers.id')
            ->paginate(self::WORKERS_PER_PAGE);
    }

    /**
     * The workers ticked, if their contract is still to make.
     *
     * @return Collection<int, OutsourceRenewalWorker>
     */
    #[Computed]
    public function picked(): Collection
    {
        return OutsourceRenewal::contractsToMake()->whereIn('outsource_renewal_workers.id', array_map('intval', $this->workerIds))
            ->select('outsource_renewal_workers.*')->with('labourWorker')->get();
    }

    /** The day the latest ticked worker's ePass came: no contract starts before it. */
    #[Computed]
    public function earliestStart(): ?Carbon
    {
        return $this->picked->max('epass_received_at');
    }

    /** The last day of the contract as chosen, or null while the date or length isn't valid. */
    #[Computed]
    public function contractEnd(): ?Carbon
    {
        $months = (int) $this->months;
        $startsOn = $this->startDate();

        return $startsOn && $months >= 1 && $months <= OutsourceContract::MAX_MONTHS ? OutsourceContract::end($startsOn, $months) : null;
    }

    public function startDate(): ?Carbon
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->startsOn) ? rescue(fn () => Carbon::parse($this->startsOn), null, false) : null;
    }

    /** The contracts the ticked workers make: one a contractor. */
    #[Computed]
    public function contractorsPicked(): int
    {
        return $this->picked->pluck('labourWorker.contractor_id')->unique()->count();
    }

    public function submit(): void
    {
        $ids = array_values(array_unique(array_map('intval', $this->workerIds)));
        $earliest = $this->earliestStart;
        $latest = today()->addDays(self::STARTS_WITHIN_DAYS);

        $this->validate([
            'workerIds' => ['required', 'array', 'min:1', function (string $attribute, mixed $value, \Closure $fail) use ($ids) {
                if ($this->picked->count() !== count($ids)) {
                    $fail('One of the selected workers has a contract made already, or can no longer have one. Check the list and try again.');
                }
            }],
            'startsOn' => ['required', 'date', ...($earliest ? ['after_or_equal:'.$earliest->toDateString()] : []), 'before_or_equal:'.$latest->toDateString()],
            'months' => ['required', 'integer', 'min:1', 'max:'.OutsourceContract::MAX_MONTHS],
        ], [
            'workerIds.required' => 'Select at least one worker.',
            'startsOn.after_or_equal' => 'A contract cannot start before the ePass came ('.$earliest?->format('d M Y').').',
            'startsOn.before_or_equal' => 'The contract must start within '.self::STARTS_WITHIN_DAYS.' days.',
            'months.max' => 'A contract runs '.OutsourceContract::MAX_MONTHS.' months at most.',
        ], ['startsOn' => 'start date', 'months' => 'contract length']);

        $startsOn = Carbon::parse($this->startsOn);
        if ($problem = OutsourceRenewal::contractProblem($this->picked, $startsOn, (int) $this->months)) {
            $this->addError('months', $problem);

            return;
        }

        $made = OutsourceRenewal::makeContracts(auth()->user(), $startsOn, (int) $this->months, $ids);

        $this->made = $made->all();
        $this->workerIds = [];
        $this->resetPage();
        unset($this->picked, $this->lines, $this->renewalOptions, $this->earliestStart, $this->contractorsPicked);

        $workers = $made->sum('workers');
        Flux::toast(variant: 'success', text: $made->count() === 1
            ? "Contract made for {$workers} ".str('worker')->plural($workers).'. Print it for both parties to sign.'
            : "{$made->count()} contracts made for {$workers} workers, one for each contractor. Print them for both parties to sign.");
    }

    public function render()
    {
        return view('livewire.outsource-renewals.contracts');
    }
}
