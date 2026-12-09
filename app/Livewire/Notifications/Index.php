<?php

namespace App\Livewire\Notifications;

use App\Models\ApprovalRequest;
use Flux\Flux;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Notifications ("View all" from the header bell), for every user.
 *  - Approvals: Management see every request from staff and approve or reject it here; staff see their own
 *    requests and where each stands.
 *  - Notifications: requests for approval (Management), decisions on your requests (staff), and alerts
 *    and messages from SKIM itself.
 */
#[Layout('layouts.app')]
#[Title('Notifications')]
class Index extends Component
{
    use WithPagination;

    public const KINDS = [
        'approval' => 'Approval requests',
        'task' => 'Tasks',
        'decision' => 'Approval decisions',
        'alert' => 'Alerts',
        'message' => 'Messages',
    ];

    #[Url(except: '')]
    public string $tab = '';

    /** Notifications tab */
    #[Url(except: '')]
    public string $kind = '';

    #[Url(except: 'all')]
    public string $show = 'all';

    /** Approvals tab */
    #[Url(as: 'status', except: 'pending')]
    public string $requestStatus = 'pending';

    #[Url(as: 'type', except: '')]
    public string $requestType = '';

    #[Url(except: '')]
    public string $search = '';

    /** Open in a flyout: an approval request, or an alert or message. */
    public ?int $requestId = null;

    public ?string $notificationId = null;

    public string $decisionNote = '';

    /** Management start on their approval list; everyone else on their notifications. A bell click arrives with ?open=ID, a search result with ?request=ID. */
    public function mount(): void
    {
        if (! in_array($this->tab, ['approvals', 'notifications'], true)) {
            $this->tab = auth()->user()->isManagement() ? 'approvals' : 'notifications';
        }

        if ($id = request()->query('open')) {
            $this->openNotification((string) $id);
        }

        // From search: an approval request.
        if (($id = (int) request()->query('request')) && ($request = ApprovalRequest::find($id)) && $request->isVisibleTo(auth()->user())) {
            $this->tab = 'approvals';
            $this->showRequest($request->id);
        }
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['kind', 'show'], true)) {
            $this->resetPage('page');
        }
        if (in_array($property, ['requestStatus', 'requestType', 'search'], true)) {
            $this->resetPage('requests');
        }
    }

    public function isApprover(): bool
    {
        return auth()->user()->can('management');
    }

    // ----- Notifications -----

    #[Computed]
    public function notifications()
    {
        return auth()->user()->notifications()
            ->when($this->kind !== '', fn ($q) => $q->where('data->kind', $this->kind))
            ->when($this->show === 'unread', fn ($q) => $q->whereNull('read_at'))
            ->paginate(15, pageName: 'page');
    }

    #[Computed]
    public function unreadCount(): int
    {
        return auth()->user()->unreadNotifications()->count();
    }

    /** How many of each kind the user has (for the filter). */
    #[Computed]
    public function kindCounts(): array
    {
        return auth()->user()->notifications()->get(['data'])->countBy(fn ($n) => $n->data['kind'] ?? 'alert')->all();
    }

    public function openNotification(string $id): void
    {
        $notification = auth()->user()->notifications()->find($id);
        if (! $notification) {
            return;
        }

        $notification->markAsRead();
        $this->refreshCounts();

        // About an approval request: show the request itself, as it stands now.
        if ($requestId = $notification->data['approval_request_id'] ?? null) {
            if (ApprovalRequest::whereKey($requestId)->exists()) {
                $this->showRequest($requestId);
            }

            return;
        }

        $this->notificationId = $notification->id;
        Flux::modal('notification')->show();
    }

    #[Computed]
    public function openedNotification()
    {
        return $this->notificationId ? auth()->user()->notifications()->find($this->notificationId) : null;
    }

    public function markAllRead(): void
    {
        auth()->user()->unreadNotifications->markAsRead();
        $this->refreshCounts();
        Flux::toast(text: 'All notifications marked as read.');
    }

    // ----- Approval requests -----

    #[Computed]
    public function requests()
    {
        return $this->visibleRequests()
            ->with(ApprovalRequest::withDetails())
            ->when($this->requestStatus !== '', fn ($q) => $q->where('status', $this->requestStatus))
            ->when($this->requestType !== '', fn ($q) => $q->where('subject_type', $this->requestType))
            ->when(trim($this->search) !== '', fn ($q) => $q->search($this->search))
            ->latest('requested_at')
            ->paginate(15, pageName: 'requests');
    }

    /** Management (and Super Admin) see every request; staff see their own. */
    private function visibleRequests()
    {
        return ApprovalRequest::query()->unless($this->isApprover(), fn ($q) => $q->where('requested_by', auth()->id()));
    }

    #[Computed]
    public function statusCounts(): array
    {
        return $this->visibleRequests()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status')->all();
    }

    /** Waiting for this user's decision (approvers) or for Management (staff: their own). */
    #[Computed]
    public function waitingCount(): int
    {
        return $this->visibleRequests()->where('status', 'pending')
            ->when($this->isApprover(), fn ($q) => $q->where('requested_by', '!=', auth()->id()))->count();
    }

    public function showRequest(int $id): void
    {
        $request = ApprovalRequest::findOrFail($id);
        abort_unless($request->isVisibleTo(auth()->user()), 403);

        $this->requestId = $request->id;
        $this->reset('decisionNote');
        $this->resetValidation();
        unset($this->openedRequest);
        Flux::modal('approval-request')->show();
    }

    #[Computed]
    public function openedRequest(): ?ApprovalRequest
    {
        return $this->requestId ? ApprovalRequest::with(ApprovalRequest::withDetails())->find($this->requestId) : null;
    }

    public function approve(): void
    {
        $request = $this->openedRequest;
        abort_unless($request?->canBeDecidedBy(auth()->user()), 403);
        $this->validate(['decisionNote' => ['nullable', 'string', 'max:500']], [], ['decisionNote' => 'note']);

        if ($problem = $request->problem()) {
            $this->addError('decisionNote', "Can't approve: {$problem}");

            return;
        }

        $request->approve(auth()->user(), $this->decisionNote);
        $this->closeRequest("{$request->title()} approved. {$request->requester->name} has been notified.");
    }

    public function reject(): void
    {
        $request = $this->openedRequest;
        abort_unless($request?->canBeDecidedBy(auth()->user()), 403);
        $this->validate(['decisionNote' => ['required', 'string', 'max:500']], [
            'decisionNote.required' => 'Give the reason, so staff know why.',
        ], ['decisionNote' => 'reason']);

        $request->reject(auth()->user(), $this->decisionNote);
        $this->closeRequest("{$request->title()} rejected. {$request->requester->name} has been notified.");
    }

    /** The worker's ticket or other file on a leave application. */
    public function downloadAttachment(int $requestId)
    {
        $request = ApprovalRequest::findOrFail($requestId);
        abort_unless($request->isVisibleTo(auth()->user()) && $request->subject_type === 'leave', 403);

        $leave = $request->subject;
        abort_unless($leave->attachment_path && Storage::exists($leave->attachment_path), 404);

        return Storage::download($leave->attachment_path, $leave->attachment_name);
    }

    private function closeRequest(string $message): void
    {
        Flux::modal('approval-request')->close();
        Flux::toast(variant: 'success', text: $message);
        $this->reset('requestId', 'decisionNote');
        unset($this->requests, $this->statusCounts, $this->waitingCount);
        $this->refreshCounts();
    }

    /** Keep the header bell in step. */
    private function refreshCounts(): void
    {
        unset($this->unreadCount, $this->notifications);
        $this->dispatch('notifications-changed');
    }

    public function render()
    {
        return view('livewire.notifications.index');
    }
}
