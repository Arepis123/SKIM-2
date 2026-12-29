<?php

namespace App\Livewire\Labour;

use App\Models\ApprovalRequest;
use App\Models\LeaveApplication;
use App\Models\Worker;
use App\Support\OptionLists;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Labour > Leave application > New application (/labour/leave/create): a worker's leave to return to their home country,
 * sent for approval when submitted (Configuration > Approval Steps). Or editing a draft (/labour/leave/{leave}/edit), one
 * returned for correction or taken back: checked again as a new one is, and sent for approval again.
 * "Apply for leave" on a worker opens it with ?worker=ID.
 */
#[Layout('layouts.app')]
class LeaveApplicationForm extends Component
{
    use WithFileUploads;

    /** Workers listed in the worker picker. */
    private const WORKER_OPTIONS = 20;

    /** The draft being edited, or null for a new application. */
    #[Locked]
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

    public function mount(?LeaveApplication $leave = null): void
    {
        if ($leave?->exists) {
            abort_unless($leave->isDraft(), 403, 'Only a draft leave application can be edited.');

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

            return;
        }

        if ($worker = Worker::find((int) request()->query('worker'))) {
            $this->workerId = $worker->id;
            $this->destination = $worker->nationality;
        }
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

    /**
     * Workers matching the search in the worker picker, active workers first. Active and other workers are
     * fetched separately, each in name order, so neither query has to sort every worker on record.
     */
    #[Computed]
    public function workerOptions()
    {
        $term = '%'.trim($this->workerQuery).'%';
        $matching = fn () => Worker::with('contractor')
            ->when(trim($this->workerQuery) !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', $term)->orWhere('passport_no', 'like', $term)->orWhere('permit_no', 'like', $term)))
            ->orderBy('name');

        $options = $matching()->where('status', 'active')->limit(self::WORKER_OPTIONS)->get();

        if ($options->count() < self::WORKER_OPTIONS) {
            $options = $options->concat($matching()->where('status', '!=', 'active')->limit(self::WORKER_OPTIONS - $options->count())->get());
        }

        return $options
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

    /** The problem with the leave as entered so far, shown live on the page. */
    #[Computed]
    public function leaveProblem(): ?string
    {
        if (! $this->selectedWorker || ! $this->leaveFrom || ! $this->returnBy) {
            return null;
        }

        return LeaveApplication::problemFor($this->selectedWorker, Carbon::parse($this->leaveFrom), Carbon::parse($this->returnBy), $this->editingId);
    }

    /** Sends a new application for approval, or a draft for approval again, then back to the list. */
    public function submit()
    {
        $editing = $this->editing;
        abort_if($this->editingId && ! $editing?->isDraft(), 403, 'Only a draft leave application can be edited.');

        $this->validate([
            'workerId' => ['required', 'exists:workers,id'],
            'leaveReason' => ['required', Rule::in(OptionLists::values('leave-reasons', $editing?->reason))],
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

            return null;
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
            abort_unless($editing->sendAgain(auth()->user(), $details), 403, 'Only a draft leave application can be edited.');
            $application = $editing;
        } else {
            $application = LeaveApplication::create($details + [
                'status' => 'pending',
                'applied_by' => auth()->user()->name,
                'applied_at' => now(),
            ]);
            $application->assignReferenceNo();
            ApprovalRequest::send($application, auth()->user());
        }

        if ($this->attachment || $this->removeAttachment) {
            $replaced = $application->attachment_path;
            $application->update([
                'attachment_path' => $this->attachment?->store("leave-attachments/{$application->id}"),
                'attachment_name' => $this->attachment?->getClientOriginalName(),
            ]);
            $replaced && Storage::delete($replaced);
        }

        session()->flash('toast', "Leave application {$application->reference_no} for {$worker->name} sent for approval".($editing ? ' again' : '').": {$application->approvalRequest->sentToLabel()}.");

        return $this->redirect(route('labour.leave'), navigate: true);
    }

    public function render()
    {
        return view('livewire.labour.leave-application-form')
            ->title($this->editingId ? 'Edit Leave Application' : 'New Leave Application');
    }
}
