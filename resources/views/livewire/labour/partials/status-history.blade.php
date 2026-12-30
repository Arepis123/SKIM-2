{{-- Labour > Change Status > History. Every worker's status changes: made here, by a PLKS renewal, or by a local transfer back to CLAB --}}
<div class="filter-area">
    <div class="list-filters">
        <flux:input
            wire:model.live.debounce.300ms="historySearch"
            icon="search"
            placeholder="Search passport no., worker, reason or who changed it..."
            clearable
            class="list-search"
        />
        <flux:select wire:model.live="historySubstatus" variant="listbox" placeholder="Any new substatus" class="list-status" searchable clearable>
            @foreach (array_keys($substatusGroups) as $substatus)
                <flux:select.option :value="$substatus">{{ $substatus }}</flux:select.option>
            @endforeach
        </flux:select>
        @if ($historySearch !== '' || $historySubstatus !== '')
            <flux:button variant="filled" wire:click="clearHistoryFilters">Clear filters</flux:button>
        @endif
    </div>
</div>
<flux:card size="sm" class="table-card">
    <div class="card-header">
        <div>
            <flux:heading>Status history</flux:heading>
            <flux:text class="card-header-text">Every change, newest first.</flux:text>
        </div>
    </div>
    <flux:table :paginate="$this->history" bleed container:class="directors-table" class="table-compact">
        <flux:table.columns>
            @foreach (['date' => 'Date', 'passport' => 'Passport no.', 'worker' => 'Worker', 'from' => 'From', 'to' => 'To', 'reason' => 'Reason', 'changed_by' => 'Changed by'] as $column => $heading)
                <flux:table.column :sortable="true" :sorted="$historySortBy === $column" :direction="$historySortDirection" wire:click="sortHistory('{{ $column }}')">{{ $heading }}</flux:table.column>
            @endforeach
        </flux:table.columns>
        <flux:table.rows>
            @forelse ($this->history as $change)
                <flux:table.row :key="'history-'.$change->id" class="hover-row">
                    @php
                        $at = $change->changed_at;
                        $when = match (true) {
                            $at->isToday() => $at->format('g:i a'),
                            $at->isCurrentYear() => $at->format('d M'),
                            default => $at->format('d M Y'),
                        };
                    @endphp
                    <flux:table.cell class="tabular">
                        <time datetime="{{ $at->toIso8601String() }}" title="{{ $at->format('d M Y, g:i a') }}">{{ $when }}</time>
                    </flux:table.cell>
                    <flux:table.cell>
                        @if ($change->worker)
                            <flux:link :href="route('labour.workers.show', $change->worker)" wire:navigate>{{ $change->worker->passport_no }}</flux:link>
                        @else
                            —
                        @endif
                    </flux:table.cell>
                    <flux:table.cell variant="strong" class="cell-wrap">{{ $change->worker?->name ?? '—' }}</flux:table.cell>
                    <flux:table.cell>
                        @if ($change->from_substatus)
                            <flux:badge size="sm" :color="$statuses[$change->from_status]['color'] ?? 'zinc'" inset="top bottom">{{ $change->from_substatus }}</flux:badge>
                        @else
                            —
                        @endif
                    </flux:table.cell>
                    <flux:table.cell>
                        <flux:badge size="sm" :color="$statuses[$change->to_status]['color'] ?? 'zinc'" inset="top bottom">{{ $change->to_substatus }}</flux:badge>
                    </flux:table.cell>
                    <flux:table.cell class="cell-wrap">{{ $change->reason }}</flux:table.cell>
                    <flux:table.cell>{{ $change->changed_by }}</flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="7">
                        <div class="table-empty">
                            @if ($historySearch !== '' || $historySubstatus !== '')
                                <flux:heading>No status changes match</flux:heading>
                                <flux:text>Try another passport no., worker, reason, name or substatus.</flux:text>
                            @else
                                <flux:heading>No status changes recorded</flux:heading>
                            @endif
                        </div>
                    </flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>
</flux:card>
