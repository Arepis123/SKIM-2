{{-- The workers in a local transfer, and where each one is now: the Workers tab of the transfer and the full-page list
     in its own browser tab ($standalone = true there: no Open in new tab). Searched, sorted and exported as on a
     contractor's Workers tab (ListsLocalTransferWorkers). --}}
@php
    $standalone ??= false;
    $shown = $this->shownWorkers();
    $searching = trim($workerSearch) !== '';
@endphp

<flux:card size="sm" class="table-card">
    <div class="card-header">
        <div>
            <flux:heading>Workers</flux:heading>
            <flux:text class="card-header-text">
                @switch ($transfer->status)
                    @case('completed')
                        {{ $transfer->workersLabel() }} moved on {{ $transfer->completed_at->format('d M Y') }}.
                        @break
                    @case('draft')
                    @case('requested')
                    @case('approved')
                        {{ $transfer->workersLabel() }} in this transfer. Each one's employment changes at handover.
                        @break
                    @default
                        {{ $transfer->workersLabel() }} in this transfer. They stayed where they were.
                @endswitch
                @if ($searching)
                    Showing {{ $shown->count() }} matching "{{ trim($workerSearch) }}".
                @endif
            </flux:text>
        </div>

        <div class="flex items-center gap-2">
            <div class="w-64">
                <flux:input size="sm" icon="search" placeholder="Search workers" wire:model.live.debounce.300ms="workerSearch" clearable />
            </div>

            <flux:dropdown position="bottom" align="end">
                <flux:button icon:trailing="chevron-down" variant="primary" size="sm">Actions</flux:button>
                <flux:menu>
                    <flux:menu.item icon="download" wire:click="exportWorkers">Export</flux:menu.item>
                    @if (! $standalone)
                        <flux:menu.item icon="external-link" :href="route('local-transfers.workers', $transfer)" target="_blank">Open in new tab</flux:menu.item>
                    @endif
                </flux:menu>
            </flux:dropdown>
        </div>
    </div>

    <flux:table bleed container:class="directors-table" class="table-compact">
        <flux:table.columns>
            <flux:table.column sortable :sorted="$workerSort === 'name'" :direction="$workerSortDirection" wire:click="sortWorkers('name')">Worker</flux:table.column>
            <flux:table.column sortable :sorted="$workerSort === 'passport_no'" :direction="$workerSortDirection" wire:click="sortWorkers('passport_no')">Passport no.</flux:table.column>
            <flux:table.column sortable :sorted="$workerSort === 'nationality'" :direction="$workerSortDirection" wire:click="sortWorkers('nationality')">Nationality</flux:table.column>
            <flux:table.column sortable :sorted="$workerSort === 'permit_expires_at'" :direction="$workerSortDirection" wire:click="sortWorkers('permit_expires_at')">Permit expiry</flux:table.column>
            <flux:table.column sortable :sorted="$workerSort === 'status'" :direction="$workerSortDirection" wire:click="sortWorkers('status')">Status</flux:table.column>
            <flux:table.column sortable :sorted="$workerSort === 'contractor'" :direction="$workerSortDirection" wire:click="sortWorkers('contractor')">Now with</flux:table.column>
        </flux:table.columns>

        <flux:table.rows>
            @forelse ($shown as $worker)
                @php $tone = \App\Models\Contractor::expiryTone($worker->permit_expires_at); @endphp
                <flux:table.row :key="'w-'.$worker->id" class="hover-row">
                    <flux:table.cell variant="strong">
                        <flux:link :href="route('labour.workers.show', $worker)" variant="ghost" wire:navigate>{{ $worker->name }}</flux:link>
                    </flux:table.cell>
                    <flux:table.cell>{{ $worker->passport_no }}</flux:table.cell>
                    <flux:table.cell>{{ $worker->nationality }}</flux:table.cell>
                    <flux:table.cell>
                        <span @class(['expiry-'.$tone => $tone])>{{ $worker->permit_expires_at?->format('d M Y') ?? '—' }}</span>
                    </flux:table.cell>
                    <flux:table.cell>
                        <flux:badge size="sm" :color="$worker->statusColor()" inset="top bottom">{{ $worker->statusLabel() }}</flux:badge>
                    </flux:table.cell>
                    <flux:table.cell>{{ $worker->contractor?->name ?? '—' }}</flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="6">
                        <div class="table-empty">
                            @if ($searching)
                                <flux:heading>No workers match "{{ trim($workerSearch) }}"</flux:heading>
                                <flux:text>Try another name, passport no., nationality or contractor.</flux:text>
                            @else
                                <flux:heading>No workers on record</flux:heading>
                                <flux:text>The workers in this transfer will appear here.</flux:text>
                            @endif
                        </div>
                    </flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>
</flux:card>
