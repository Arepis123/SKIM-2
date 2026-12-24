{{-- Notifications ("View all" from the header bell): same layout as Contractor > All contractors --}}
@php
    // The CEO: Approval requests alone, no Notifications tab
    $approvalsOnly = $this->seesApprovalsOnly();
    $unread = $this->unreadCount;
    $waiting = $this->waitingCount;
    // Whoever decides requests ticks them to approve or reject several at once.
    $decides = $this->decidesRequests();
    // Nothing open (pending, or how one stands for anyone else) is decided yet: the column makes room for the ticks.
    $showDecided = in_array($requestStatus, ['', 'approved', 'rejected', 'returned', ...\App\Models\ApprovalRequest::NOT_DECIDED], true);
    $filtered = $requestStatus !== '' || $requestType !== '' || trim($search) !== '';
@endphp

<div class="list-page">
    {{-- The CEO's is their approval list alone: Approval requests, as in their menu --}}
    <x-breadcrumbs :items="[['label' => $approvalsOnly ? 'Approval Requests' : 'Notifications', 'href' => route('notifications')]]" />

    <div class="list-header">
        <div>
            <flux:heading size="xl" level="1">{{ $approvalsOnly ? 'Approval Requests' : 'Notifications' }}</flux:heading>
            <flux:subheading>
                {{ match (true) {
                    $approvalsOnly => 'Requests from staff waiting for your approval.',
                    $decides => 'Requests for approval you decide or sent, and alerts and messages from SKIM.',
                    default => 'Requests for approval you sent or took a step in, and alerts and messages from SKIM.',
                } }}
            </flux:subheading>
        </div>

        @if ($tab === 'notifications' && $unread)
            <flux:button wire:click="markAllRead">Mark all as read</flux:button>
        @endif
    </div>

    <flux:tab.group class="detail-tabs">
        <flux:tabs wire:model.live="tab">
            @foreach ($approvalsOnly ? ['approvals'] : ['notifications', 'approvals'] as $name)
                @if ($name === 'approvals')
                    <flux:tab name="approvals">
                        {{ auth()->user()->sendsForApproval() ? 'My Requests' : 'Approval Requests' }}
                        @if ($waiting)
                            <flux:badge size="sm" color="amber" class="tab-count">{{ $waiting }}</flux:badge>
                        @endif
                    </flux:tab>
                @else
                    <flux:tab name="notifications">
                        Notifications
                        @if ($unread)
                            <flux:badge size="sm" color="teal" class="tab-count">{{ $unread }}</flux:badge>
                        @endif
                    </flux:tab>
                @endif
            @endforeach
        </flux:tabs>

        {{-- My requests (those who send them) or Approval requests (everyone else): those they have a hand in --}}
        <flux:tab.panel name="approvals" class="tab-panel">
            {{-- Who stands in for whom: the only place the CEO, with no bell, is told of theirs but Settings > Away --}}
            @if ($notes = $this->standInNotes)
                <x-callout-stack wire:key="stand-in-notes" class="list-callouts">
                    @foreach ($notes as $note)
                        <div class="approval-callout is-info" wire:key="stand-in-{{ $loop->index }}">
                            <flux:callout color="sky" icon="user-check" :heading="$note['heading']" :text="$note['text']" />
                        </div>
                    @endforeach
                </x-callout-stack>
            @endif

            <div class="list-filters">
                <flux:input wire:model.live.debounce.300ms="search" icon="search" clearable class="list-search"
                    placeholder="Search reference, worker, contractor or staff name..." />

                {{-- Waiting for me first, then how their open requests stand (Pending HOU Operation, Verified...) and the decisions --}}
                {{-- Keyed by its counts: the one chosen would keep showing the count from before a decision --}}
                <flux:select wire:model.live="requestStatus" wire:key="request-status-{{ md5(implode($this->statusOptions)) }}" variant="listbox" placeholder="All statuses" class="list-status" clearable>
                    @foreach ($this->statusOptions as $key => $label)
                        <flux:select.option :value="$key">{{ $label }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:select wire:model.live="requestType" variant="listbox" placeholder="All requests" class="list-status" clearable>
                    @foreach (\App\Models\ApprovalFlow::TYPES as $key => $meta)
                        <flux:select.option :value="$key">{{ $meta['label'] }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>

            @if ($decides)
                @php $decidable = count($this->decidableIds); @endphp
                {{--
                    Shown while anything is ticked, and sticks under the header while scrolling down the list. It stays on the
                    page so it can collapse and fade in and out (Flux's exit transition): Alpine shows it from the ticks, and keeps
                    the last count while it goes. Hidden from the server too, so it doesn't flash before Alpine starts. The inner
                    box fades by opacity rather than x-show, so the collapse measures its full height on the way in, and Livewire
                    leaves its fade alone (wire:ignore.self). Inline actions run right to left: Approve ends the row.
                --}}
                <div class="bulk-callout" style="display: none" x-data="{ count: {{ count($selected) }} }"
                    x-effect="if ($wire.selected.length) count = $wire.selected.length" x-show="$wire.selected.length > 0" x-collapse>
                    <div class="bulk-callout-inner" wire:ignore.self :style="{ opacity: $wire.selected.length > 0 ? 1 : 0 }">
                        <flux:callout icon="check-check" variant="secondary" inline>
                            <flux:callout.heading x-text="count + ' selected'">{{ count($selected) }} selected</flux:callout.heading>
                            <flux:callout.text>Approve or reject them together. You check each one in the next step.</flux:callout.text>
                            <x-slot name="actions">
                                <flux:button wire:click="startBulk('approve')">Approve</flux:button>
                                <flux:button wire:click="startBulk('reject')" class="text-red-600! dark:text-red-500!">Reject</flux:button>
                                @if ($selected && count($selected) < $decidable)
                                    <flux:button variant="filled" wire:click="selectAllDecidable">Select all {{ $decidable }} {{ auth()->user()->isSuperAdmin() ? 'you can decide' : 'waiting for you' }}</flux:button>
                                @endif
                            </x-slot>
                            <x-slot name="controls">
                                <flux:button size="sm" variant="ghost" icon="x" aria-label="Clear selection" wire:click="clearSelection" />
                            </x-slot>
                        </flux:callout>
                    </div>
                </div>
            @endif

            {{-- The ticks show where there is something on the page to decide. --}}
            @php $tickable = $decides && $this->requests->contains(fn ($request) => $request->canBeDecidedBy(auth()->user())); @endphp
            <flux:card class="table-card">
                <flux:checkbox.group wire:model.live="selected">
                <flux:table :paginate="$this->requests" bleed>
                    <flux:table.columns>
                        @if ($tickable)
                            <flux:table.column class="check-col"><flux:checkbox.all aria-label="Select every request on this page you can decide" /></flux:table.column>
                        @endif
                        <flux:table.column>Reference</flux:table.column>
                        <flux:table.column>Request</flux:table.column>
                        <flux:table.column>Details</flux:table.column>
                        <flux:table.column>Requested by</flux:table.column>
                        <flux:table.column>Requested</flux:table.column>
                        <flux:table.column>Status</flux:table.column>
                        @if ($showDecided)
                            <flux:table.column>Decided</flux:table.column>
                        @endif
                        {{-- Whoever decides requests reviews them from here; anyone else opens one from its reference --}}
                        @if ($decides)
                            <flux:table.column align="end"><span class="sr-only">Actions</span></flux:table.column>
                        @endif
                    </flux:table.columns>

                    <flux:table.rows>
                        @forelse ($this->requests as $request)
                            <flux:table.row :key="'request-'.$request->id" class="hover-row">
                                @if ($tickable)
                                    <flux:table.cell class="check-col">
                                        @if ($request->canBeDecidedBy(auth()->user()))
                                            <flux:checkbox :value="(string) $request->id" aria-label="Select {{ $request->title() }}" />
                                        @endif
                                    </flux:table.cell>
                                @endif
                                <flux:table.cell variant="strong">
                                    {{-- To the application itself, for those who open its module; the CEO reviews it here, as do those without the module --}}
                                    @if (! auth()->user()->isCeo() && $request->subject && $request->module() && auth()->user()->canOpen($request->module()))
                                        <flux:link :href="$request->recordUrl()" variant="ghost" wire:navigate>{{ $request->reference() }}</flux:link>
                                    @else
                                        <flux:link href="#" variant="ghost" wire:click.prevent="showRequest({{ $request->id }})">{{ $request->reference() }}</flux:link>
                                    @endif
                                </flux:table.cell>
                                <flux:table.cell>{{ $request->typeLabel() }}</flux:table.cell>
                                <flux:table.cell class="cell-wrap request-summary">
                                    @php $brief = $request->brief(); @endphp
                                    {{ $brief['who'] }}
                                    <flux:text size="sm">{{ $brief['what'] }}</flux:text>
                                </flux:table.cell>
                                <flux:table.cell>{{ $request->requesterName() }}</flux:table.cell>
                                <flux:table.cell>
                                    {{ $request->requested_at->format('d M Y') }}
                                    <flux:text size="sm">{{ $request->requested_at->format('g:i a') }}</flux:text>
                                </flux:table.cell>
                                <flux:table.cell>
                                    {{-- Pending when it waits for them; until it is decided, where it waits, or their own part --}}
                                    @php [$statusLabel, $statusColor] = $request->statusFor(auth()->user()); @endphp
                                    @php
                                        $decidedFor = $request->decidedForBy(auth()->user());
                                        $notes = array_filter([
                                            $request->capacityOf(auth()->user()) === 'stand_in' ? 'You stand in for '.$request->currentStep()->approver()->name : null,
                                            $decidedFor ? "Decided for you by {$decidedFor}" : null,
                                        ]);
                                    @endphp
                                    <flux:badge size="sm" :color="$statusColor" :inset="$notes ? null : 'top bottom'">{{ $statusLabel }}</flux:badge>
                                    @foreach ($notes as $note)
                                        <flux:text size="sm">{{ $note }}</flux:text>
                                    @endforeach
                                </flux:table.cell>
                                @if ($showDecided)
                                    <flux:table.cell>
                                        @if ($request->decided_at && ! in_array($request->status, \App\Models\ApprovalRequest::NOT_DECIDED, true))
                                            {{ $request->decided_at->format('d M Y') }}
                                            <flux:text size="sm">by {{ $request->decided_by_name ?? '—' }}</flux:text>
                                        @else
                                            {{ $request->decided_at?->format('d M Y') ?? '—' }}
                                        @endif
                                    </flux:table.cell>
                                @endif
                                @if ($decides)
                                    <flux:table.cell align="end">
                                        @if ($request->canBeDecidedBy(auth()->user()))
                                            <flux:button size="sm" inset="top bottom" wire:click="showRequest({{ $request->id }})">Review</flux:button>
                                        @else
                                            <flux:button size="sm" variant="ghost" icon="eye" inset="top bottom" wire:click="showRequest({{ $request->id }})" aria-label="View {{ $request->title() }}" />
                                        @endif
                                    </flux:table.cell>
                                @endif
                            </flux:table.row>
                        @empty
                            <flux:table.row>
                                <flux:table.cell colspan="{{ ($decides ? 7 : 6) + ($tickable ? 1 : 0) + ($showDecided ? 1 : 0) }}">
                                    <div class="table-empty">
                                        @if ($requestStatus === 'waiting' && trim($search) === '' && $requestType === '')
                                            <flux:heading>Nothing waiting for you</flux:heading>
                                            <flux:text>Requests that reach your step appear here.</flux:text>
                                            <flux:button size="sm" wire:click="$set('requestStatus', '')">Show all requests</flux:button>
                                        @elseif (! $filtered)
                                            <flux:heading>No requests yet</flux:heading>
                                            <flux:text>Requests for approval that you send, or take a step in, are listed here.</flux:text>
                                        @else
                                            <flux:heading>No requests found</flux:heading>
                                            <flux:text>Try a different search or status.</flux:text>
                                            <flux:button size="sm" wire:click="$set('requestStatus', '')">Show all requests</flux:button>
                                        @endif
                                    </div>
                                </flux:table.cell>
                            </flux:table.row>
                        @endforelse
                    </flux:table.rows>
                </flux:table>
                </flux:checkbox.group>
            </flux:card>
        </flux:tab.panel>

        {{-- Everything sent to this user (not the CEO, who have the approval list alone) --}}
        @unless ($approvalsOnly)
        <flux:tab.panel name="notifications" class="tab-panel">
            <div class="list-filters">
                <flux:radio.group wire:model.live="show" variant="segmented">
                    <flux:radio value="all" label="All" />
                    <flux:radio value="unread" :label="'Unread ('.$unread.')'" />
                </flux:radio.group>

                <flux:select wire:model.live="kind" variant="listbox" placeholder="All kinds" class="list-status" clearable>
                    @foreach (\App\Livewire\Notifications\Index::KINDS as $key => $label)
                        @if (isset($this->kindCounts[$key]) || $kind === $key)
                            <flux:select.option :value="$key">{{ $label }} ({{ $this->kindCounts[$key] ?? 0 }})</flux:select.option>
                        @endif
                    @endforeach
                </flux:select>
            </div>

            @php $notifications = $this->notifications; @endphp
            <flux:card>
                <div class="notification-list">
                    @forelse ($notifications as $notification)
                        <x-notification-row :notification="$notification" wire:click="openNotification('{{ $notification->id }}')" wire:key="n-{{ $notification->id }}" />
                    @empty
                        <div class="table-empty">
                            <flux:heading>{{ $show === 'unread' ? "You're all caught up" : 'No notifications yet' }}</flux:heading>
                            <flux:text>Approvals, alerts and messages from SKIM appear here.</flux:text>
                        </div>
                    @endforelse
                </div>
                @if ($notifications->hasPages())
                    <div class="notification-pages">
                        <flux:pagination :paginator="$notifications" />
                    </div>
                @endif
            </flux:card>
        </flux:tab.panel>
        @endunless
    </flux:tab.group>

    {{-- An approval request: details, and Approve, Return for correction or Reject for whoever may decide it --}}
    <flux:modal name="approval-request" variant="flyout" class="application-flyout">
        @if ($request = $this->openedRequest)
            @include('livewire.notifications.request-details')
        @endif
    </flux:modal>

    {{-- Approve or reject the ticked requests at once --}}
    <flux:modal name="bulk-decision" class="bulk-decision-modal">
        @if ($bulkAction !== '')
            @php
                $approving = $bulkAction === 'approve';
                $chosen = $this->selectedRequests;
                $problems = $chosen->mapWithKeys(fn ($request) => [$request->id => $this->bulkProblem($request)])->filter();
                $count = $chosen->count() - $problems->count();
            @endphp
            <form wire:submit="decideSelected" class="modal-form">
                <div>
                    <flux:heading size="lg">{{ $approving ? 'Approve' : 'Reject' }} {{ $count }} {{ str('request')->plural($count) }}?</flux:heading>
                    <flux:text class="card-header-text">
                        {{ $approving ? 'Each is approved as if you reviewed it on its own, and whoever asked is told.' : 'Each is rejected with the reason below, and whoever asked is told.' }}
                    </flux:text>
                </div>

                <div class="bulk-list">
                    @foreach ($chosen as $request)
                        <div class="bulk-item" wire:key="bulk-{{ $request->id }}">
                            <div class="bulk-item-title">{{ $request->reference() }} <span>· {{ $request->typeLabel() }} · {{ $request->requesterName() }}</span></div>
                            <flux:text size="sm">{{ $request->summary() }}</flux:text>
                            @if ($request->decidesForSomeoneElse(auth()->user()))
                                <flux:text size="sm">{{ $request->currentStep()->name }}, for {{ $request->currentStep()->approver()?->name ?? 'a step with no approver' }}{{ $request->capacityOf(auth()->user()) === 'stand_in' ? ', as their stand-in' : ' as Super Admin' }}</flux:text>
                            @endif
                            @if ($problem = $problems[$request->id] ?? null)
                                <flux:text size="sm" class="bulk-item-problem">{{ $problem }}</flux:text>
                            @endif
                        </div>
                    @endforeach
                </div>

                <flux:textarea wire:model="bulkNote" :label="$approving ? 'Note (optional)' : 'Reason'" rows="2"
                    :placeholder="$approving ? 'Sent to each requester with the approval.' : 'Sent to each requester, e.g. Hold until the new quota is approved.'" />

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="filled">Cancel</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" :class="$approving ? '' : 'text-red-600! dark:text-red-500!'" :disabled="$count === 0">
                        {{ $approving ? 'Approve' : 'Reject' }} {{ $count }}
                    </flux:button>
                </div>
            </form>
        @endif
    </flux:modal>

    {{-- An alert or message from SKIM --}}
    <flux:modal name="notification" variant="flyout" class="activity-flyout">
        @if ($opened = $this->openedNotification)
            <div>
                <flux:heading size="lg">{{ $opened->data['title'] }}</flux:heading>
                <div class="status-now">
                    @php [$kindLabel, $kindColor] = match ($opened->data['kind'] ?? '') { 'message' => ['Message', 'blue'], 'task' => ['Task', 'sky'], default => ['Alert', 'amber'] }; @endphp
                    <flux:badge size="sm" :color="$kindColor">{{ $kindLabel }}</flux:badge>
                    <flux:text>From SKIM, {{ $opened->created_at->format('d M Y, g:i a') }}</flux:text>
                </div>
            </div>

            <div class="notification-message">
                <flux:text>{{ $opened->data['text'] }}</flux:text>
            </div>

            @if (! empty($opened->data['url']))
                <div class="flyout-actions">
                    {{-- A file to download (ExportReady) is followed by the browser, not opened as a page --}}
                    @if (! empty($opened->data['download']))
                        <flux:button size="sm" variant="primary" :href="$opened->data['url']">{{ $opened->data['action'] ?? 'Download' }}</flux:button>
                    @else
                        <flux:button size="sm" variant="primary" :href="$opened->data['url']" wire:navigate>{{ $opened->data['action'] ?? 'Open' }}</flux:button>
                    @endif
                </div>
            @endif
        @endif
    </flux:modal>
</div>
