{{-- Renewal > Green Card > New: the contractor and the reason, then its workers whose green card is replaced, a replacement each --}}
<div class="list-page">
    @php
        $contractor = $this->contractor;
        $backUrl = route('green-cards.index');
    @endphp

    <x-breadcrumbs :items="[
        ['label' => 'Renewal'],
        ['label' => 'Green Card', 'href' => $backUrl],
        ['label' => 'New Replacement'],
    ]" />

    <div>
        <flux:heading size="xl" level="1">New Green Card Replacement</flux:heading>
        <flux:subheading>For workers with no renewal to renew their card in. Each worker ticked gets a workorder of their own.</flux:subheading>
    </div>

    <form wire:submit="submit" class="application-form">
        <flux:card size="sm">
            <flux:heading>Replacement</flux:heading>
            <div class="form-grid card-form">
                <flux:field class="span-2">
                    <flux:label>Contractor</flux:label>
                    <flux:select wire:model.live="contractorId" variant="combobox" :filter="false" placeholder="Search the contractor by name or CLAB ID">
                        <x-slot name="input">
                            <flux:select.input wire:model.live.debounce.300ms="contractorSearch" clearable />
                        </x-slot>

                        @foreach ($this->contractorOptions as $option)
                            <flux:select.option :value="(string) $option->id" wire:key="contractor-{{ $option->id }}">{{ $option->isClab() ? 'CLAB' : $option->name.' · '.$option->clab_id }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:error name="contractorId" />
                </flux:field>

                <flux:date-picker wire:model="openedOn" label="Date" :max="today()->toDateString()" />

                <flux:field class="span-2">
                    <flux:label>Reason</flux:label>
                    <flux:radio.group wire:model.live="reason" variant="cards" class="max-sm:flex-col">
                        @foreach (\App\Models\GreenCardReplacement::REASONS as $key => $meta)
                            <flux:radio :value="$key" :label="$meta['label']" :description="$meta['description']" wire:key="reason-{{ $key }}" />
                        @endforeach
                    </flux:radio.group>
                    <flux:error name="reason" />
                </flux:field>

                <flux:field>
                    <flux:label :badge="$this->paysFirst() ? null : 'Optional'">Contractor's payment ref. no.</flux:label>
                    <flux:input wire:model="paymentRef" placeholder="e.g. OR-L-123456-1234" />
                    <flux:error name="paymentRef" />
                </flux:field>
                <flux:field class="span-2">
                    <flux:label badge="Optional">Note</flux:label>
                    <flux:input wire:model="note" placeholder="e.g. the police report no." />
                    <flux:error name="note" />
                </flux:field>
            </div>
        </flux:card>

        <flux:card size="sm" class="table-card">
            <div class="card-header">
                <div>
                    <flux:heading>Workers</flux:heading>
                    <flux:text class="card-header-text">{{ $contractor ? count($workerIds).' ticked' : 'Choose the contractor to see its workers.' }}</flux:text>
                </div>

                @if ($contractor)
                    <div class="worker-tools">
                        <flux:checkbox wire:model.live="includeInactive" label="Include inactive workers" />
                        <flux:input wire:model.live.debounce.300ms="search" icon="search" size="sm" placeholder="Search name, passport no. or permit no." clearable class="worker-search worker-search-long" aria-label="Search the workers" />
                    </div>
                @endif
            </div>

            <flux:error name="workerIds" class="worker-error" />

            @if ($contractor)
                <flux:checkbox.group wire:model.live="workerIds">
                    <flux:table :paginate="$this->workers" bleed container:class="directors-table" class="table-compact">
                        <flux:table.columns>
                            <flux:table.column class="check-col"><span class="sr-only">Ticked</span></flux:table.column>
                            <flux:table.column>Worker</flux:table.column>
                            <flux:table.column>Passport no.</flux:table.column>
                            <flux:table.column>Nationality</flux:table.column>
                            <flux:table.column>Type</flux:table.column>
                            <flux:table.column>Status</flux:table.column>
                            <flux:table.column>Green card expiry</flux:table.column>
                            <flux:table.column>Notes</flux:table.column>
                        </flux:table.columns>

                        <flux:table.rows>
                            @forelse ($this->workers as $worker)
                                @php $on = $this->ongoing->get($worker->id); @endphp
                                <flux:table.row :key="'w-'.$worker->id" class="hover-row">
                                    <flux:table.cell class="check-col">
                                        <flux:checkbox :value="(string) $worker->id" :disabled="$on !== null" :aria-label="'Tick '.$worker->name" />
                                    </flux:table.cell>
                                    <flux:table.cell variant="strong">{{ $worker->name }}</flux:table.cell>
                                    <flux:table.cell>{{ $worker->passport_no }}</flux:table.cell>
                                    <flux:table.cell>{{ $worker->nationality }}</flux:table.cell>
                                    <flux:table.cell>{{ $worker->typeLabel() }}</flux:table.cell>
                                    <flux:table.cell>
                                        <flux:badge size="sm" :color="$worker->statusColor()" inset="top bottom">{{ $worker->statusLabel() }}</flux:badge>
                                    </flux:table.cell>
                                    <flux:table.cell class="tabular">{{ $worker->green_card_expires_at?->format('d M Y') ?? '—' }}</flux:table.cell>
                                    <flux:table.cell>
                                        @if ($on)
                                            <flux:badge size="sm" inset="top bottom">On {{ $on->workorder_no }}</flux:badge>
                                        @elseif (isset($this->renewing[$worker->id]))
                                            {{-- Not a block: a card lost early in a renewal may not wait for it --}}
                                            <flux:badge size="sm" color="amber" inset="top bottom">In a renewal: its green card is renewed there</flux:badge>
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
                                            <flux:text>{{ match (true) { $search !== '' => 'Try a different search.', $includeInactive => 'This contractor has no workers.', default => 'This contractor has no active workers. Tick Include inactive workers to see the others.' } }}</flux:text>
                                        </div>
                                    </flux:table.cell>
                                </flux:table.row>
                            @endforelse
                        </flux:table.rows>
                    </flux:table>
                </flux:checkbox.group>
            @endif
        </flux:card>

        <div class="settings-actions">
            <flux:button variant="filled" :href="$backUrl" wire:navigate>Cancel</flux:button>
            <flux:button type="submit" variant="primary" :disabled="$workerIds === []">{{ count($workerIds) > 1 ? 'Open '.count($workerIds).' replacements' : 'Open replacement' }}</flux:button>
        </div>
    </form>
</div>
