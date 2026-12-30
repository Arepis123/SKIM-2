{{-- Contractor > Change Status > History. Every contractor's status changes: made here, by SKIM's daily check, or on registration --}}
<div class="filter-area">
    <div class="list-filters">
        <flux:input
            wire:model.live.debounce.300ms="historySearch"
            icon="search"
            placeholder="Search CLAB ID, company, reason or who changed it..."
            clearable
            class="list-search"
        />
        <flux:select wire:model.live="historyStatus" variant="listbox" placeholder="Any new status" class="list-status" clearable>
            @foreach ($statuses as $key => $meta)
                <flux:select.option :value="$key">{{ $meta['label'] }}</flux:select.option>
            @endforeach
        </flux:select>
        @if ($historySearch !== '' || $historyStatus !== '')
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
            @foreach (['date' => 'Date', 'clab_id' => 'CLAB ID', 'company' => 'Company name', 'from' => 'From', 'to' => 'To', 'reason' => 'Reason', 'changed_by' => 'Changed by'] as $column => $heading)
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
                        @if ($change->contractor)
                            <flux:link :href="route('contractors.show', ['contractor' => $change->contractor, 'tab' => 'status'])" wire:navigate>{{ $change->contractor->clab_id }}</flux:link>
                        @else
                            —
                        @endif
                    </flux:table.cell>
                    <flux:table.cell variant="strong" class="cell-wrap">{{ $change->contractor?->name ?? '—' }}</flux:table.cell>
                    <flux:table.cell>
                        @if ($change->from_status)
                            <flux:badge size="sm" :color="$change->color($change->from_status)" inset="top bottom">{{ $change->label($change->from_status) }}</flux:badge>
                        @else
                            —
                        @endif
                    </flux:table.cell>
                    <flux:table.cell>
                        <flux:badge size="sm" :color="$change->color($change->to_status)" inset="top bottom">{{ $change->label($change->to_status) }}</flux:badge>
                    </flux:table.cell>
                    <flux:table.cell class="cell-wrap">{{ $change->reason }}</flux:table.cell>
                    <flux:table.cell>{{ $change->changed_by }}</flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="7">
                        <div class="table-empty">
                            @if ($historySearch !== '' || $historyStatus !== '')
                                <flux:heading>No status changes match</flux:heading>
                                <flux:text>Try another CLAB ID, company, reason, name or status.</flux:text>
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
