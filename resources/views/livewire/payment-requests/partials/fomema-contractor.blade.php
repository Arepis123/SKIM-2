{{-- A new PLKS FOMEMA request: one contractor's card ($key, $contractor). First the ref. no. of its payment in e-CLAB, as
     it pays there before CLAB does (the user, 30 Dec 2026); SKIM can't check it. Then its Normal workers from Labour, active
     ones with the most urgent permit first, 10 a page: one on a request not paid yet can't be ticked; one paid in the last
     year only says so --}}
@php
    $workers = $this->normalWorkersPage($key);
    $earlier = \App\Models\PaymentRequest::latestFomemaFor($purpose, $workers->getCollection()->pluck('id'));
    $others = $this->otherRequestsOn($key);
@endphp
<flux:card size="sm" class="table-card" wire:key="fomema-{{ $purpose }}-{{ $key }}">
    <div class="card-header">
        <div>
            <flux:heading>{{ $contractor->name }} <span class="beside-name">{{ $contractor->clab_id }}</span></flux:heading>
            <flux:text class="card-header-text">{{ count($ticks[$key]) }} {{ str('worker')->plural(count($ticks[$key])) }} ticked</flux:text>
        </div>
        <flux:button variant="ghost" size="sm" icon="x-mark" wire:click="removeContractor({{ $contractor->id }})" aria-label="Remove {{ $contractor->name }}" />
    </div>

    <div class="form-grid card-form">
        <flux:field>
            <flux:label>e-CLAB payment ref. no.</flux:label>
            <flux:input wire:model.live.blur="paymentRefs.{{ $key }}" placeholder="e.g. OR-L-123456-1234" />
            @if ($others->isNotEmpty())
                <flux:description>Already on {{ $others->map(fn ($request) => "{$request->reference_no} ({$request->lines->count()} ".str('worker')->plural($request->lines->count()).')')->join(', ', ' and ') }}: check that it covers these workers too.</flux:description>
            @endif
            <flux:error name="paymentRefs.{{ $key }}" />
        </flux:field>
    </div>

    <div class="worker-tools card-form">
        <flux:input wire:model.live.debounce.300ms="lists.{{ $key }}.search" icon="search" size="sm" placeholder="Search name, passport no. or permit no." clearable class="worker-search worker-search-long" aria-label="Search the workers of {{ $contractor->name }}" />
        <flux:checkbox wire:model.live="lists.{{ $key }}.inactive" label="Include inactive workers" />
    </div>
    <flux:error name="ticks.{{ $key }}" class="worker-error" />

    <flux:checkbox.group wire:model.live="ticks.{{ $key }}">
        <flux:table :paginate="$workers" bleed container:class="directors-table" class="table-compact">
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
                @forelse ($workers as $worker)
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
                                <flux:text>{{ match (true) { $lists[$key]['search'] !== '' => 'Try a different search.', $lists[$key]['inactive'] => 'This contractor has no Normal workers.', default => 'This contractor has no active Normal workers. Tick Include inactive workers to see the others.' } }}</flux:text>
                            </div>
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </flux:checkbox.group>
</flux:card>
