<?php

namespace App\Livewire\Notifications;

use App\Models\ActivityLog;
use App\Models\ApprovalRequest;
use Flux\Flux;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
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
 *    requests and where each stands. The CEO can tick several (or all) and approve or reject them at once.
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

    /**
     * Requests the CEO ticked, to decide at once (IDs, as the checkboxes give them).
     *
     * @var array<int, string>
     */
    public array $selected = [];

    /** What the CEO is deciding for the ticked requests: approve or reject. */
    public string $bulkAction = '';

    public string $bulkNote = '';

    /** The CEO and Management start on the approval list; everyone else on their notifications. A bell click arrives with ?open=ID, a search result with ?request=ID. */
    public function mount(): void
    {
        if (! in_array($this->tab, ['approvals', 'notifications'], true)) {
            $this->tab = $this->startsOnApprovals() ? 'approvals' : 'notifications';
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

    /** Another page or filter of requests: ticks don't carry over to rows no longer in view. */
    public function updatedPaginators(): void
    {
        $this->reset('selected');
    }

    /** Sees every request: the CEO decides them, Management and Super Admin follow them. Staff see their own. */
    public function isApprover(): bool
    {
        return ApprovalRequest::seesEveryRequest(auth()->user());
    }

    /** The CEO and Management, whose work here is the approval list. */
    public function startsOnApprovals(): bool
    {
        return auth()->user()->isCeo() || auth()->user()->isManagement();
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
        return $this->filteredRequests()
            ->with(ApprovalRequest::withDetails())
            ->latest('requested_at')
            ->paginate(15, pageName: 'requests');
    }

    /** The list as filtered: status, type and search. */
    private function filteredRequests(): Builder
    {
        return $this->visibleRequests()
            ->when($this->requestStatus !== '', fn ($q) => $q->where('status', $this->requestStatus))
            ->when($this->requestType !== '', fn ($q) => $q->where('subject_type', $this->requestType))
            ->when(trim($this->search) !== '', fn ($q) => $q->search($this->search));
    }

    /** The CEO, Management and Super Admin see every request; staff see their own. */
    private function visibleRequests()
    {
        return ApprovalRequest::query()->unless($this->isApprover(), fn ($q) => $q->where('requested_by', auth()->id()));
    }

    #[Computed]
    public function statusCounts(): array
    {
        return $this->visibleRequests()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status')->all();
    }

    /** Waiting for the CEO's decision: everyone's but their own (who see every request), or their own (staff). */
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

    // ----- Deciding several at once (the CEO) -----

    /** The CEO decides requests here, so can tick them. */
    public function decidesRequests(): bool
    {
        return auth()->user()->isCeo();
    }

    /**
     * Every request in the list (as filtered, on every page) that the CEO can decide: what "Select all" ticks.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function decidableIds(): array
    {
        if (! $this->decidesRequests()) {
            return [];
        }

        return $this->filteredRequests()->where('status', 'pending')->where('requested_by', '!=', auth()->id())
            ->latest('requested_at')->pluck('id')->map(fn (int $id) => (string) $id)->all();
    }

    public function selectAllDecidable(): void
    {
        $this->selected = $this->decidableIds;
    }

    public function clearSelection(): void
    {
        $this->reset('selected');
    }

    /** The ticked requests the CEO can still decide (one may have been decided meanwhile), newest first. */
    #[Computed]
    public function selectedRequests(): Collection
    {
        return ApprovalRequest::with(ApprovalRequest::withDetails())->whereKey(array_map('intval', $this->selected))->latest('requested_at')->get()
            ->filter(fn (ApprovalRequest $request) => $request->canBeDecidedBy(auth()->user()))->values();
    }

    /** Approve or reject the ticked requests: first, what will happen to each. */
    public function startBulk(string $action): void
    {
        abort_unless($this->decidesRequests() && in_array($action, ['approve', 'reject'], true), 403);

        $this->bulkAction = $action;
        $this->reset('bulkNote');
        $this->resetValidation();
        unset($this->selectedRequests);
        Flux::modal('bulk-decision')->show();
    }

    /**
     * One decision for every ticked request, with the same note (a rejection's reason goes to each requester). On
     * approving, those that can't be approved yet (problem()) are left, still ticked, for the CEO to open one by one.
     */
    public function decideSelected(): void
    {
        abort_unless($this->decidesRequests() && in_array($this->bulkAction, ['approve', 'reject'], true), 403);
        $approving = $this->bulkAction === 'approve';
        $this->validate(['bulkNote' => [$approving ? 'nullable' : 'required', 'string', 'max:500']], [
            'bulkNote.required' => 'Give the reason, so staff know why.',
        ], ['bulkNote' => $approving ? 'note' : 'reason']);

        $decided = 0;
        $left = [];
        foreach ($this->selectedRequests as $request) {
            if ($approving && $request->problem()) {
                $left[] = (string) $request->id;

                continue;
            }
            $approving ? $request->approve(auth()->user(), $this->bulkNote) : $request->reject(auth()->user(), $this->bulkNote);
            $decided++;
        }

        $done = $decided.' '.str('request')->plural($decided).' '.($approving ? 'approved' : 'rejected').'.';
        $this->closeBulk(match (count($left)) {
            0 => "{$done} Each requester has been notified.",
            1 => "{$done} 1 can't be approved yet and is still ticked: open it to see why.",
            default => "{$done} ".count($left)." can't be approved yet and are still ticked: open each to see why.",
        }, $left);
    }

    /** @param  array<int, string>  $left  still ticked */
    private function closeBulk(string $message, array $left): void
    {
        Flux::modal('bulk-decision')->close();
        Flux::toast(variant: $left === [] ? 'success' : 'warning', text: $message);
        $this->selected = $left;
        $this->reset('bulkAction', 'bulkNote');
        unset($this->requests, $this->statusCounts, $this->waitingCount, $this->decidableIds, $this->selectedRequests);
        $this->refreshCounts();
    }

    /** The worker's ticket or other file on a leave application. */
    public function downloadAttachment(int $requestId)
    {
        $request = ApprovalRequest::findOrFail($requestId);
        abort_unless($request->isVisibleTo(auth()->user()) && $request->subject_type === 'leave', 403);

        $leave = $request->subject;
        abort_unless($leave->attachment_path && Storage::exists($leave->attachment_path), 404);
        ActivityLog::recordDownload('downloaded', "Leave attachment: {$leave->attachment_name}", $leave);

        return Storage::download($leave->attachment_path, $leave->attachment_name);
    }

    private function closeRequest(string $message): void
    {
        Flux::modal('approval-request')->close();
        Flux::toast(variant: 'success', text: $message);
        $this->selected = array_values(array_diff($this->selected, [(string) $this->requestId]));
        $this->reset('requestId', 'decisionNote');
        unset($this->requests, $this->statusCounts, $this->waitingCount, $this->decidableIds);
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
