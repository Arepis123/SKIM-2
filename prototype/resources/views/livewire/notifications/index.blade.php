{{-- Notifications ("View all" from the header bell): same layout as Contractor > All contractors --}}
@php
    $isApprover = $this->isApprover();
    $unread = $this->unreadCount;
    $waiting = $this->waitingCount;
@endphp

<div class="list-page">
    <x-breadcrumbs :items="[['label' => 'Notifications', 'href' => route('notifications')]]" />

    <div class="list-header">
        <div>
            <flux:heading size="xl" level="1">Notifications</flux:heading>
            <flux:subheading>
                {{ $isApprover
                    ? 'Requests from staff waiting for your approval, and alerts and messages from SKIM.'
                    : "Management's decisions on your requests, and alerts and messages from SKIM." }}
            </flux:subheading>
        </div>

        @if ($tab === 'notifications' && $unread)
            <flux:button icon="check-check" wire:click="markAllRead">Mark all as read</flux:button>
        @endif
    </div>

    <flux:tab.group class="detail-tabs">
        <flux:tabs wire:model.live="tab">
            @foreach ($isApprover && auth()->user()->isManagement() ? ['approvals', 'notifications'] : ['notifications', 'approvals'] as $name)
                @if ($name === 'approvals')
                    <flux:tab name="approvals">
                        {{ $isApprover ? 'Approval requests' : 'My requests' }}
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

        {{-- Approval requests (Management) / My requests (staff) --}}
        <flux:tab.panel name="approvals" class="tab-panel">
            <div class="list-filters">
                <flux:input wire:model.live.debounce.300ms="search" icon="search" clearable class="list-search"
                    :placeholder="$isApprover ? 'Search reference, worker, contractor or staff name...' : 'Search reference, worker or contractor...'" />

                <flux:select wire:model.live="requestStatus" variant="listbox" placeholder="All statuses" class="list-status" clearable>
                    @foreach (\App\Models\ApprovalRequest::STATUSES as $key => $meta)
                        <flux:select.option :value="$key">{{ $meta['label'] }} ({{ $this->statusCounts[$key] ?? 0 }})</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:select wire:model.live="requestType" variant="listbox" placeholder="All requests" class="list-status" clearable>
                    @foreach (\App\Models\ApprovalRequest::TYPES as $key => $meta)
                        <flux:select.option :value="$key">{{ $meta['label'] }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>

            <flux:card class="table-card">
                <flux:table :paginate="$this->requests" bleed>
                    <flux:table.columns>
                        <flux:table.column>Reference</flux:table.column>
                        <flux:table.column>Request</flux:table.column>
                        <flux:table.column>Details</flux:table.column>
                        @if ($isApprover)
                            <flux:table.column>Requested by</flux:table.column>
                        @endif
                        <flux:table.column>Requested</flux:table.column>
                        <flux:table.column>Status</flux:table.column>
                        <flux:table.column>Decided</flux:table.column>
                        <flux:table.column align="end"><span class="sr-only">Actions</span></flux:table.column>
                    </flux:table.columns>

                    <flux:table.rows>
                        @forelse ($this->requests as $request)
                            <flux:table.row :key="'request-'.$request->id" class="hover-row">
                                <flux:table.cell variant="strong">
                                    <flux:link href="#" variant="ghost" wire:click.prevent="showRequest({{ $request->id }})">{{ $request->reference() }}</flux:link>
                                </flux:table.cell>
                                <flux:table.cell>{{ $request->typeLabel() }}</flux:table.cell>
                                <flux:table.cell class="cell-wrap">{{ $request->summary() }}</flux:table.cell>
                                @if ($isApprover)
                                    <flux:table.cell>{{ $request->requester->name }}</flux:table.cell>
                                @endif
                                <flux:table.cell>{{ $request->requested_at->format('d M Y, g:i a') }}</flux:table.cell>
                                <flux:table.cell>
                                    <flux:badge size="sm" :color="$request->statusColor()" inset="top bottom">{{ $request->statusLabel() }}</flux:badge>
                                </flux:table.cell>
                                <flux:table.cell>
                                    @if ($request->decided_at && $request->status !== 'withdrawn')
                                        {{ $request->decided_at->format('d M Y') }} by {{ $request->decider?->name ?? '—' }}
                                    @elseif ($request->status === 'withdrawn')
                                        {{ $request->decided_at?->format('d M Y') }}
                                    @else
                                        —
                                    @endif
                                </flux:table.cell>
                                <flux:table.cell align="end">
                                    @if ($request->canBeDecidedBy(auth()->user()))
                                        <flux:button size="sm" variant="primary" inset="top bottom" wire:click="showRequest({{ $request->id }})">Review</flux:button>
                                    @else
                                        <flux:button size="sm" variant="ghost" icon="eye" inset="top bottom" wire:click="showRequest({{ $request->id }})" aria-label="View {{ $request->title() }}" />
                                    @endif
                                </flux:table.cell>
                            </flux:table.row>
                        @empty
                            <flux:table.row>
                                <flux:table.cell colspan="{{ $isApprover ? 8 : 7 }}">
                                    <div class="table-empty">
                                        @if ($requestStatus === 'pending' && trim($search) === '' && $requestType === '')
                                            <flux:heading>{{ $isApprover ? 'Nothing waiting for approval' : 'No requests waiting for Management' }}</flux:heading>
                                            <flux:text>{{ $isApprover ? 'New requests from staff appear here and under the bell.' : 'Leave and special pass applications you submit are sent to Management and listed here.' }}</flux:text>
                                        @else
                                            <flux:heading>No requests found</flux:heading>
                                            <flux:text>Try a different search or status.</flux:text>
                                        @endif
                                        <flux:button size="sm" wire:click="$set('requestStatus', '')">Show all requests</flux:button>
                                    </div>
                                </flux:table.cell>
                            </flux:table.row>
                        @endforelse
                    </flux:table.rows>
                </flux:table>
            </flux:card>
        </flux:tab.panel>

        {{-- Everything sent to this user --}}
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
    </flux:tab.group>

    {{-- An approval request: details, and Approve / Reject for Management --}}
    <flux:modal name="approval-request" variant="flyout" class="application-flyout">
        @if ($request = $this->openedRequest)
            @include('livewire.notifications.request-details')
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
                    <flux:button size="sm" variant="primary" icon:trailing="chevron-right" :href="$opened->data['url']" wire:navigate>{{ $opened->data['action'] ?? 'Open' }}</flux:button>
                </div>
            @endif
        @endif
    </flux:modal>
</div>
