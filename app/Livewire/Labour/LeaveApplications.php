<?php

namespace App\Livewire\Labour;

use App\Livewire\Concerns\SavesViews;
use App\Livewire\Concerns\ViewOnlyInModule;
use App\Models\ActivityLog;
use App\Models\ApprovalRequest;
use App\Models\LeaveApplication;
use Flux\Flux;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Labour > Leave application: workers applying for leave to return to their home country.
 * Staff record the application on its own page (LeaveApplicationForm) and it goes for approval, decided in Notifications
 * step by step (Configuration > Approval Steps). Once approved, staff print CLAB's letter for Immigration. Whoever sent
 * it may take it back while it waits; a draft (taken back, or returned for correction) is edited and sent again by anyone
 * who may change Labour, who also mark a worker returned or cancel an application.
 */
#[Layout('layouts.app')]
#[Title('Leave Applications')]
class LeaveApplications extends Component implements ViewOnlyInModule
{
    use SavesViews;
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

    /** Application open in the "View" flyout, or being taken back / returned / cancelled. */
    public ?int $viewingId = null;

    public ?int $actingId = null;

    public string $decisionNote = '';

    public string $returnedOn = '';

    public function viewOnlyModule(): string
    {
        return 'labour';
    }

    public function viewOnlyActions(): array
    {
        return ['sort', 'removeFilter', 'clearFilters', 'showApplication', 'downloadAttachment', 'saveView', 'applyView', 'deleteView', 'gotoPage', 'nextPage', 'previousPage', 'setPage'];
    }

    public function viewOnlyProperties(): array
    {
        return ['search', 'status', 'reason', 'upcoming', 'viewName'];
    }

    /** A notification or search result arrives with ?view=APPLICATION_ID; the leave form page, with a toast. */
    public function mount(): void
    {
        if (($id = (int) request()->query('view')) && LeaveApplication::whereKey($id)->exists()) {
            $this->showApplication($id);
        }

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

    /** @return list<string> */
    protected function savedViewFields(): array
    {
        return self::FILTERS;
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
            ->with(['worker', 'contractor', 'approvalRequest' => ['steps', 'subject']]) // whether it can be taken back
            ->when(trim($this->search) !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('leave_applications.reference_no', 'like', $term)
                ->orWhere('workers.name', 'like', $term)
                ->orWhere('workers.passport_no', 'like', $term)
                ->orWhere('workers.permit_no', 'like', $term)
                ->orWhere('contractors.name', 'like', $term)
                ->orWhere('contractors.clab_id', 'like', $term)))
            ->when(array_key_exists($this->status, LeaveApplication::STATUSES), fn ($q) => $q->showingStatus($this->status))
            ->when($this->reason !== '', fn ($q) => $q->where('leave_applications.reason', $this->reason))
            ->when($this->upcoming, fn ($q) => $q->whereIn('leave_applications.status', LeaveApplication::HOLDING)
                ->whereBetween('leave_applications.leave_from', [today(), today()->addDays(14)]))
            ->orderBy($column, $direction)
            ->orderByDesc('leave_applications.id')
            ->paginate(10);
    }

    /** How many applications are in each shown status (for the status filter). */
    #[Computed]
    public function statusCounts(): array
    {
        return LeaveApplication::countsByShownStatus();
    }

    /** Download the ticket or supporting file. */
    public function downloadAttachment(int $id)
    {
        $leave = LeaveApplication::findOrFail($id);
        abort_unless($leave->attachment_path && Storage::exists($leave->attachment_path), 404);
        ActivityLog::recordDownload('downloaded', "Leave attachment: {$leave->attachment_name}", $leave);

        return Storage::download($leave->attachment_path, $leave->attachment_name);
    }

    // ----- Actions on an application -----

    #[Computed]
    public function viewing(): ?LeaveApplication
    {
        return $this->viewingId ? LeaveApplication::with(['worker', 'contractor', 'approvalRequest' => ApprovalRequest::WITH_APPROVERS, 'approvalRequests' => ['requester', ...ApprovalRequest::WITH_APPROVERS]])->find($this->viewingId) : null;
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

    /** Open the take back / return / cancel modal for an application. It is approved or rejected in Notifications. */
    public function act(int $id, string $action): void
    {
        abort_unless(in_array($action, ['take-back', 'return', 'cancel'], true), 404);
        $application = LeaveApplication::findOrFail($id);
        abort_if($action === 'take-back' && ! $application->approvalRequest?->canBeTakenBackBy(auth()->user()), 403);

        $this->actingId = $application->id;
        $this->reset('decisionNote');
        $this->returnedOn = today()->toDateString();
        $this->resetValidation();
        Flux::modal('leave-'.$action)->show();
    }

    /** Whoever sent it (or a Super Admin) takes it back before it is decided: a draft, to change and send again. */
    public function takeBack(): void
    {
        $application = $this->acting;
        abort_unless($application?->approvalRequest !== null, 403);

        ($problem = $application->approvalRequest->takeBack(auth()->user())) === null
            ? $this->closeAction('take-back', "Leave {$application->reference_no} taken back. It is a draft now: edit it, then send it for approval again.")
            : $this->closeAction('take-back', $problem, 'warning');
    }

    public function markReturned(): void
    {
        $application = $this->acting;
        abort_unless($application && $application->canMarkReturned(), 400);
        $this->validate(['returnedOn' => ['required', 'date', 'before_or_equal:today', 'after_or_equal:'.$application->leave_from->toDateString()]], [], ['returnedOn' => 'return date']);

        $application->update(['returned_at' => $this->returnedOn]);
        $now = $application->markBack(auth()->user()->name);
        $this->closeAction('return', "{$application->worker->name} is back from leave".($now ? " as a new worker, now {$now}, so their old record stays inactive." : '.'));
    }

    public function cancel(): void
    {
        $application = $this->acting;
        abort_unless($application && $application->canCancel(), 400);
        $this->validate(['decisionNote' => ['required', 'string', 'max:500']], [], ['decisionNote' => 'reason']);

        // Under the lock, as a step may be decided meanwhile: then it stands as decided, and this says so
        $cancelled = ApprovalRequest::locking($application, function (LeaveApplication $leave) {
            if (! $leave->canCancel()) {
                return false;
            }
            $leave->update(['status' => 'cancelled', 'decided_by' => auth()->user()->name, 'decided_at' => now(), 'decision_note' => trim($this->decisionNote)]);
            ApprovalRequest::withdrawFor($leave);

            return true;
        });

        if (! $cancelled) {
            $this->addError('decisionNote', "Can't cancel: leave {$application->reference_no} was decided meanwhile.");

            return;
        }
        $this->closeAction('cancel', "Leave {$application->reference_no} cancelled.");
    }

    private function closeAction(string $action, string $message, string $variant = 'success'): void
    {
        Flux::modal('leave-'.$action)->close();
        Flux::toast(variant: $variant, text: $message);
        $this->reset('actingId', 'decisionNote');
        unset($this->statusCounts, $this->applications, $this->viewing);
    }
}
