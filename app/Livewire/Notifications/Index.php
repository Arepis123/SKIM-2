<?php

namespace App\Livewire\Notifications;

use App\Models\ActivityLog;
use App\Models\ApprovalDelegation;
use App\Models\ApprovalRequest;
use Flux\Flux;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Notifications ("View all" from the header bell), for every user but the CEO, whose page is Approval requests alone.
 *  - Approvals: the requests each user has a hand in (ApprovalRequest::scopeVisibleTo), starting on those waiting for
 *    their decision when there are any ("Waiting for me"). Whoever may decide one approves it here, returns it for
 *    correction or rejects it (where its kind allows it), ticking several (or all) to approve or reject them at once:
 *    the approver of the step it waits at, their stand-in while they are away, a Super Admin for any step (both marked
 *    so). Everyone else sees where each waits, or their own part
 *    (ApprovalRequest::statusFor). Named My requests for those who only send them (User::sendsForApproval),
 *    Approval requests for everyone else.
 *  - Notifications: decisions on your requests, the steps waiting for you, and alerts and messages from SKIM itself.
 */
#[Layout('layouts.app')]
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

    /**
     * Approvals tab: "waiting" (for my decision), how a request still to be decided stands for the user, slugged
     * ("pending-ceo", "verified-by-you": statusOptions), or an ApprovalRequest::STATUSES key.
     */
    #[Url(as: 'status', except: '')]
    public string $requestStatus = '';

    #[Url(as: 'type', except: '')]
    public string $requestType = '';

    #[Url(except: '')]
    public string $search = '';

    /** Open in a flyout: an approval request (set by showRequest alone, which checks they may see it), or an alert or message. */
    #[Locked]
    public ?int $requestId = null;

    /** The step the opened request waited at when it was opened: a decision is on that one, not on one reached since. */
    #[Locked]
    public ?int $stepId = null;

    public ?string $notificationId = null;

    public string $decisionNote = '';

    /**
     * Requests ticked, to decide at once (IDs, as the checkboxes give them).
     *
     * @var array<int, string>
     */
    public array $selected = [];

    /** What is being decided for the ticked requests: approve or reject. */
    public string $bulkAction = '';

    public string $bulkNote = '';

    /**
     * The CEO has the approval list alone; everyone else starts on their notifications. The list starts on what waits
     * for the user's decision, when anything does (always for the CEO); otherwise every request. A bell click arrives with ?open=ID, a
     * search result with ?request=ID.
     */
    public function mount(): void
    {
        if (! in_array($this->tab, ['approvals', 'notifications'], true) || $this->seesApprovalsOnly()) {
            $this->tab = $this->seesApprovalsOnly() ? 'approvals' : 'notifications';
        }

        if (! request()->has('status') && ($this->seesApprovalsOnly() || $this->waitingCount > 0)) {
            $this->requestStatus = 'waiting';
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
        if ($property === 'tab' && $this->seesApprovalsOnly()) {
            $this->tab = 'approvals';
        }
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

    /** The CEO: the approval list is all they have here, with no Notifications tab (and no header bell), named Approval requests. */
    public function seesApprovalsOnly(): bool
    {
        return auth()->user()->isCeo();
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

        // About an approval request: show the request itself, as it stands now, unless it is no longer theirs to see
        // (another approver was picked for the step, or they no longer stand in for its approver).
        if ($requestId = $notification->data['approval_request_id'] ?? null) {
            $request = ApprovalRequest::find($requestId);
            match (true) {
                $request === null => null,
                $request->isVisibleTo(auth()->user()) => $this->showRequest($request->id),
                default => Flux::toast(text: "{$request->title()} no longer waits for you."),
            };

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

    /** The list as filtered: status (or own part), type and search. */
    private function filteredRequests(): Builder
    {
        $status = $this->requestStatus;
        $query = $this->visibleRequests()
            ->when($this->requestType !== '', fn ($q) => $q->where('flow_type', $this->requestType))
            ->when(trim($this->search) !== '', fn ($q) => $q->search($this->search));

        return match (true) {
            $status === '' => $query,
            $status === 'waiting' => $query->waitingForDecisionBy(auth()->user()),
            isset(ApprovalRequest::STATUSES[$status]) && ! in_array($status, ApprovalRequest::OPEN, true) => $query->where('status', $status),
            default => $query->whereKey(array_keys(array_filter($this->openStatuses, fn (string $label) => Str::slug($label) === $status))),
        };
    }

    /** Those the user has a hand in (ApprovalRequest::scopeVisibleTo). */
    private function visibleRequests(): Builder
    {
        return ApprovalRequest::visibleTo(auth()->user());
    }

    #[Computed]
    public function statusCounts(): array
    {
        return $this->visibleRequests()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status')->all();
    }

    /**
     * How each request still to be decided stands for the user (ApprovalRequest::statusFor: "Pending" when it waits
     * for them, "Pending CEO", "Pending HOU Operation", "Verified by you"), by request ID. It stands in for pending.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function openStatuses(): array
    {
        return $this->visibleRequests()->whereIn('status', ApprovalRequest::OPEN)
            ->with(ApprovalRequest::WITH_APPROVERS)
            ->get()->mapWithKeys(fn (ApprovalRequest $request) => [$request->id => $request->statusFor(auth()->user())[0]])->all();
    }

    /**
     * The status filter, value => label with its count: what waits for the user's decision, for those who decide any,
     * how their open requests stand (pending first, then their own parts), then returned and the decisions.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function statusOptions(): array
    {
        $statuses = collect(ApprovalRequest::STATUSES)->map(fn (array $meta, string $key) => $meta['label'].' ('.($this->statusCounts[$key] ?? 0).')');

        return collect($this->decidesRequests() || $this->requestStatus === 'waiting' ? ['waiting' => "Waiting for me ({$this->waitingCount})"] : [])
            ->merge(collect($this->openStatuses)->countBy()
                ->sortBy(fn (int $count, string $label) => (str_starts_with($label, 'Pending') ? '0' : '1').$label)
                ->mapWithKeys(fn (int $count, string $label) => [Str::slug($label) => "{$label} ({$count})"]))
            ->merge($statuses->except(ApprovalRequest::OPEN))->all();
    }

    /** What waits for the user's decision (ApprovalRequest::scopeWaitingForDecisionBy). */
    #[Computed]
    public function waitingCount(): int
    {
        return ApprovalRequest::waitingForDecisionBy(auth()->user())->count();
    }

    /**
     * Above the list: each approver they stand in for today, and who stands in for them today; for the CEO, whose bell
     * wouldn't say so, from when it is set.
     *
     * @return list<array{heading: string, text: string}>
     */
    #[Computed]
    public function standInNotes(): array
    {
        $user = auth()->user();
        $until = fn (ApprovalDelegation $period): string => ($period->isCurrent() ? 'until ' : 'from ').($period->isCurrent() ? $period->ends_on->format('d M Y') : $period->dates());

        return $user->standInPeriods()->current()->get()->map(fn (ApprovalDelegation $period) => [
            'heading' => "You stand in for {$period->approver_name} {$until($period)}",
            'text' => "What waits at their approval steps is in this list too. The first decision counts, and yours is marked as their stand-in's.",
        ])->concat($user->awayPeriods()->when($user->isCeo(), fn ($query) => $query->notOver(), fn ($query) => $query->current())->get()->map(fn (ApprovalDelegation $period) => [
            'heading' => "{$period->stand_in_name} stands in for you {$until($period)}",
            'text' => 'They can decide '.ApprovalDelegation::kindsOf($user).' waiting for you, as you can.'
                .($period->set_by_id !== $user->id ? " Set by {$period->set_by_name}." : '').' You can end it in Settings > Away.',
        ]))->values()->all();
    }

    public function showRequest(int $id): void
    {
        $request = ApprovalRequest::findOrFail($id);
        abort_unless($request->isVisibleTo(auth()->user()), 403);

        $this->requestId = $request->id;
        $this->reset('decisionNote');
        $this->resetValidation();
        unset($this->openedRequest);
        $this->stepId = $this->openedRequest?->currentStep()?->id;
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
        if ($this->decidedMeanwhile($request)) {
            return;
        }
        abort_unless($request?->canBeDecidedBy(auth()->user()), 403);
        $this->validate(['decisionNote' => ['nullable', 'string', 'max:500']], [], ['decisionNote' => 'note']);

        if ($problem = $request->problem()) {
            $this->addError('decisionNote', "Can't approve: {$problem}");

            return;
        }

        $step = $request->currentStep()?->name;
        if ($why = $request->approve(auth()->user(), $this->decisionNote)) {
            $this->sayNotDecided($why);

            return;
        }

        $this->closeRequest(in_array($request->status, ApprovalRequest::OPEN, true)
            ? "{$request->title()}: “{$step}” approved. Next: {$request->sentToLabel()}, who has been notified."
            : "{$request->title()} approved. {$request->requesterName()} has been notified.");
    }

    public function reject(): void
    {
        $this->decideAgainst('rejected');
    }

    /** Back to whoever sent it, as a draft, with the reason: they put it right and send it again. */
    public function returnForCorrection(): void
    {
        $this->decideAgainst('returned');
    }

    /** Rejected, or returned for correction: either needs the reason. */
    private function decideAgainst(string $outcome): void
    {
        $request = $this->openedRequest;
        if ($this->decidedMeanwhile($request)) {
            return;
        }
        abort_unless($request?->canBeDecidedBy(auth()->user()) && ($outcome !== 'rejected' || $request->canBeRejected()), 403);
        $this->validate(['decisionNote' => ['required', 'string', 'max:500']], [
            'decisionNote.required' => 'Give the reason, so staff know why.',
        ], ['decisionNote' => 'reason']);

        $user = auth()->user();
        if ($why = $outcome === 'returned' ? $request->returnForCorrection($user, $this->decisionNote) : $request->reject($user, $this->decisionNote)) {
            $this->sayNotDecided($why);

            return;
        }

        $done = $outcome === 'returned' ? 'returned for correction' : 'rejected';
        $this->closeRequest("{$request->title()} {$done}. {$request->requesterName()} has been notified.");
    }

    /**
     * Whether the opened request no longer waits at the step it was opened at: someone else decided that step, or it was
     * withdrawn. Says so, and shows it as it stands now, so no one decides a later step without having seen it.
     */
    private function decidedMeanwhile(?ApprovalRequest $request): bool
    {
        if (! $request || ($step = $request->currentStep()) && $step->id === $this->stepId) {
            return false;
        }
        $this->sayNotDecided($request->alreadyDecidedMessage());

        return true;
    }

    /** Why the decision wasn't made, with the opened request as it stands now. */
    private function sayNotDecided(string $why): void
    {
        unset($this->openedRequest, $this->requests, $this->openStatuses, $this->statusCounts, $this->statusOptions, $this->waitingCount, $this->decidableIds);
        $this->stepId = $this->openedRequest?->currentStep()?->id;
        $this->addError('decisionNote', $why);
        Flux::toast(variant: 'warning', text: $why);
        $this->refreshCounts();
    }

    // ----- Deciding several at once -----

    /**
     * Whether the user decides requests here, so can tick them: a Super Admin, an approver of a step in Configuration >
     * Approval Steps (the CEO, whether or not one is theirs), or someone standing in for one today.
     */
    public function decidesRequests(): bool
    {
        $user = auth()->user();

        return $user->isCeo() || $user->isSuperAdmin() || $user->approvesAStep() || $user->isStandingIn();
    }

    /**
     * Every request in the list (as filtered, on every page) that the user can decide: what "Select all" ticks.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function decidableIds(): array
    {
        if (! $this->decidesRequests()) {
            return [];
        }

        return $this->filteredRequests()->decidableBy(auth()->user())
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

    /** The ticked requests the user can still decide (one may have been decided meanwhile), newest first. */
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

    /** Why a ticked request is left out of $bulkAction, still ticked, or null: it can't be approved as it stands, or its kind is never rejected. */
    public function bulkProblem(ApprovalRequest $request): ?string
    {
        return match (true) {
            $this->bulkAction === 'approve' => ($problem = $request->problem()) ? "Can't be approved yet, so it stays ticked: {$problem}" : null,
            ! $request->canBeRejected() => 'Can only be returned for correction, so it stays ticked: open it to return it.',
            default => null,
        };
    }

    /**
     * One decision for every ticked request, with the same note (a rejection's reason goes to each requester). Those it
     * can't be made for (bulkProblem) are left, still ticked, to open one by one.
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
        // One by one, each checked again under its lock: one decided meanwhile by someone else is left
        foreach ($this->selectedRequests as $request) {
            $why = $this->bulkProblem($request) ?? ($approving ? $request->approve(auth()->user(), $this->bulkNote) : $request->reject(auth()->user(), $this->bulkNote));
            if ($why !== null) {
                $left[] = (string) $request->id;

                continue;
            }
            $decided++;
        }

        $done = $decided.' '.str('request')->plural($decided).' '.($approving ? 'approved' : 'rejected').'.';
        $this->closeBulk(match (count($left)) {
            0 => "{$done} Each requester has been notified.",
            1 => "{$done} 1 can't be ".($approving ? 'approved yet' : 'rejected').' and is still ticked: open it to see why.',
            default => "{$done} ".count($left)." can't be ".($approving ? 'approved yet' : 'rejected').' and are still ticked: open each to see why.',
        }, $left);
    }

    /** @param  array<int, string>  $left  still ticked */
    private function closeBulk(string $message, array $left): void
    {
        Flux::modal('bulk-decision')->close();
        Flux::toast(variant: $left === [] ? 'success' : 'warning', text: $message);
        $this->selected = $left;
        $this->reset('bulkAction', 'bulkNote');
        unset($this->requests, $this->openStatuses, $this->statusCounts, $this->statusOptions, $this->waitingCount, $this->decidableIds, $this->selectedRequests);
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

    /** A receipt on a green card payment request, for whoever sees the request. */
    public function downloadReceipt(int $requestId, int $fileId)
    {
        $request = ApprovalRequest::findOrFail($requestId);
        abort_unless($request->isVisibleTo(auth()->user()) && $request->subject_type === 'payment_request', 403);

        return $request->subject->files()->findOrFail($fileId)->download();
    }

    private function closeRequest(string $message): void
    {
        Flux::modal('approval-request')->close();
        Flux::toast(variant: 'success', text: $message);
        $this->selected = array_values(array_diff($this->selected, [(string) $this->requestId]));
        $this->reset('requestId', 'stepId', 'decisionNote');
        unset($this->openedRequest, $this->requests, $this->openStatuses, $this->statusCounts, $this->statusOptions, $this->waitingCount, $this->decidableIds);
        $this->refreshCounts();
    }

    /** Keep the header bell, or the CEO's Approval requests in the menu, in step. */
    private function refreshCounts(): void
    {
        unset($this->unreadCount, $this->notifications);
        $this->dispatch('notifications-changed');
    }

    public function render()
    {
        return view('livewire.notifications.index')->title($this->seesApprovalsOnly() ? 'Approval Requests' : 'Notifications');
    }
}
