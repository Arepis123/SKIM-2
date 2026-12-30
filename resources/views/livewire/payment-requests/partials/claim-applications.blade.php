{{-- A new green card payment request, PLKS or outsource: the applications with a green card to claim back, a card each with
     its own tick-all, as staff claim for several at once (the user, 30 Dec 2026). The proforma invoice no. above is for
     every application ticked that has none of its own here. $claims: Create::shownClaims() --}}
@php $total = count($this->groups); @endphp
<div class="contractor-cards">
    <div class="card-header">
        <div>
            <flux:heading>Applications</flux:heading>
            <flux:text class="card-header-text">Green cards processed and not claimed yet: tick every application you paid for.</flux:text>
        </div>
        @if ($total > 1)
            <flux:input wire:model.live.debounce.300ms="search" size="sm" icon="search" placeholder="Search applications or workers" clearable class="worker-search" aria-label="Search the applications" />
        @endif
    </div>
    <flux:error name="ticks" class="worker-error" />
    <flux:error name="ticks.*.*" class="worker-error" />

    @forelse ($claims as $key => $claim)
        <flux:card size="sm" class="table-card" wire:key="claim-{{ $kind }}-{{ $key }}">
            <flux:checkbox.group wire:model.live="ticks.{{ $key }}">
                <div class="card-header contractor-card-header">
                    <div>
                        <flux:field variant="inline">
                            <flux:checkbox.all />
                            <flux:label>{{ $claim['name'] }} <span class="beside-name">{{ $claim['workers']->count() }} {{ str('worker')->plural($claim['workers']->count()) }}</span></flux:label>
                        </flux:field>
                        <flux:text size="sm" class="card-header-text">
                            Workorder <flux:link :href="route($kind === 'plks' ? 'renewals.show' : 'outsource-renewals.show', $claim['renewal'])" target="_blank">{{ $claim['renewal']->workorder_no }}</flux:link>
                        </flux:text>
                    </div>
                    <div class="worker-search">
                        <flux:input wire:model.live.blur="ownInvoices.{{ $key }}" size="sm" placeholder="Invoice no. if not the one above" aria-label="Proforma invoice no. of {{ $claim['renewal']->workorder_no }}, if not the one above" />
                        <flux:error name="ownInvoices.{{ $key }}" />
                    </div>
                </div>

                <flux:table bleed container:class="directors-table" class="table-compact">
                    <flux:table.columns>
                        <flux:table.column class="check-col"><span class="sr-only">Ticked</span></flux:table.column>
                        <flux:table.column>Worker</flux:table.column>
                        <flux:table.column>Passport no.</flux:table.column>
                        <flux:table.column>New passport no.</flux:table.column>
                        @if ($kind === 'outsource')
                            <flux:table.column>Contractor</flux:table.column>
                        @endif
                        <flux:table.column>Processed</flux:table.column>
                    </flux:table.columns>

                    <flux:table.rows>
                        @foreach ($claim['workers'] as $worker)
                            <flux:table.row :key="'claim-'.$worker->id">
                                <flux:table.cell class="check-col">
                                    <flux:checkbox :value="(string) $worker->id" :aria-label="'Tick '.$worker->name" />
                                </flux:table.cell>
                                <flux:table.cell variant="strong">{{ $worker->name }}</flux:table.cell>
                                <flux:table.cell>{{ $worker->passport_no }}</flux:table.cell>
                                <flux:table.cell>{{ $worker->new_passport_no ?? '—' }}</flux:table.cell>
                                @if ($kind === 'outsource')
                                    <flux:table.cell class="cell-name">{{ $worker->contractorName() }}</flux:table.cell>
                                @endif
                                <flux:table.cell>{{ $worker->gc_processed_at->format('d M Y') }} · {{ $worker->gc_processed_by }}</flux:table.cell>
                            </flux:table.row>
                        @endforeach
                    </flux:table.rows>
                </flux:table>
            </flux:checkbox.group>
        </flux:card>
    @empty
        <flux:card size="sm">
            <flux:text>No application found. Try a different search.</flux:text>
        </flux:card>
    @endforelse

    @if (trim($search) === '' && count($claims) < $total)
        <flux:text size="sm">{{ count($claims) }} of {{ $total }} applications shown: search to find the others.</flux:text>
    @endif
</div>
