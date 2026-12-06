<?php

namespace App\Livewire\Labour;

use App\Models\ApprovalRequest;
use App\Models\LeaveApplication;
use App\Models\Worker;
use Flux\Flux;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

/**
 * Labour > Leave application: workers applying for leave to return to their home country.
 * Staff record the application and it goes to Management, who approve or reject it from their approval
 * list (confirmed by CLAB, 7 Dec 2026). Once approved, staff print CLAB's letter for Immigration.
 * Any staff user may edit a pending application, mark a worker returned or cancel.
 */
#[Layout('layouts.app')]
#[Title('Leave applications')]
class LeaveApplications extends Component
{
    use WithFileUploads;
    use WithPagination;

    private const SORTABLE = [
        'reference_no' => 'leave_applications.reference_no', 'worker' => 'workers.name', 'contractor' => 'contractors.name',
        'leave_from' => 'leave_applications.leave_from', 'return_by' => 'leave_applications.return_by', 'applied_at' => 'leave_applications.applied_at',
    ];

    private const ADVANCED_FILTERS = ['reason', 'upcoming'];

    private const FILTERS = ['search', 'status', 'reason', 'upcoming'];

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $status = '';

    #[Url(except: '')]
    public string $reason = '';

    #[Url(except: false)]
    public bool $upcoming = false;

    #[Url(except: 'applied_at')]
    public string $sortBy = 'applied_at';

    #[Url(except: 'desc')]
    public string $sortDirection = 'desc';

    /** Leave form (new application, or editing a pending one: $editingId). */
    public ?int $editingId = null;

    public string $workerQuery = '';

    public ?int $workerId = null;

    public string $leaveReason = '';

    public string $destination = '';

    public string $leaveFrom = '';

    public string $returnBy = '';

    public string $transport = '';

    public string $exitPoint = '';

    /** Ticket or other supporting file (PDF or image). */
    public $attachment = null;

    /** Editing: drop the file already on the application. */
    public bool $removeAttachment = false;

    /** Application open in the "View" flyout, or being approved / rejected / returned / cancelled. */
    public ?int $viewingId = null;

    public ?int $actingId = null;

    public string $decisionNote = '';

    public string $returnedOn = '';

    /**
     * "Apply for leave" from All labours arrives with ?apply=WORKER_ID (search: ?apply=new, no worker yet);
     * a notification or search result with ?view=APPLICATION_ID.
     */
    public function mount(): void
    {
        if (($id = (int) request()->query('apply')) && Worker::whereKey($id)->exists()) {
            $this->startApplication($id);
        } elseif (request()->query('apply') === 'new') {
            $this->startApplication();
        }

        if (($id = (int) request()->query('view')) && LeaveApplication::whereKey($id)->exists()) {
            $this->showApplication($id);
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

    public function removeFilter(string $filter): void
    {
        if (in_array($filter, self::FILTERS, true)) {
            $this->reset($filter);
            $this->resetPage();
        }
    }

    public function clearFilters(): void
    {
        $this->reset(...self::FILTERS);
        $this->resetPage();
    }

    public function hasFilters(): bool
    {
        return $this->search !== '' || $this->status !== '' || $this->advancedFilterCount() > 0;
    }

    public function advancedFilterCount(): int
    {
        return collect(self::ADVANCED_FILTERS)->filter(fn ($f) => (bool) $this->{$f})->count();
    }

    public function activeChips(): array
    {
        return array_filter([
            'status' => isset(LeaveApplication::STATUSES[$this->status]) ? 'Status: '.LeaveApplication::STATUSES[$this->status]['label'] : null,
            'reason' => $this->reason !== '' ? 'Reason: '.$this->reason : null,
            'upcoming' => $this->upcoming ? 'Leaving in the next 14 days' : null,
        ]);
    }

    /** Stored status filter for a shown status (on leave, not returned, returned are approved leave at a point in time). */
    private function applyStatus($query): void
    {
        $today = today()->toDateString();

        match ($this->status) {
            'pending', 'rejected', 'cancelled' => $query->where('leave_applications.status', $this->status),
            'approved' => $query->where('leave_applications.status', 'approved')->whereNull('returned_at')->where('leave_from', '>', $today),
            'on_leave' => $query->where('leave_applications.status', 'approved')->whereNull('returned_at')->where('leave_from', '<=', $today)->where('return_by', '>=', $today),
            'overdue' => $query->where('leave_applications.status', 'approved')->whereNull('returned_at')->where('return_by', '<', $today),
            'returned' => $query->where('leave_applications.status', 'approved')->whereNotNull('returned_at'),
            default => null,
        };
    }

    #[Computed]
    public function applications()
    {
        $column = self::SORTABLE[$this->sortBy] ?? 'leave_applications.applied_at';
        $direction = $this->sortDirection === 'asc' ? 'asc' : 'desc';
        $term = '%'.trim($this->search).'%';

        return LeaveApplication::query()
            ->select('leave_applications.*')
            ->join('workers', 'workers.id', '=', 'leave_applications.worker_id')
            ->join('contractors', 'contractors.id', '=', 'leave_applications.contractor_id')
            ->with('worker', 'contractor')
            ->when(trim($this->search) !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('leave_applications.reference_no', 'like', $term)
                ->orWhere('workers.name', 'like', $term)
                ->orWhere('workers.passport_no', 'like', $term)
                ->orWhere('workers.permit_no', 'like', $term)
                ->orWhere('contractors.name', 'like', $term)
                ->orWhere('contractors.clab_id', 'like', $term)))
            ->when(array_key_exists($this->status, LeaveApplication::STATUSES), fn ($q) => $this->applyStatus($q))
            ->when($this->reason !== '', fn ($q) => $q->where('leave_applications.reason', $this->reason))
            ->when($this->upcoming, fn ($q) => $q->whereIn('leave_applications.status', ['pending', 'approved'])
                ->whereBetween('leave_from', [today()->toDateString(), today()->addDays(14)->toDateString()]))
            ->orderBy($column, $direction)
            ->orderByDesc('leave_applications.id')
            ->paginate(10);
    }

    /** How many applications are in each shown status (for the status filter). */
    #[Computed]
    public function statusCounts(): array
    {
        return LeaveApplication::all()->countBy(fn ($a) => $a->status())->all();
    }

    // ----- New application -----

    private const FORM_FIELDS = ['editingId', 'workerQuery', 'workerId', 'leaveReason', 'destination', 'leaveFrom', 'returnBy', 'transport', 'exitPoint', 'attachment', 'removeAttachment'];

    public function startApplication(?int $workerId = null): void
    {
        $this->resetValidation();
        $this->reset(...self::FORM_FIELDS);

        if ($workerId && ($worker = Worker::find($workerId))) {
            $this->workerId = $worker->id;
            $this->destination = $worker->nationality;
        }

        Flux::modal('leave-form')->show();
    }

    /** Open a pending application in the same form. */
    public function editApplication(int $id): void
    {
        $leave = LeaveApplication::findOrFail($id);
        abort_unless($leave->canEdit(), 400);

        $this->resetValidation();
        $this->reset(...self::FORM_FIELDS);
        $this->fill([
            'editingId' => $leave->id,
            'workerId' => $leave->worker_id,
            'leaveReason' => $leave->reason,
            'destination' => $leave->destination,
            'leaveFrom' => $leave->leave_from->toDateString(),
            'returnBy' => $leave->return_by->toDateString(),
            'transport' => (string) $leave->transport,
            'exitPoint' => (string) $leave->exit_point,
        ]);

        Flux::modal('leave-details')->close();
        Flux::modal('leave-form')->show();
    }

    #[Computed]
    public function editing(): ?LeaveApplication
    {
        return $this->editingId ? LeaveApplication::find($this->editingId) : null;
    }

    /** A different transport has different exit points. */
    public function updatedTransport(): void
    {
        if (! in_array($this->exitPoint, LeaveApplication::TRANSPORTS[$this->transport]['exit_points'] ?? [], true)) {
            $this->exitPoint = '';
        }
    }

    /** Workers matching the search in the worker picker (active workers first). */
    #[Computed]
    public function workerOptions()
    {
        $term = '%'.trim($this->workerQuery).'%';

        return Worker::with('contractor')
            ->when(trim($this->workerQuery) !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', $term)->orWhere('passport_no', 'like', $term)->orWhere('permit_no', 'like', $term)))
            ->orderByRaw("status = 'active' desc")
            ->orderBy('name')
            ->limit(20)
            ->get()
            ->when($this->workerId && ! trim($this->workerQuery), fn ($list) => $list->prepend(Worker::with('contractor')->find($this->workerId))->unique('id'));
    }

    #[Computed]
    public function selectedWorker(): ?Worker
    {
        return $this->workerId ? Worker::with('contractor')->find($this->workerId) : null;
    }

    public function updatedWorkerId(): void
    {
        if ($this->selectedWorker && $this->destination === '') {
            $this->destination = $this->selectedWorker->nationality;
        }
    }

    /** The problem with the leave as entered so far, shown live in the modal. */
    #[Computed]
    public function leaveProblem(): ?string
    {
        if (! $this->selectedWorker || ! $this->leaveFrom || ! $this->returnBy) {
            return null;
        }

        return LeaveApplication::problemFor($this->selectedWorker, Carbon::parse($this->leaveFrom), Carbon::parse($this->returnBy), $this->editingId);
    }

    /** Save the leave form: a new application, or changes to a pending one. */
    public function submitApplication(): void
    {
        $editing = $this->editing;
        abort_if($this->editingId && ! $editing?->canEdit(), 400);

        $this->validate([
            'workerId' => ['required', 'exists:workers,id'],
            'leaveReason' => ['required', Rule::in(LeaveApplication::REASONS)],
            'destination' => ['required', 'string', 'max:120'],
            'leaveFrom' => ['required', 'date', 'after_or_equal:today'],
            'returnBy' => ['required', 'date', 'after_or_equal:leaveFrom'],
            'transport' => ['required', Rule::in(array_keys(LeaveApplication::TRANSPORTS))],
            'exitPoint' => ['required', Rule::in(LeaveApplication::TRANSPORTS[$this->transport]['exit_points'] ?? [])],
            'attachment' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
        ], [
            'leaveFrom.after_or_equal' => 'The leave date cannot be in the past.',
        ], [
            'workerId' => 'worker', 'leaveReason' => 'reason', 'leaveFrom' => 'leave date', 'returnBy' => 'return date',
            'transport' => 'transportation', 'exitPoint' => 'exit terminal',
        ]);

        if ($problem = $this->leaveProblem) {
            $this->addError('returnBy', $problem);

            return;
        }

        $worker = $this->selectedWorker;
        $details = [
            'worker_id' => $worker->id,
            'contractor_id' => $worker->contractor_id,
            'reason' => $this->leaveReason,
            'destination' => trim($this->destination),
            'leave_from' => $this->leaveFrom,
            'return_by' => $this->returnBy,
            'transport' => $this->transport,
            'exit_point' => $this->exitPoint,
        ];

        if ($editing) {
            if ($this->attachment || $this->removeAttachment) {
                $editing->attachment_path && Storage::delete($editing->attachment_path);
                $details += ['attachment_path' => null, 'attachment_name' => null];
            }
            $editing->update($details);
            $application = $editing;
        } else {
            $application = LeaveApplication::create($details + [
                'status' => 'pending',
                'applied_by' => auth()->user()->name,
                'applied_at' => now(),
            ]);
            $application->assignReferenceNo();
            ApprovalRequest::submit($application, auth()->user());
        }

        if ($this->attachment) {
            $application->update([
                'attachment_path' => $this->attachment->store("leave-attachments/{$application->id}"),
                'attachment_name' => $this->attachment->getClientOriginalName(),
            ]);
        }

        Flux::modal('leave-form')->close();
        Flux::toast(variant: 'success', text: $editing
            ? "Leave application {$application->reference_no} updated."
            : "Leave application {$application->reference_no} for {$worker->name} sent to Management for approval.");
        $this->reset(...self::FORM_FIELDS);
        $this->resetPage();
    }

    /** Download the ticket or supporting file. */
    public function downloadAttachment(int $id)
    {
        $leave = LeaveApplication::findOrFail($id);
        abort_unless($leave->attachment_path && Storage::exists($leave->attachment_path), 404);

        return Storage::download($leave->attachment_path, $leave->attachment_name);
    }

    // ----- Actions on an application -----

    #[Computed]
    public function viewing(): ?LeaveApplication
    {
        return $this->viewingId ? LeaveApplication::with('worker', 'contractor', 'approvalRequest.requester', 'approvalRequest.decider')->find($this->viewingId) : null;
    }

    #[Computed]
    public function acting(): ?LeaveApplication
    {
        return $this->actingId ? LeaveApplication::with('worker', 'contractor')->find($this->actingId) : null;
    }

    public function showApplication(int $id): void
    {
        $this->viewingId = LeaveApplication::findOrFail($id)->id;
        Flux::modal('leave-details')->show();
    }

    /** Open the return / cancel modal for an application. Approving and rejecting are for Management. */
    public function act(int $id, string $action): void
    {
        abort_unless(in_array($action, ['return', 'cancel'], true), 404);

        $this->actingId = LeaveApplication::findOrFail($id)->id;
        $this->reset('decisionNote');
        $this->returnedOn = today()->toDateString();
        $this->resetValidation();
        Flux::modal('leave-'.$action)->show();
    }

    public function markReturned(): void
    {
        $application = $this->acting;
        abort_unless($application && $application->canMarkReturned(), 400);
        $this->validate(['returnedOn' => ['required', 'date', 'before_or_equal:today', 'after_or_equal:'.$application->leave_from->toDateString()]], [], ['returnedOn' => 'return date']);

        $application->update(['returned_at' => $this->returnedOn]);
        $this->closeAction('return', "{$application->worker->name} is back from leave.");
    }

    public function cancel(): void
    {
        $application = $this->acting;
        abort_unless($application && $application->canCancel(), 400);
        $this->validate(['decisionNote' => ['required', 'string', 'max:500']], [], ['decisionNote' => 'reason']);

        $application->update(['status' => 'cancelled', 'decided_by' => auth()->user()->name, 'decided_at' => now(), 'decision_note' => trim($this->decisionNote)]);
        $application->approvalRequest?->withdraw();
        $this->closeAction('cancel', "Leave {$application->reference_no} cancelled.");
    }

    private function closeAction(string $action, string $message): void
    {
        Flux::modal('leave-'.$action)->close();
        Flux::toast(variant: 'success', text: $message);
        $this->reset('actingId', 'decisionNote');
        unset($this->statusCounts);
    }
}
