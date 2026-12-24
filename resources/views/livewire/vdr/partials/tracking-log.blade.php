{{-- Tracking log (KeepsVdrLog, KeepsRenewalLog, KeepsLocalTransferLog): what happened, and notes to follow up. Needs $logs (newest first)
     and $what ("workorder", "batch", "renewal" or "transfer"). $module: whose edit right adds notes (default VDR, or Renewal for a renewal).
     $locked: marked as done (CanBeMarkedDone), so no more notes; nor for those with the module view only (Super Admin > Users). --}}
@php $locked = ($locked ?? false) || ! auth()->user()->can('edit-module', $module ?? ($what === 'renewal' ? 'renewal' : 'vdr')); @endphp
<flux:card size="sm" class="table-card">
    <div class="card-header">
        <div>
            <flux:heading>Tracking log</flux:heading>
            <flux:text class="card-header-text">What happened to this {{ $what }}, and notes to follow up. Mark a note done once it has been acted on.</flux:text>
        </div>
        @unless ($locked)
            <flux:button size="sm" wire:click="startLog">New log</flux:button>
        @endunless
    </div>

    <flux:table bleed container:class="directors-table" class="table-compact">
        <flux:table.columns>
            <flux:table.column>Date &amp; time</flux:table.column>
            <flux:table.column>Attend by</flux:table.column>
            <flux:table.column>Remarks</flux:table.column>
            <flux:table.column>Action</flux:table.column>
            <flux:table.column>Action by</flux:table.column>
            <flux:table.column>Completed</flux:table.column>
            <flux:table.column><span class="sr-only">Actions</span></flux:table.column>
        </flux:table.columns>

        <flux:table.rows>
            @forelse ($logs as $log)
                {{-- A transfer's steps are shown in its log unsaved (LocalTransfer::trackingLog), some by their date alone --}}
                <flux:table.row :key="$log->exists ? 'log-'.$log->id : 'step-'.$loop->index" class="hover-row">
                    <flux:table.cell class="tabular">{{ $log->logged_at->format(($log->timed ?? true) ? 'd M Y, g:i a' : 'd M Y') }}</flux:table.cell>
                    <flux:table.cell>{{ $log->attend_by }}</flux:table.cell>
                    <flux:table.cell class="cell-wrap">
                        @if ($log->isOpen())
                            <flux:badge size="sm" color="amber" inset="top bottom">To follow up</flux:badge>
                        @elseif ($log->isNote())
                            <flux:badge size="sm" color="green" inset="top bottom">Done</flux:badge>
                        @endif
                        {{ $log->remarks }}
                    </flux:table.cell>
                    <flux:table.cell class="cell-wrap">{{ $log->action ?? '—' }}</flux:table.cell>
                    <flux:table.cell>{{ $log->action_by ?? '—' }}</flux:table.cell>
                    <flux:table.cell>{{ $log->completed_at?->format('d M Y') ?? '—' }}</flux:table.cell>
                    <flux:table.cell align="end">
                        @if ($log->isOpen() && ! $locked)
                            <flux:button size="xs" inset="top bottom" wire:click="startComplete({{ $log->id }})">Mark done</flux:button>
                        @endif
                    </flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="7">
                        <div class="table-empty">
                            <flux:heading>Nothing logged yet</flux:heading>
                            <flux:text>Add a note for anything to follow up on this {{ $what }}.</flux:text>
                        </div>
                    </flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>
</flux:card>

<flux:modal name="tracking-log-new" class="save-view-modal">
    <form wire:submit="addLog" class="modal-form">
        <div>
            <flux:heading size="lg">New log</flux:heading>
            <flux:text class="card-header-text">Logged now, by {{ auth()->user()->name }}.</flux:text>
        </div>

        <flux:textarea wire:model="logRemarks" label="Remarks" rows="3" placeholder="e.g. Worker cards for 2 workers not handed over yet." />

        <flux:switch wire:model="logFollowUp" label="To follow up" description="Stays open until someone marks it done." />

        <div class="modal-actions">
            <flux:modal.close>
                <flux:button variant="filled">Cancel</flux:button>
            </flux:modal.close>
            <flux:button type="submit" variant="primary">Add to log</flux:button>
        </div>
    </form>
</flux:modal>

<flux:modal name="tracking-log-complete" class="save-view-modal">
    <form wire:submit="completeLog" class="modal-form">
        <div>
            <flux:heading size="lg">Mark done</flux:heading>
            <flux:text class="card-header-text">Record what was done about this note.</flux:text>
        </div>

        <flux:textarea wire:model="logAction" label="Action taken" rows="2" placeholder="e.g. Worker cards handed over to the contractor." />

        <flux:date-picker wire:model="logCompletedAt" label="Completion date" :max="today()->toDateString()" />

        <div class="modal-actions">
            <flux:modal.close>
                <flux:button variant="filled">Cancel</flux:button>
            </flux:modal.close>
            <flux:button type="submit" variant="primary">Mark done</flux:button>
        </div>
    </form>
</flux:modal>
