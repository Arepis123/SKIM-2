{{-- A new PLKS FOMEMA request: the contractor's Normal workers from Labour, active ones with the most urgent permit first, 10 a
     page. One on a request not paid yet can't be ticked; one paid in the last year only says so --}}
@php $earlier = $this->earlierRequests; @endphp
<flux:card size="sm" class="table-card">
    <div class="card-header">
        <div>
            <flux:heading>Normal workers</flux:heading>
            <flux:text class="card-header-text">{{ count($workerIds) }} ticked</flux:text>
        </div>
        <div class="worker-tools">
            <flux:checkbox wire:model.live="includeInactive" label="Include inactive workers" />
            <flux:input wire:model.live.debounce.300ms="search" icon="search" size="sm" placeholder="Search name, passport no. or permit no." clearable class="worker-search worker-search-long" />
        </div>
    </div>

    <flux:error name="workerIds" class="worker-error" />
    <flux:error name="workerAmounts" class="worker-error" />

    <flux:checkbox.group wire:model.live="workerIds">
        <flux:table :paginate="$this->normalWorkersPage" bleed container:class="directors-table" class="table-compact">
            <flux:table.columns>
                <flux:table.column class="check-col"><flux:checkbox.all aria-label="Tick all workers on this page" /></flux:table.column>
                <flux:table.column>Worker</flux:table.column>
                <flux:table.column>Passport no.</flux:table.column>
                <flux:table.column>Nationality</flux:table.column>
                <flux:table.column>Status</flux:table.column>
                <flux:table.column>Permit expiry</flux:table.column>
                <flux:table.column>Notes</flux:table.column>
                @if ($varies)
                    <flux:table.column>Amount (RM)</flux:table.column>
                @endif
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($this->normalWorkersPage as $worker)
                    @php $on = $earlier->get($worker->id); @endphp
                    <flux:table.row :key="'w-'.$worker->id" class="hover-row">
                        <flux:table.cell class="check-col">
                            <flux:checkbox :value="(string) $worker->id" :disabled="(bool) $on?->isOpen()" :aria-label="'Tick '.$worker->name" />
                        </flux:table.cell>
                        <flux:table.cell variant="strong">{{ $worker->name }}</flux:table.cell>
                        <flux:table.cell>{{ $worker->passport_no }}</flux:table.cell>
                        <flux:table.cell>{{ $worker->nationality }}</flux:table.cell>
                        <flux:table.cell>
                            <flux:badge size="sm" :color="$worker->statusColor()" inset="top bottom">{{ $worker->statusLabel() }}</flux:badge>
                        </flux:table.cell>
                        <flux:table.cell class="tabular">{{ $worker->permit_expires_at?->format('d M Y') ?? '—' }}</flux:table.cell>
                        <flux:table.cell>
                            @if ($on)
                                <flux:badge size="sm" :color="$on->isOpen() ? 'zinc' : 'amber'" inset="top bottom">{{ $on->isOpen() ? 'On '.$on->reference_no : 'Paid '.$on->paid_at->format('d M Y').', '.$on->reference_no }}</flux:badge>
                            @else
                                —
                            @endif
                        </flux:table.cell>
                        @if ($varies)
                            <flux:table.cell class="appeal-amount-cell">
                                @include('livewire.payment-requests.partials.amount-box', ['id' => $worker->id])
                            </flux:table.cell>
                        @endif
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell :colspan="$varies ? 8 : 7">
                            <div class="table-empty">
                                <flux:heading>No workers found</flux:heading>
                                <flux:text>{{ match (true) { $search !== '' => 'Try a different search.', $includeInactive => 'This contractor has no Normal workers.', default => 'This contractor has no active Normal workers. Tick Include inactive workers to see the others.' } }}</flux:text>
                            </div>
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </flux:checkbox.group>
</flux:card>
