<?php

namespace App\Livewire\LocalTransfers;

use App\Livewire\Concerns\SearchesContractors;
use App\Models\ApprovalRequest;
use App\Models\Contractor;
use App\Models\LocalTransfer;
use App\Models\Worker;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * New local transfer: some of one contractor's workers move to another contractor. Submitting it sends it for approval
 * (Configuration > Approval Steps); staff do the handover once approved. Staff choose the worker type first: Normal
 * (the contractor's own workers, for good) or Outsource (on CLAB's contract, usually a year; see LocalTransfer).
 * CLAB (Contractor::CLAB_ID) is listed first on both sides: a transfer to CLAB returns workers, one from CLAB
 * places workers it holds.
 * Opened with ?from=CONTRACTOR_ID or ?worker=WORKER_ID to start from a contractor or a worker.
 *
 * Editing a draft (local-transfers.edit), one returned for correction or taken back: the same form, filled in, which
 * sends it for approval again. Everything is checked again, as for a new one; its own workers don't count as being in
 * another transfer, and those who can no longer go are left out and named (leftOut).
 */
#[Layout('layouts.app')]
class Create extends Component
{
    use SearchesContractors;

    /** The draft being edited. */
    #[Locked]
    public ?int $editingId = null;

    /**
     * Workers of the draft who can no longer be transferred, so were left out: their names, with why.
     *
     * @var list<string>
     */
    #[Locked]
    public array $leftOut = [];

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

    public function mount(?LocalTransfer $transfer = null): void
    {
        if ($transfer?->exists) {
            abort_unless($transfer->isDraft(), 403, 'Only a draft transfer can be edited.');
            $this->fillFrom($transfer);

            return;
        }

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

    /** The draft as it is, with the workers who can still go. */
    private function fillFrom(LocalTransfer $transfer): void
    {
        $this->fill([
            'editingId' => $transfer->id,
            'fromId' => (string) $transfer->from_contractor_id,
            'toId' => (string) $transfer->to_contractor_id,
            'workerType' => $transfer->worker_type,
            'reason' => (string) $transfer->reason,
        ]);

        $can = $this->candidates()->pluck('id')->diff(array_keys($this->unavailable));
        [$staying, $left] = $transfer->workers->partition(fn (Worker $worker) => $can->contains($worker->id));

        $this->workerIds = $staying->map(fn (Worker $worker) => (string) $worker->id)->values()->all();
        $this->leftOut = $left->map(fn (Worker $worker) => $worker->name.' ('
            .($transfer->workerChange($worker) ?? mb_lcfirst((string) $this->unavailable[$worker->id])).')')->values()->all();
    }

    #[Computed]
    public function editing(): ?LocalTransfer
    {
        return $this->editingId ? LocalTransfer::find($this->editingId) : null;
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

        $openIds = LocalTransfer::workerIdsInOpenTransfers($this->editingId);

        return $this->candidates()->get()
            ->mapWithKeys(fn (Worker $worker) => [$worker->id => LocalTransfer::workerProblem($worker, $openIds, $this->toContractor)])
            ->filter()->all();
    }

    /** Sends a new transfer for approval, or a draft for approval again. */
    public function submit()
    {
        $editing = $this->editing;
        abort_if($this->editingId && ! $editing?->isDraft(), 403, 'Only a draft transfer can be edited.');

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

        $workerIds = array_map('intval', $this->workerIds);
        $details = [
            'from_contractor_id' => $this->fromContractor->id,
            'to_contractor_id' => $this->toContractor->id,
            'worker_type' => $this->workerType,
            'reason' => trim($this->reason),
        ];

        if ($editing) {
            abort_unless($editing->sendAgain(auth()->user(), $details, $workerIds), 403, 'Only a draft transfer can be edited.');
            $transfer = $editing;
        } else {
            $transfer = DB::transaction(function () use ($details, $workerIds) {
                $transfer = LocalTransfer::create($details + [
                    'reference_no' => LocalTransfer::nextReferenceNo(),
                    'workers_count' => count($workerIds),
                    'status' => 'requested',
                    'requested_by_id' => auth()->id(),
                    'requested_by_name' => auth()->user()->name,
                    'submitted_at' => today(),
                ]);
                $transfer->workers()->attach($workerIds);
                ApprovalRequest::send($transfer, auth()->user());

                return $transfer;
            });
        }

        session()->flash('toast', "Local transfer {$transfer->reference_no} sent for approval".($editing ? ' again' : '').": {$transfer->approvalRequest->sentToLabel()}.");

        return $this->redirect($editing ? route('local-transfers.show', $transfer) : route('local-transfers.index'), navigate: true);
    }

    public function render()
    {
        return view('livewire.local-transfers.create')->title($this->editingId ? 'Edit Local Transfer' : 'New Local Transfer');
    }
}
