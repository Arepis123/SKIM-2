<?php

namespace App\Livewire\LocalTransfers;

use App\Livewire\Concerns\SearchesContractors;
use App\Models\Contractor;
use App\Models\LocalTransfer;
use App\Models\Worker;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * New local transfer: some of one contractor's workers move to another contractor. HOU Operation verify it, then
 * the CEO approves it; staff do the handover once approved. Staff choose the worker type first: Normal (the
 * contractor's own workers, for good) or Outsource (on CLAB's contract, usually a year; see LocalTransfer).
 * CLAB (Contractor::CLAB_ID) is listed first on both sides: a transfer to CLAB returns workers, one from CLAB
 * places workers it holds.
 * Opened with ?from=CONTRACTOR_ID or ?worker=WORKER_ID to start from a contractor or a worker.
 */
#[Layout('layouts.app')]
#[Title('New local transfer')]
class Create extends Component
{
    use SearchesContractors;

    public string $fromId = '';

    public string $toId = '';

    /** What is typed in the From and To pickers. */
    public string $fromSearch = '';

    public string $toSearch = '';

    /** "normal" or "outsource" (Worker::TYPES): which of the sending contractor's workers can be picked. */
    public string $workerType = '';

    public string $reason = '';

    /** @var array<int, string> Selected worker IDs. */
    public array $workerIds = [];

    public string $search = '';

    public function mount(): void
    {
        if ($worker = Worker::find((int) request()->query('worker'))) {
            $this->fromId = (string) $worker->contractor_id;
            $this->workerType = $worker->type;
            if (! LocalTransfer::workerProblem($worker, LocalTransfer::workerIdsInOpenTransfers())) {
                $this->workerIds = [(string) $worker->id];
            }
        } elseif ($from = Contractor::includingClab()->find((int) request()->query('from'))) {
            $this->fromId = (string) $from->id;
        }
    }

    /** A different sending contractor means a different list of workers. */
    public function updatedFromId(): void
    {
        $this->reset('workerIds', 'search');

        if ($this->toId === $this->fromId) {
            $this->reset('toId');
        }
    }

    /** So does a different worker type. */
    public function updatedWorkerType(): void
    {
        $this->reset('workerIds', 'search');
    }

    /** The workers to choose from: the sending contractor's active workers of the chosen type. */
    private function candidates()
    {
        return $this->fromContractor->workerRecords()->where('status', 'active')->where('type', $this->workerType);
    }

    /** Contractors with workers who could be transferred, CLAB (the workers it holds) first. */
    #[Computed]
    public function fromOptions(): Collection
    {
        return $this->contractorOptionsFor(
            Contractor::includingClab()->whereIn('contractors.id', Worker::where('status', 'active')->select('contractor_id')),
            $this->fromSearch, $this->fromId);
    }

    /** Only an active contractor can take workers. CLAB, first, takes workers back. */
    #[Computed]
    public function toOptions(): Collection
    {
        return $this->contractorOptionsFor(
            Contractor::includingClab()->where('status', 'active')->when($this->fromId, fn ($q) => $q->whereKeyNot((int) $this->fromId)),
            $this->toSearch, $this->toId);
    }

    #[Computed]
    public function fromContractor(): ?Contractor
    {
        return $this->fromId ? Contractor::includingClab()->find((int) $this->fromId) : null;
    }

    #[Computed]
    public function toContractor(): ?Contractor
    {
        return $this->toId ? Contractor::includingClab()->find((int) $this->toId) : null;
    }

    /** The sending contractor's active workers of the chosen type (only they can be transferred). */
    #[Computed]
    public function workers(): Collection
    {
        if (! $this->fromContractor || ! isset(Worker::TYPES[$this->workerType])) {
            return new Collection;
        }

        $term = trim($this->search);

        return $this->candidates()
            ->when($term !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('name', 'like', "%{$term}%")
                ->orWhere('passport_no', 'like', "%{$term}%")
                ->orWhere('permit_no', 'like', "%{$term}%")
                ->orWhere('nationality', 'like', "%{$term}%")))
            ->get();
    }

    /**
     * The sending contractor's active workers who can't be transferred now, with the reason.
     *
     * @return array<int, string> worker ID => reason
     */
    #[Computed]
    public function unavailable(): array
    {
        if (! $this->fromContractor || ! isset(Worker::TYPES[$this->workerType])) {
            return [];
        }

        $openIds = LocalTransfer::workerIdsInOpenTransfers();

        return $this->candidates()->get()
            ->mapWithKeys(fn (Worker $worker) => [$worker->id => LocalTransfer::workerProblem($worker, $openIds, $this->toContractor)])
            ->filter()->all();
    }

    public function submit()
    {
        $this->validate([
            'fromId' => ['required', Rule::exists('contractors', 'id')],
            'toId' => ['required', Rule::exists('contractors', 'id'), function (string $attribute, mixed $value, \Closure $fail) {
                if ($problem = LocalTransfer::contractorProblem($this->fromContractor, $this->toContractor)) {
                    $fail($problem);
                }
            }],
            'workerType' => ['required', Rule::in(array_keys(Worker::TYPES))],
            'reason' => ['required', 'string', 'max:255'],
            'workerIds' => ['required', 'array', 'min:1'],
            'workerIds.*' => [
                Rule::exists('workers', 'id')->where('contractor_id', (int) $this->fromId)->where('status', 'active')->where('type', $this->workerType),
                Rule::notIn(array_keys($this->unavailable)),
            ],
        ], [
            'workerIds.required' => 'Select at least one worker.',
            'workerType.required' => 'Choose the worker type: Normal or Outsource.',
            'workerIds.*.exists' => 'One of the selected workers is no longer an active '.mb_strtolower(Worker::TYPES[$this->workerType] ?? '').' worker of this contractor.',
            'workerIds.*.not_in' => 'One of the selected workers can no longer be transferred. Check the list and try again.',
        ], [
            'fromId' => 'contractor to transfer from',
            'toId' => 'contractor to transfer to',
            'workerType' => 'worker type',
        ]);

        $transfer = DB::transaction(function () {
            $transfer = LocalTransfer::create([
                'from_contractor_id' => $this->fromContractor->id,
                'to_contractor_id' => $this->toContractor->id,
                'reference_no' => LocalTransfer::nextReferenceNo(),
                'workers_count' => count($this->workerIds),
                'worker_type' => $this->workerType,
                'reason' => trim($this->reason),
                'status' => 'requested',
                'requested_by_id' => auth()->id(),
                'approval_step' => 'hou_verified',
                'submitted_at' => today(),
            ]);
            $transfer->workers()->attach(array_map('intval', $this->workerIds));

            return $transfer;
        });

        $transfer->sendToHou(auth()->user());
        session()->flash('toast', "Local transfer {$transfer->reference_no} sent to HOU Operation to verify. The CEO approves it next.");

        return $this->redirect(route('local-transfers.index'), navigate: true);
    }

    public function render()
    {
        return view('livewire.local-transfers.create');
    }
}
