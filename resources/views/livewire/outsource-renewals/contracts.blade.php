{{-- Renewal > Outsource renewal > New contracts: renewed workers with a contractor, a new contract for each contractor --}}
<div class="list-page">
    @php
        $renewal = $this->renewal;
        $backUrl = $renewal ? route('outsource-renewals.show', $renewal) : route('outsource-renewals.index');
        $end = $this->contractEnd;
        $startsOn = $this->startDate();
        $earliest = $this->earliestStart;
        $contractors = $this->contractorsPicked;
    @endphp

    <x-breadcrumbs :items="array_values(array_filter([
        ['label' => 'Renewal'],
        ['label' => 'Outsource renewal', 'href' => route('outsource-renewals.index')],
        $renewal ? ['label' => $renewal->workorder_no, 'href' => $backUrl] : null,
        ['label' => 'New contracts'],
    ]))" />

    <div>
        <flux:heading size="xl" level="1">New contracts</flux:heading>
        <flux:subheading>Renewed outsource workers with a contractor and no new contract yet. Each contractor's workers share one contract.</flux:subheading>
    </div>

    {{-- Just made: print them for both parties to sign --}}
    @if ($made !== [])
        <flux:callout color="green" icon="circle-check" :heading="count($made) === 1 ? 'Contract made' : count($made).' contracts made'">
            <flux:callout.text>Print {{ count($made) === 1 ? 'it' : 'each' }} for both parties to sign.</flux:callout.text>
            <div class="made-contracts">
                @foreach ($made as $contract)
                    <flux:button size="sm" :href="route('outsource-renewals.contract', $contract['contract_id'])" target="_blank" wire:key="made-{{ $contract['contract_id'] }}">
                        Print for {{ $contract['contractor'] }} ({{ $contract['workers'] }})
                    </flux:button>
                @endforeach
            </div>
        </flux:callout>
    @endif

    <form wire:submit="submit" class="application-form">
        <flux:card size="sm">
            <flux:heading>Contract</flux:heading>
            <div class="form-grid card-form">
                <flux:date-picker wire:model.live="startsOn" label="Contract start"
                    :min="$earliest?->toDateString()" :max="today()->addDays(90)->toDateString()" />

                {{-- Usually 12 months; now and then shorter --}}
                <flux:select wire:model.live="months" label="Contract length">
                    @foreach (range(\App\Support\OutsourceContract::MAX_MONTHS, 1) as $length)
                        <flux:select.option :value="(string) $length">{{ $length }} {{ str('month')->plural($length) }}</flux:select.option>
                    @endforeach
                </flux:select>

                @if ($startsOn && $end)
                    <flux:callout icon="calendar" color="sky" class="span-2"
                        :heading="\App\Support\OutsourceContract::periodLabel((int) $months).': '.$startsOn->format('d M Y').' to '.$end->format('d M Y')"
                        :text="count($workerIds) ? count($workerIds).' '.str('worker')->plural(count($workerIds)).' on '.$contractors.' '.str('contract')->plural($contractors).'. They are due back with CLAB by '.$end->format('d M Y').'.' : 'Select the workers below.'" />
                @endif
            </div>
        </flux:card>

        <flux:card size="sm" class="table-card">
            <div class="card-header">
                <div>
                    <flux:heading>Renewed workers</flux:heading>
                    <div class="card-header-text">
                        <flux:text inline>{{ count($workerIds) }} selected</flux:text>
                        <x-info about="the renewed workers">
                            <p>Listed once their ePass and TP are with the contractor (e-CLAB).</p>
                            <p>A worker back with CLAB, or moved to another contractor since, isn't listed.</p>
                            <p>The contract a worker is on with that contractor ends early the day the new one starts.</p>
                        </x-info>
                    </div>
                </div>

                <div class="worker-tools">
                    <flux:select wire:model.live="renewalId" variant="listbox" size="sm" placeholder="All renewals" clearable class="worker-search">
                        @foreach ($this->renewalOptions as $option)
                            <flux:select.option :value="(string) $option->id" wire:key="renewal-{{ $option->id }}">{{ $option->workorder_no }} ({{ $option->workers }})</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:input wire:model.live.debounce.300ms="search" icon="search" size="sm" placeholder="Search name, passport no. or contractor" clearable class="worker-search worker-search-long" />
                </div>
            </div>

            <flux:error name="workerIds" class="worker-error" />

            <flux:checkbox.group wire:model.live="workerIds">
                <flux:table :paginate="$this->lines" bleed container:class="directors-table" class="table-compact">
                    <flux:table.columns>
                        <flux:table.column class="check-col"><flux:checkbox.all aria-label="Select all workers on this page" /></flux:table.column>
                        <flux:table.column>Worker</flux:table.column>
                        <flux:table.column>Passport no.</flux:table.column>
                        <flux:table.column>Contractor</flux:table.column>
                        <flux:table.column>Renewal</flux:table.column>
                        <flux:table.column>New permit until</flux:table.column>
                        <flux:table.column>Contract ends</flux:table.column>
                        <flux:table.column>Notes</flux:table.column>
                    </flux:table.columns>

                    <flux:table.rows>
                        @forelse ($this->lines as $line)
                            @php
                                $worker = $line->labourWorker;
                                $contractEnds = $worker?->contract_expires_at;
                                $limit = $end ? $worker?->workLimitProblem($end) : null;
                                $afterPermit = $end && $line->new_permit_expires_at && $end->gt($line->new_permit_expires_at);
                            @endphp
                            <flux:table.row :key="'line-'.$line->id" class="hover-row">
                                <flux:table.cell class="check-col">
                                    <flux:checkbox :value="(string) $line->id" aria-label="Select {{ $line->name }}" />
                                </flux:table.cell>
                                <flux:table.cell variant="strong">{{ $line->name }}</flux:table.cell>
                                <flux:table.cell>{{ $line->passport_no }}</flux:table.cell>
                                <flux:table.cell class="cell-name">{{ $worker?->contractor?->name ?? '—' }}</flux:table.cell>
                                <flux:table.cell>
                                    <flux:link :href="route('outsource-renewals.show', $line->outsource_renewal_id)" variant="ghost" wire:navigate>{{ $line->renewal->workorder_no }}</flux:link>
                                </flux:table.cell>
                                <flux:table.cell class="tabular">{{ $line->new_permit_expires_at?->format('d M Y') ?? '—' }}</flux:table.cell>
                                <flux:table.cell @class(['tabular', 'expiry-expired' => $contractEnds?->lt(today())])>{{ $contractEnds?->format('d M Y') ?? '—' }}</flux:table.cell>
                                <flux:table.cell>
                                    @if ($limit || $afterPermit)
                                        <div class="flex flex-wrap gap-1">
                                            @if ($limit)
                                                <flux:badge size="sm" color="red" inset="top bottom">{{ str_starts_with($limit, 'Past') ? 'Past the 13-year limit' : '13-year limit '.$worker->workLimitDate()->format('d M Y') }}</flux:badge>
                                            @endif
                                            @if ($afterPermit)
                                                <flux:badge size="sm" color="amber" inset="top bottom">Ends after the permit</flux:badge>
                                            @endif
                                        </div>
                                    @else
                                        —
                                    @endif
                                </flux:table.cell>
                            </flux:table.row>
                        @empty
                            <flux:table.row>
                                <flux:table.cell colspan="8">
                                    <div class="table-empty">
                                        <flux:heading>{{ $search !== '' ? 'No workers found' : 'No contracts to make' }}</flux:heading>
                                        <flux:text>{{ $search !== '' ? 'Try a different search.' : 'Every renewed worker with a contractor has a new contract.' }}</flux:text>
                                    </div>
                                </flux:table.cell>
                            </flux:table.row>
                        @endforelse
                    </flux:table.rows>
                </flux:table>
            </flux:checkbox.group>
        </flux:card>

        <div class="settings-actions">
            <flux:button variant="filled" :href="$backUrl" wire:navigate>Cancel</flux:button>
            <flux:button type="submit" variant="primary">
                Make {{ $contractors === 1 ? 'contract' : 'contracts' }}{{ count($workerIds) ? ' ('.count($workerIds).')' : '' }}
            </flux:button>
        </div>
    </form>
</div>
