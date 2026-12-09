{{-- Worker list card: used by the Workers tab and the full-page view (pass $standalone = true there) --}}
@php
    $workers = $this->workers;
    // Two sticky columns: Passport no. (Flux `sticky`, fixed width) and Worker, pinned right beside it
    // (Permit no. sits between them and scrolls under Worker).
    $passportCol = 'sticky-col w-28 min-w-28 max-w-28';
    $workerCol = 'sticky-col sticky left-28 z-10 after:absolute after:inset-y-0 after:right-0 after:w-8 after:translate-x-full after:pointer-events-none in-data-scrolled-right:after:inset-shadow-[8px_0px_8px_-8px_rgba(0,0,0,0.05)]';
    $total = $contractor->workers;
    $standalone ??= false;
@endphp

<flux:card size="sm" class="table-card">
    <div class="card-header">
        <div>
            <flux:heading>Workers</flux:heading>
            <flux:text class="card-header-text">
                {{ $total }} {{ Str::plural('worker', $total) }} on record with CLAB.
                @if (trim($workerSearch) !== '')
                    Showing {{ $workers->total() }} matching "{{ trim($workerSearch) }}".
                @endif
            </flux:text>
        </div>

        <div class="flex items-center gap-2">
            <div class="w-64">
                <flux:input size="sm" icon="search" placeholder="Search workers" wire:model.live.debounce.300ms="workerSearch" clearable />
            </div>

            <flux:dropdown position="bottom" align="end">
                <flux:button variant="primary" size="sm" icon:trailing="chevron-down">Actions</flux:button>
                <flux:menu>
                    <flux:menu.item icon="download" wire:click="exportWorkers">Export</flux:menu.item>
                    @if (! $standalone && auth()->user()->can('staff'))
                        <flux:menu.item icon="external-link" :href="route('contractors.workers', $contractor)" target="_blank">Open in new tab</flux:menu.item>
                    @endif
                </flux:menu>
            </flux:dropdown>
        </div>
    </div>

    <flux:table :paginate="$workers" bleed container:class="directors-table" class="table-compact">
        <flux:table.columns>
            <flux:table.column sticky :class="$passportCol" sortable :sorted="$workerSort === 'passport_no'" :direction="$workerSortDirection" wire:click="sortWorkers('passport_no')">Passport no.</flux:table.column>
            <flux:table.column sortable :sorted="$workerSort === 'permit_no'" :direction="$workerSortDirection" wire:click="sortWorkers('permit_no')">Permit no.</flux:table.column>
            <flux:table.column :class="$workerCol" sortable :sorted="$workerSort === 'name'" :direction="$workerSortDirection" wire:click="sortWorkers('name')">Worker</flux:table.column>
            <flux:table.column sortable :sorted="$workerSort === 'nationality'" :direction="$workerSortDirection" wire:click="sortWorkers('nationality')">Nationality</flux:table.column>
            <flux:table.column sortable :sorted="$workerSort === 'entered_at'" :direction="$workerSortDirection" wire:click="sortWorkers('entered_at')">Date entry</flux:table.column>
            <flux:table.column sortable :sorted="$workerSort === 'permit_expires_at'" :direction="$workerSortDirection" wire:click="sortWorkers('permit_expires_at')">Permit expires</flux:table.column>
            <flux:table.column sortable :sorted="$workerSort === 'passport_expires_at'" :direction="$workerSortDirection" wire:click="sortWorkers('passport_expires_at')">Passport expiry</flux:table.column>
            <flux:table.column sortable :sorted="$workerSort === 'status'" :direction="$workerSortDirection" wire:click="sortWorkers('status')">Status</flux:table.column>
            <flux:table.column sortable :sorted="$workerSort === 'substatus'" :direction="$workerSortDirection" wire:click="sortWorkers('substatus')">Substatus</flux:table.column>
            <flux:table.column sortable :sorted="$workerSort === 'type'" :direction="$workerSortDirection" wire:click="sortWorkers('type')">Type</flux:table.column>
            <flux:table.column sortable :sorted="$workerSort === 'years'" :direction="$workerSortDirection" wire:click="sortWorkers('years')">Year in Malaysia</flux:table.column>
        </flux:table.columns>

        <flux:table.rows>
            @forelse ($workers as $worker)
                @php
                    $tone = \App\Models\Contractor::expiryTone($worker->permit_expires_at);
                    $passportTone = \App\Models\Contractor::expiryTone($worker->passport_expires_at);
                @endphp
                <flux:table.row :key="'worker-'.$worker->id" class="hover-row">
                    <flux:table.cell variant="strong" sticky :class="$passportCol">{{ $worker->passport_no }}</flux:table.cell>
                    <flux:table.cell>{{ $worker->permit_no ?? '—' }}</flux:table.cell>
                    <flux:table.cell variant="strong" :class="$workerCol">
                        <flux:link :href="route('labour.workers.show', $worker)" variant="ghost" wire:navigate>{{ $worker->name }}</flux:link>
                    </flux:table.cell>
                    <flux:table.cell>{{ $worker->nationality }}</flux:table.cell>
                    <flux:table.cell>{{ $worker->entered_at?->format('d M Y') ?? '—' }}</flux:table.cell>
                    <flux:table.cell><span @class(['expiry-'.$tone => $tone])>{{ $worker->permit_expires_at?->format('d M Y') ?? '—' }}</span></flux:table.cell>
                    <flux:table.cell><span @class(['expiry-'.$passportTone => $passportTone])>{{ $worker->passport_expires_at?->format('d M Y') ?? '—' }}</span></flux:table.cell>
                    <flux:table.cell>
                        <flux:badge size="sm" :color="$worker->statusColor()" inset="top bottom">{{ $worker->statusLabel() }}</flux:badge>
                    </flux:table.cell>
                    <flux:table.cell>{{ $worker->substatusLabel() }}</flux:table.cell>
                    <flux:table.cell>{{ $worker->typeLabel() }}</flux:table.cell>
                    <flux:table.cell>{{ $worker->yearsInMalaysia() ?? '—' }}</flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="11">
                        <div class="table-empty">
                            @if (trim($workerSearch) !== '')
                                <flux:heading>No workers match "{{ trim($workerSearch) }}"</flux:heading>
                                <flux:text>Try another name, passport or permit number.</flux:text>
                            @else
                                <flux:heading>No workers on record</flux:heading>
                                <flux:text>Workers appear here once they are registered with CLAB.</flux:text>
                            @endif
                        </div>
                    </flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>
</flux:card>
