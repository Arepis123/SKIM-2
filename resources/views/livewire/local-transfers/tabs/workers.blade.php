{{-- Workers tab: one row per worker in a transfer --}}
<div class="filter-area">
    <div class="list-filters">
        <flux:input
            wire:model.live.debounce.300ms="workerSearch"
            icon="search"
            placeholder="Search worker, passport or permit no., reference or contractor..."
            clearable
            class="list-search"
        />

        <flux:select wire:model.live="workerStatus" variant="listbox" placeholder="All statuses" class="list-status" clearable>
            @foreach (\App\Models\LocalTransfer::STAGES as $key => $meta)
                <flux:select.option :value="$key">{{ $meta['label'] }}</flux:select.option>
            @endforeach
        </flux:select>

        @if ($workerSearch !== '' || $workerStatus !== '')
            <flux:button variant="filled" icon="x" wire:click="clearFilters('workersPage')">Clear filters</flux:button>
        @endif
    </div>
</div>

<flux:card class="table-card">
    <flux:table :paginate="$this->transferWorkers" bleed>
        <flux:table.columns>
            <flux:table.column sticky class="sticky-col">Worker</flux:table.column>
            <flux:table.column>Passport no.</flux:table.column>
            <flux:table.column>From</flux:table.column>
            <flux:table.column>To</flux:table.column>
            <flux:table.column>Reference</flux:table.column>
            <flux:table.column>Worker type</flux:table.column>
            <flux:table.column>Status</flux:table.column>
            <flux:table.column>Submitted</flux:table.column>
            <flux:table.column>Transferred</flux:table.column>
        </flux:table.columns>

        <flux:table.rows>
            @forelse ($this->transferWorkers as $row)
                @php $transfer = $row->transfer; @endphp
                <flux:table.row :key="'tw-'.$row->id" class="hover-row">
                    <flux:table.cell sticky class="sticky-col" variant="strong">
                        <flux:link :href="route('labour.workers.show', $row->worker)" variant="ghost" wire:navigate>{{ $row->worker->name }}</flux:link>
                    </flux:table.cell>
                    <flux:table.cell>{{ $row->worker->passport_no }}</flux:table.cell>
                    <flux:table.cell class="cell-name">{{ $transfer->fromContractor->name }}</flux:table.cell>
                    <flux:table.cell class="cell-name">{{ $transfer->toContractor->name }}</flux:table.cell>
                    <flux:table.cell>
                        <flux:link :href="route('local-transfers.show', ['transfer' => $transfer, 'tab' => 'workers'])" variant="ghost" wire:navigate>{{ $transfer->reference_no }}</flux:link>
                    </flux:table.cell>
                    <flux:table.cell>
                        <flux:badge size="sm" :color="$transfer->isOutsource() ? 'sky' : null" inset="top bottom">{{ $transfer->workerTypeLabel() }}</flux:badge>
                    </flux:table.cell>
                    <flux:table.cell>
                        <flux:badge size="sm" :color="$transfer->stageColor()" inset="top bottom">{{ $transfer->stageLabel() }}</flux:badge>
                        <x-done-badge :record="$transfer" inset="top bottom" />
                    </flux:table.cell>
                    <flux:table.cell>{{ $transfer->submitted_at->format('d M Y') }}</flux:table.cell>
                    <flux:table.cell>{{ $transfer->completed_at?->format('d M Y') ?? '—' }}</flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="9">
                        <div class="table-empty">
                            <flux:heading>No workers found</flux:heading>
                            <flux:text>Try a different search or clear the filters.</flux:text>
                            <flux:button size="sm" wire:click="clearFilters('workersPage')">Clear filters</flux:button>
                        </div>
                    </flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>
</flux:card>
