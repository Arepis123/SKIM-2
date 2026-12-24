{{-- Renewal > Outsource renewal > New: an arrival batch, then its outsource workers to renew --}}
<div class="list-page">
    @php $backUrl = route('outsource-renewals.index'); @endphp

    <x-breadcrumbs :items="[
        ['label' => 'Renewal'],
        ['label' => 'Outsource Renewal', 'href' => $backUrl],
        ['label' => 'New Renewal'],
    ]" />

    <div>
        <flux:heading size="xl" level="1">New Outsource Renewal</flux:heading>
        <flux:subheading>Pick the arrival batch whose permits end soon. Its workers due within {{ \App\Models\OutsourceRenewal::DUE_WITHIN_MONTHS }} months come ticked.</flux:subheading>
    </div>

    <form wire:submit="submit" class="application-form">
        <flux:card size="sm">
            <flux:heading>Renewal</flux:heading>
            <div class="form-grid card-form">
                <flux:select wire:model.live="batchNo" variant="listbox" searchable label="Arrival batch" placeholder="Choose the batch" class="span-2" clearable>
                    @foreach ($this->batchOptions as $option)
                        <flux:select.option :value="(string) $option->no" wire:key="batch-{{ $option->no }}">
                            Batch {{ $option->no }} · entered {{ \Illuminate\Support\Carbon::parse($option->entered_on)->format('d M Y') }}
                            · {{ $option->due ? $option->due.' due' : $option->workers.' '.str('worker')->plural($option->workers) }}{{ $option->ends_on ? ', permits end '.\Illuminate\Support\Carbon::parse($option->ends_on)->format('d M Y') : '' }}
                        </flux:select.option>
                    @endforeach
                </flux:select>
                <flux:error name="batchNo" class="span-2" />

                <flux:date-picker wire:model="openedAt" label="Date opened" :max="today()->toDateString()" />
            </div>
        </flux:card>

        @php $batch = $this->batch; @endphp
        <flux:card size="sm" class="table-card">
            <div class="card-header">
                <div>
                    <flux:heading>{{ $search !== '' ? 'Outsource workers' : ($batch ? $batch->label() : 'Outsource workers') }}</flux:heading>
                    @if ($batch || $search !== '')
                        <div class="card-header-text">
                            <flux:text inline>{{ count($workerIds) }} selected{{ $this->fromOtherBatches && $batch ? ', '.$this->fromOtherBatches.' from other batches' : '' }}</flux:text>
                            <x-info about="the workers list">
                                <p>Workers in an open renewal aren't listed.</p>
                                <p>Search to add a worker from another batch.</p>
                                <p>One renewal holds one nationality: workers of two are saved as two renewals.</p>
                            </x-info>
                        </div>
                    @else
                        <flux:text class="card-header-text">Choose the batch, or search for a worker.</flux:text>
                    @endif
                </div>

                <div class="worker-tools">
                    <flux:checkbox wire:model.live="includeInactive" label="Include inactive workers" />
                    <flux:input wire:model.live.debounce.300ms="search" icon="search" size="sm" placeholder="Search any batch: name, passport no. or permit no." clearable class="worker-search worker-search-long" />
                </div>
            </div>

            <flux:error name="workerIds" class="worker-error" />

            @if ($batch || $search !== '')
                <flux:checkbox.group wire:model.live="workerIds">
                    <flux:table :paginate="$this->workers" bleed container:class="directors-table" class="table-compact">
                        <flux:table.columns>
                            <flux:table.column class="check-col"><flux:checkbox.all aria-label="Select all workers on this page" /></flux:table.column>
                            <flux:table.column>Worker</flux:table.column>
                            <flux:table.column>Passport no.</flux:table.column>
                            <flux:table.column>Nationality</flux:table.column>
                            <flux:table.column>Contractor</flux:table.column>
                            <flux:table.column>Status</flux:table.column>
                            <flux:table.column>Permit expiry</flux:table.column>
                            <flux:table.column>Passport expiry</flux:table.column>
                            <flux:table.column>Notes</flux:table.column>
                        </flux:table.columns>

                        <flux:table.rows>
                            @forelse ($this->workers as $worker)
                                @php
                                    $warning = \App\Models\PermitRenewal::workerWarning($worker);
                                    $expired = (bool) $worker->permit_expires_at?->lt(today());
                                    $daysLeft = $worker->permit_expires_at ? (int) today()->diffInDays($worker->permit_expires_at, false) : null;
                                    $passportEndsFirst = \App\Models\PermitRenewal::passportEndsFirst($worker);
                                    $otherBatch = $batch && $worker->arrival_batch_no !== $batch->no;
                                @endphp
                                <flux:table.row :key="'w-'.$worker->id" class="hover-row">
                                    <flux:table.cell class="check-col">
                                        <flux:checkbox :value="(string) $worker->id" aria-label="Select {{ $worker->name }}" />
                                    </flux:table.cell>
                                    <flux:table.cell variant="strong">{{ $worker->name }}</flux:table.cell>
                                    <flux:table.cell>{{ $worker->passport_no }}</flux:table.cell>
                                    <flux:table.cell>{{ $worker->nationality }}</flux:table.cell>
                                    <flux:table.cell class="cell-name">{{ $worker->contractor?->isClab() ? 'CLAB' : $worker->contractor?->name }}</flux:table.cell>
                                    <flux:table.cell>
                                        <flux:badge size="sm" :color="$worker->statusColor()" inset="top bottom">{{ $worker->substatusLabel() }}</flux:badge>
                                    </flux:table.cell>
                                    <flux:table.cell>
                                        @if ($worker->permit_expires_at)
                                            <span @class(['tabular', 'expiry-expired' => $expired])>{{ $worker->permit_expires_at->format('d M Y') }}</span>
                                            <flux:text size="sm">{{ $expired ? 'Expired '.abs($daysLeft).' '.str('day')->plural(abs($daysLeft)).' ago' : $daysLeft.' '.str('day')->plural($daysLeft).' left' }}</flux:text>
                                        @else
                                            —
                                        @endif
                                    </flux:table.cell>
                                    <flux:table.cell>
                                        @if ($worker->passport_expires_at)
                                            <span @class(['tabular', 'expiry-soon' => $passportEndsFirst])>{{ $worker->passport_expires_at->format('d M Y') }}</span>
                                            @if ($passportEndsFirst)
                                                <flux:text size="sm">Before the new permit</flux:text>
                                            @endif
                                        @else
                                            —
                                        @endif
                                    </flux:table.cell>
                                    <flux:table.cell>
                                        @if ($warning || $otherBatch)
                                            <div class="flex flex-wrap gap-1">
                                                @if ($otherBatch)
                                                    <flux:badge size="sm" color="zinc" inset="top bottom">{{ $worker->arrival_batch_no ? 'Batch '.$worker->arrival_batch_no : 'No batch' }}</flux:badge>
                                                @endif
                                                @if ($warning)
                                                    <flux:badge size="sm" :color="str_starts_with($warning, 'Past') ? 'red' : 'amber'" inset="top bottom">{{ $warning }}</flux:badge>
                                                @endif
                                            </div>
                                        @else
                                            —
                                        @endif
                                    </flux:table.cell>
                                </flux:table.row>
                            @empty
                                <flux:table.row>
                                    <flux:table.cell colspan="9">
                                        <div class="table-empty">
                                            <flux:heading>No workers found</flux:heading>
                                            <flux:text>{{ $search !== '' ? 'Try a different search.' : 'Every worker of this batch is in an open renewal, or inactive.' }}</flux:text>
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
            <flux:button type="submit" variant="primary">
                Open as draft{{ count($workerIds) ? ' ('.count($workerIds).')' : '' }}
            </flux:button>
        </div>
    </form>

    {{-- Workers of more than one nationality: one renewal each, once staff confirm --}}
    <flux:modal name="outsource-split" class="save-view-modal">
        @php $groups = count($workerIds) > 1 ? $this->renewalsToOpen : collect(); @endphp
        @if ($groups->count() > 1)
            <div class="modal-form">
                <div>
                    <flux:heading size="lg">Open {{ $groups->count() }} renewals?</flux:heading>
                    <flux:text class="card-header-text">One renewal holds one nationality. Each gets its own workorder no.</flux:text>
                </div>

                <div class="split-list">
                    @foreach ($groups as $nationality => $workers)
                        <div wire:key="split-{{ $loop->index }}">
                            <div class="split-list-title">
                                <flux:heading>{{ $nationality }}</flux:heading>
                            </div>
                            <flux:text>{{ $workers->count() }} {{ str('worker')->plural($workers->count()) }}</flux:text>
                        </div>
                    @endforeach
                </div>

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="filled">Go back</flux:button>
                    </flux:modal.close>
                    <flux:button variant="primary" wire:click="submit(true)">Open {{ $groups->count() }} drafts</flux:button>
                </div>
            </div>
        @endif
    </flux:modal>
</div>
