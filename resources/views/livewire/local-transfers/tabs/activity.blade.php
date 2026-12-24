{{-- Activity tab: what has happened to transfers, newest first --}}
<div class="filter-area">
    <div class="list-filters">
        <flux:input
            wire:model.live.debounce.300ms="activitySearch"
            icon="search"
            placeholder="Search reference, contractor, person or note..."
            clearable
            class="list-search"
        />

        <flux:select wire:model.live="event" variant="listbox" placeholder="All events" class="list-status" clearable>
            @foreach (\App\Models\LocalTransfer::EVENTS as $key => $meta)
                <flux:select.option :value="$key">{{ $meta['label'] }} ({{ $this->eventCounts[$key] ?? 0 }})</flux:select.option>
            @endforeach
        </flux:select>

        @if ($activitySearch !== '' || $event !== '')
            <flux:button variant="filled" wire:click="clearFilters('activityPage')">Clear filters</flux:button>
        @endif
    </div>
</div>

<flux:card class="table-card">
    <flux:table :paginate="$this->activity" bleed>
        <flux:table.columns>
            <flux:table.column>When</flux:table.column>
            <flux:table.column>Event</flux:table.column>
            <flux:table.column>Reference</flux:table.column>
            <flux:table.column>Details</flux:table.column>
            <flux:table.column>By</flux:table.column>
        </flux:table.columns>

        <flux:table.rows>
            @forelse ($this->activity as $item)
                <flux:table.row :key="'ev-'.$item['transfer']->id.'-'.$item['type'].'-'.$item['at']->getTimestamp()" class="hover-row">
                    <flux:table.cell>{{ $item['at']->format($item['timed'] ? 'd M Y, g:i a' : 'd M Y') }}</flux:table.cell>
                    <flux:table.cell>
                        <flux:badge size="sm" :color="$item['color']" :icon="$item['icon']" inset="top bottom">{{ $item['label'] }}</flux:badge>
                    </flux:table.cell>
                    <flux:table.cell>
                        <flux:link :href="route('local-transfers.show', ['transfer' => $item['transfer'], 'tab' => 'log'])" variant="ghost" wire:navigate>{{ $item['transfer']->reference_no }}</flux:link>
                    </flux:table.cell>
                    <flux:table.cell class="cell-wrap">
                        <flux:text variant="strong">{{ $item['transfer']->fromContractor->name }} → {{ $item['transfer']->toContractor->name }}</flux:text>
                        @if ($item['text'])
                            <flux:text size="sm">{{ $item['text'] }}</flux:text>
                        @endif
                    </flux:table.cell>
                    <flux:table.cell>{{ $item['by'] ?? '—' }}</flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="5">
                        <div class="table-empty">
                            <flux:heading>No activity found</flux:heading>
                            <flux:text>Try a different search or clear the filters.</flux:text>
                            <flux:button size="sm" wire:click="clearFilters('activityPage')">Clear filters</flux:button>
                        </div>
                    </flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>
</flux:card>
