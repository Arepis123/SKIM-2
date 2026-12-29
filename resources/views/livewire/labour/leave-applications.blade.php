{{-- Labour > Leave application: same layout as Contractor > All contractors --}}
@php
    // View only in Labour (Super Admin > Users): no adding, editing, returning or cancelling
    $editsLabour = auth()->user()->can('edit-module', 'labour');
@endphp

<div class="list-page">
    <x-breadcrumbs :items="[
        ['label' => 'Labour'],
        ['label' => 'Leave Application', 'href' => route('labour.leave')],
    ]" />

    <div class="list-header">
        <div>
            <flux:heading size="xl" level="1">Leave Applications</flux:heading>
            <flux:subheading>Home leave for workers. Once an application is approved, staff print CLAB's letter for Immigration.</flux:subheading>
        </div>

        @if ($editsLabour)
            <flux:button variant="primary" :href="route('labour.leave.create')" wire:navigate>New application</flux:button>
        @endif
    </div>

    <div class="filter-area">
        {{-- Filter bar --}}
        <div class="list-filters">
            <flux:input
                wire:model.live.debounce.300ms="search"
                icon="search"
                placeholder="Search reference, worker, passport or permit no., or contractor..."
                clearable
                class="list-search"
            />

            <flux:select wire:model.live="status" variant="listbox" placeholder="All statuses" class="list-status" clearable>
                @foreach (\App\Models\LeaveApplication::STATUSES as $key => $meta)
                    <flux:select.option :value="$key">{{ $meta['label'] }} ({{ $this->statusCounts[$key] ?? 0 }})</flux:select.option>
                @endforeach
            </flux:select>

            <flux:dropdown position="bottom" align="start">
                <flux:button>
                    Filters
                    @if ($this->advancedFilterCount())
                        <flux:badge size="sm" color="teal" class="filter-count">{{ $this->advancedFilterCount() }}</flux:badge>
                    @endif
                </flux:button>

                <flux:popover class="filter-popover">
                    <div class="filter-popover-body">
                        <flux:select wire:model.live="reason" variant="listbox" label="Reason" placeholder="Any reason" clearable>
                            @foreach (\App\Support\OptionLists::filterValues('leave-reasons') as $option)
                                <flux:select.option :value="$option">{{ $option }}</flux:select.option>
                            @endforeach
                        </flux:select>

                        <flux:separator variant="subtle" />

                        <flux:switch wire:model.live="upcoming" label="Leaving in the next 14 days" description="Draft, pending or approved leave starting soon." />
                    </div>
                </flux:popover>
            </flux:dropdown>

            <x-saved-views :views="$this->savedViews" :active="$this->activeViewId" :can-save="$this->hasFilters()" />

            @if ($this->hasFilters())
                <flux:button variant="filled" wire:click="clearFilters">Clear filters</flux:button>
            @endif
        </div>

        {{-- Active filter chips --}}
        @if ($chips = $this->activeChips())
            <div class="filter-chips">
                @foreach ($chips as $filter => $label)
                    <flux:badge wire:key="chip-{{ $filter }}">
                        {{ $label }}
                        <flux:badge.close wire:click="removeFilter('{{ $filter }}')" aria-label="Remove filter {{ $label }}" />
                    </flux:badge>
                @endforeach
            </div>
        @endif
    </div>

    <flux:card class="table-card">
        <flux:table :paginate="$this->applications" bleed>
            <flux:table.columns>
                <flux:table.column sticky class="sticky-col" :sortable="true" :sorted="$sortBy === 'reference_no'" :direction="$sortDirection" wire:click="sort('reference_no')">Reference</flux:table.column>
                <flux:table.column :sortable="true" :sorted="$sortBy === 'worker'" :direction="$sortDirection" wire:click="sort('worker')">Worker</flux:table.column>
                <flux:table.column>Passport no.</flux:table.column>
                <flux:table.column :sortable="true" :sorted="$sortBy === 'contractor'" :direction="$sortDirection" wire:click="sort('contractor')">Contractor</flux:table.column>
                <flux:table.column>Reason</flux:table.column>
                <flux:table.column :sortable="true" :sorted="$sortBy === 'leave_from'" :direction="$sortDirection" wire:click="sort('leave_from')">Leave from</flux:table.column>
                <flux:table.column :sortable="true" :sorted="$sortBy === 'return_by'" :direction="$sortDirection" wire:click="sort('return_by')">Return by</flux:table.column>
                <flux:table.column align="end">Days</flux:table.column>
                <flux:table.column>Destination</flux:table.column>
                <flux:table.column>Status</flux:table.column>
                <flux:table.column :sortable="true" :sorted="$sortBy === 'applied_at'" :direction="$sortDirection" wire:click="sort('applied_at')">Applied</flux:table.column>
                <flux:table.column sticky class="sticky-col"><span class="sr-only">Actions</span></flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($this->applications as $leave)
                    <flux:table.row :key="$leave->id" class="hover-row">
                        <flux:table.cell sticky class="sticky-col">{{ $leave->reference_no }}</flux:table.cell>
                        <flux:table.cell variant="strong">
                            <flux:link :href="route('labour.workers.show', $leave->worker)" variant="ghost" wire:navigate>{{ $leave->worker->name }}</flux:link>
                        </flux:table.cell>
                        <flux:table.cell>{{ $leave->worker->passport_no }}</flux:table.cell>
                        <flux:table.cell>
                            <flux:link :href="route('contractors.show', ['contractor' => $leave->contractor, 'tab' => 'workers'])" variant="ghost" wire:navigate>{{ $leave->contractor->name }}</flux:link>
                        </flux:table.cell>
                        <flux:table.cell>{{ $leave->reason }}</flux:table.cell>
                        <flux:table.cell>{{ $leave->leave_from->format('d M Y') }}</flux:table.cell>
                        <flux:table.cell>
                            <span @class(['expiry-expired' => $leave->status() === 'overdue'])>{{ $leave->return_by->format('d M Y') }}</span>
                        </flux:table.cell>
                        <flux:table.cell align="end" class="tabular">{{ $leave->days() }}</flux:table.cell>
                        <flux:table.cell>{{ $leave->destination }}</flux:table.cell>
                        <flux:table.cell>
                            <flux:badge size="sm" :color="$leave->statusColor()" inset="top bottom">{{ $leave->statusLabel() }}</flux:badge>
                        </flux:table.cell>
                        <flux:table.cell>{{ $leave->applied_at->format('d M Y') }}</flux:table.cell>
                        <flux:table.cell sticky align="end" class="sticky-col">
                            <flux:dropdown position="bottom" align="end">
                                <flux:button variant="ghost" size="sm" icon="ellipsis" inset="top bottom" aria-label="Actions for {{ $leave->reference_no }}" />
                                <flux:menu>
                                    <flux:menu.item icon="eye" wire:click="showApplication({{ $leave->id }})">View details</flux:menu.item>
                                    @if ($editsLabour && $leave->isDraft())
                                        <flux:menu.item icon="pencil" :href="route('labour.leave.edit', $leave)" wire:navigate>Edit</flux:menu.item>
                                    @endif
                                    @if ($editsLabour && $leave->approvalRequest?->canBeTakenBackBy(auth()->user()))
                                        <flux:menu.item icon="undo-2" wire:click="act({{ $leave->id }}, 'take-back')">Take back to draft</flux:menu.item>
                                    @endif
                                    @if ($leave->hasLetter())
                                        <flux:menu.item icon="printer" :href="route('leave-applications.letter', $leave)" target="_blank">Print Immigration letter</flux:menu.item>
                                    @endif
                                    @if ($editsLabour && $leave->canMarkReturned())
                                        <flux:menu.item icon="undo-2" wire:click="act({{ $leave->id }}, 'return')">Mark as returned</flux:menu.item>
                                    @endif
                                    @if ($editsLabour && $leave->canCancel())
                                        <flux:menu.separator />
                                        <flux:menu.item icon="trash" variant="danger" wire:click="act({{ $leave->id }}, 'cancel')">Cancel application</flux:menu.item>
                                    @endif
                                </flux:menu>
                            </flux:dropdown>
                        </flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="12">
                            <div class="table-empty">
                                <flux:heading>No leave applications found</flux:heading>
                                <flux:text>Try a different search or clear the filters.</flux:text>
                                <flux:button size="sm" wire:click="clearFilters">Clear filters</flux:button>
                            </div>
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </flux:card>

    {{-- Application details --}}
    <flux:modal name="leave-details" variant="flyout" class="application-flyout">
        @if ($viewing = $this->viewing)
            <div>
                <flux:heading size="lg">{{ $viewing->reference_no }}</flux:heading>
                <div class="status-now">
                    <flux:badge size="sm" :color="$viewing->statusColor()">{{ $viewing->statusLabel() }}</flux:badge>
                </div>
            </div>

            <div>
                <div>
                    <flux:text>Worker</flux:text>
                    <flux:heading>{{ $viewing->worker->name }}</flux:heading>
                </div>
                <div>
                    <flux:text>Passport no.</flux:text>
                    <flux:heading>{{ $viewing->worker->passport_no }}</flux:heading>
                </div>
                <div>
                    <flux:text>Permit no.</flux:text>
                    <flux:heading>{{ $viewing->worker->permit_no ?? '—' }}</flux:heading>
                </div>
                <div>
                    <flux:text>Contractor</flux:text>
                    <flux:heading>{{ $viewing->contractor->name }}</flux:heading>
                </div>
                <div>
                    <flux:text>Reason</flux:text>
                    <flux:heading>{{ $viewing->reason }}</flux:heading>
                </div>
                <div>
                    <flux:text>Destination</flux:text>
                    <flux:heading>{{ $viewing->destination }}</flux:heading>
                </div>
                <div>
                    <flux:text>Leave</flux:text>
                    <flux:heading>{{ $viewing->leave_from->format('d M Y') }} – {{ $viewing->return_by->format('d M Y') }} ({{ $viewing->days() }} days)</flux:heading>
                </div>
                <div>
                    <flux:text>Transportation</flux:text>
                    <flux:heading>{{ $viewing->transportLabel() ?? '—' }}</flux:heading>
                </div>
                <div>
                    <flux:text>Exit terminal</flux:text>
                    <flux:heading>{{ $viewing->exit_point ?? '—' }}</flux:heading>
                </div>

                <div>
                    <flux:text>Attachment</flux:text>
                    @if ($viewing->attachment_path)
                        <flux:link href="#" wire:click.prevent="downloadAttachment({{ $viewing->id }})">{{ $viewing->attachment_name }}</flux:link>
                    @else
                        <flux:heading>—</flux:heading>
                    @endif
                </div>
                <div>
                    <flux:text>Applied</flux:text>
                    <flux:heading>{{ $viewing->applied_at->format('d M Y') }} by {{ $viewing->applied_by }}</flux:heading>
                </div>
                <div>
                    <flux:text>{{ match ($viewing->status) { 'rejected' => 'Rejected', 'cancelled' => 'Cancelled', default => 'Approved' } }}</flux:text>
                    <flux:heading>{{ $viewing->decided_at ? $viewing->decided_at->format('d M Y').' by '.$viewing->decided_by : '—' }}</flux:heading>
                </div>
                <div>
                    <flux:text>Returned</flux:text>
                    <flux:heading>{{ $viewing->returned_at?->format('d M Y') ?? '—' }}</flux:heading>
                </div>
                @if ($viewing->decision_note)
                    <div>
                        <flux:text>Note</flux:text>
                        <flux:heading>{{ $viewing->decision_note }}</flux:heading>
                    </div>
                @endif
            </div>

            <x-approval-callout :request="$viewing->approvalRequest" :next="$viewing->status() === 'approved'" />

            <div class="flyout-actions">
                @if ($viewing->hasLetter())
                    <flux:button size="sm" :href="route('leave-applications.letter', $viewing)" target="_blank">Print Immigration letter</flux:button>
                @endif
                @if ($editsLabour && $viewing->isDraft())
                    <flux:button size="sm" variant="primary" :href="route('labour.leave.edit', $viewing)" wire:navigate>Edit</flux:button>
                @endif
                @if ($editsLabour && $viewing->approvalRequest?->canBeTakenBackBy(auth()->user()))
                    <flux:button size="sm" wire:click="act({{ $viewing->id }}, 'take-back')">Take back to draft</flux:button>
                @endif
                @if ($editsLabour && $viewing->canMarkReturned())
                    <flux:button size="sm" variant="primary" wire:click="act({{ $viewing->id }}, 'return')">Mark as returned</flux:button>
                @endif
            </div>

            <x-approval-chains :requests="$viewing->approvalRequests" />
        @endif
    </flux:modal>

    @php $acting = $this->acting; @endphp

    {{-- Take back: one that waits becomes a draft again --}}
    <flux:modal name="leave-take-back" class="save-view-modal">
        @if ($acting)
            <form wire:submit="takeBack" class="modal-form">
                <x-take-back-text :request="$acting->approvalRequest" :what="'leave '.$acting->reference_no">
                    It becomes a draft, so you can edit it and send it for approval again. It still holds the worker's dates.
                </x-take-back-text>

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="filled">Keep waiting</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="primary">Take back</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>

    {{-- Mark as returned --}}
    <flux:modal name="leave-return" class="save-view-modal">
        @if ($acting)
            <form wire:submit="markReturned" class="modal-form">
                <div>
                    <flux:heading size="lg">Mark {{ $acting->worker->name }} as returned</flux:heading>
                    <flux:text class="card-header-text">Leave {{ $acting->reference_no }}, due back by {{ $acting->return_by->format('d M Y') }}.</flux:text>
                </div>

                <flux:date-picker wire:model="returnedOn" label="Returned on" :max="today()->toDateString()" />

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="filled">Cancel</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="primary">Mark as returned</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>

    {{-- Cancel --}}
    <flux:modal name="leave-cancel" class="save-view-modal">
        @if ($acting)
            <form wire:submit="cancel" class="modal-form">
                <div>
                    <flux:heading size="lg">Cancel leave {{ $acting->reference_no }}?</flux:heading>
                    <flux:text class="card-header-text">{{ $acting->worker->name }}, {{ $acting->leave_from->format('d M Y') }} to {{ $acting->return_by->format('d M Y') }}. Any letter already printed should no longer be used.</flux:text>
                </div>

                <flux:textarea wire:model="decisionNote" label="Reason" rows="2" placeholder="e.g. Worker decided not to travel." />

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="filled">Keep application</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="danger">Cancel application</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>

    <x-save-view-modal example="Home leave, approved" />
</div>
