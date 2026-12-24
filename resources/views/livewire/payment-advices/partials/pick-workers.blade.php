{{-- The workers to renew, when there is no renewal yet: the contractor's Normal workers, the most urgent permits first --}}
@php
    $rows = $this->workers;
    $unavailable = $this->unavailable($rows->getCollection()->modelKeys());
@endphp
<flux:card size="sm" class="table-card">
    <div class="card-header">
        <div>
            <flux:heading>Workers to renew</flux:heading>
            <flux:text class="card-header-text">{{ count($workerIds) }} selected. One payment advice is for workers of one country, all in year 1–10 or all in year 11–13.</flux:text>
        </div>
        <div class="worker-tools">
            <flux:checkbox wire:model.live="includeInactive" label="Include inactive workers" />
            <flux:input wire:model.live.debounce.300ms="search" icon="search" size="sm" placeholder="Search name, passport no. or permit no." clearable class="worker-search worker-search-long" />
        </div>
    </div>

    <flux:error name="workerIds" class="worker-error" />

    <flux:checkbox.group wire:model.live="workerIds">
        <flux:table :paginate="$rows" bleed container:class="directors-table" class="table-compact">
            <flux:table.columns>
                <flux:table.column class="check-col"><flux:checkbox.all aria-label="Select all workers on this page" /></flux:table.column>
                <flux:table.column>Worker</flux:table.column>
                <flux:table.column>Passport no.</flux:table.column>
                <flux:table.column>Nationality</flux:table.column>
                <flux:table.column>Status</flux:table.column>
                <flux:table.column align="end">Year of renewal</flux:table.column>
                <flux:table.column>Permit expiry</flux:table.column>
                <flux:table.column>Notes</flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($rows as $worker)
                    @php
                        $why = $unavailable[$worker->id] ?? null;
                        $expired = (bool) $worker->permit_expires_at?->lt(today());
                    @endphp
                    <flux:table.row :key="'w-'.$worker->id" class="hover-row">
                        <flux:table.cell class="check-col">
                            <flux:checkbox :value="(string) $worker->id" :disabled="(bool) $why" aria-label="Select {{ $worker->name }}" />
                        </flux:table.cell>
                        <flux:table.cell variant="strong">{{ $worker->name }}</flux:table.cell>
                        <flux:table.cell>{{ $worker->passport_no }}</flux:table.cell>
                        <flux:table.cell>{{ $worker->nationality }}</flux:table.cell>
                        <flux:table.cell>
                            <flux:badge size="sm" :color="$worker->statusColor()" inset="top bottom">{{ $worker->statusLabel() }}</flux:badge>
                        </flux:table.cell>
                        <flux:table.cell align="end" class="tabular">{{ \App\Models\PermitRenewal::renewalYearFor($worker) ?? '—' }}</flux:table.cell>
                        <flux:table.cell>
                            <span @class(['tabular', 'expiry-expired' => $expired])>{{ $worker->permit_expires_at?->format('d M Y') ?? '—' }}</span>
                        </flux:table.cell>
                        <flux:table.cell>
                            @if ($why)
                                <flux:badge size="sm" inset="top bottom">{{ $why }}</flux:badge>
                            @else
                                —
                            @endif
                        </flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="8">
                            <div class="table-empty">
                                <flux:heading>No workers found</flux:heading>
                                <flux:text>{{ $search !== '' ? 'Try a different search.' : ($includeInactive ? 'This contractor has no Normal workers.' : 'This contractor has no active Normal workers. Tick Include inactive workers to see the others.') }}</flux:text>
                            </div>
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </flux:checkbox.group>
</flux:card>
