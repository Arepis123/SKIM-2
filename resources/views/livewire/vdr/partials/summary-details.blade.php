{{-- VDR dashboard > Summary by Details: every worker applied for in the period, by workorder, with the dates of their CV,
     eVisa and PLKS (VdrProgress). One not printed yet shows how long it has waited. --}}
@php
    $workers = $this->workers;
    $filtering = $show !== '' || $on !== '' || trim($search) !== '';
@endphp

<div class="list-filters">
    <flux:input wire:model.live.debounce.300ms="search" icon="search" placeholder="Search worker, passport no., workorder, batch or contractor..." clearable class="list-search" />

    <flux:select wire:model.live="show" variant="listbox" placeholder="All workers" class="list-status" clearable>
        @foreach (\App\Support\VdrProgress::FILTERS as $key => $label)
            <flux:select.option :value="$key">{{ $label }}</flux:select.option>
        @endforeach
    </flux:select>

    <flux:select wire:model.live="period" variant="listbox" class="list-status" aria-label="Batches applied for in">
        @foreach ($this->periods as $key => $label)
            <flux:select.option :value="(string) $key">{{ $label }}</flux:select.option>
        @endforeach
    </flux:select>

    @if ($filtering)
        <flux:button variant="filled" wire:click="clearFilters">Clear filters</flux:button>
    @endif
</div>

<flux:card size="sm" class="table-card">
    <div class="card-header">
        <div>
            <flux:heading>Workers</flux:heading>
            <flux:text class="card-header-text">
                {{ number_format($workers->total()) }} {{ str('worker')->plural($workers->total()) }}{{ $show !== '' ? ': '.\App\Support\VdrProgress::FILTERS[$show] : '' }}{{ $on !== '' ? ', submitted on '.\Illuminate\Support\Carbon::parse($on)->format('d M Y') : '' }}.
            </flux:text>
        </div>
        <flux:button size="sm" wire:click="exportDetails" :disabled="! $workers->total()">Export CSV</flux:button>
    </div>

    <flux:table :paginate="$workers" bleed container:class="directors-table" class="table-compact [&_:is(td,th):not(:first-child):not(:last-child)]:px-2">
        <flux:table.columns>
            <flux:table.column>Workorder</flux:table.column>
            <flux:table.column>Batch</flux:table.column>
            <flux:table.column>Worker</flux:table.column>
            <flux:table.column>CV submitted</flux:table.column>
            <flux:table.column>CV printed</flux:table.column>
            <flux:table.column>eVisa submitted</flux:table.column>
            <flux:table.column>eVisa printed</flux:table.column>
            <flux:table.column>To JIM</flux:table.column>
            <flux:table.column>PLKS printed</flux:table.column>
        </flux:table.columns>

        <flux:table.rows>
            @forelse ($workers as $worker)
                @php $batch = $worker->batch; @endphp
                <flux:table.row :key="'vdr-worker-'.$worker->id" class="hover-row">
                    <flux:table.cell class="cell-name">
                        <flux:link :href="route('vdr.workorders.show', $batch->workorder)" class="tabular" wire:navigate>{{ $batch->workorder->workorder_no }}</flux:link>
                        <flux:text size="sm">{{ $batch->workorder->contractor->name }}</flux:text>
                    </flux:table.cell>
                    <flux:table.cell>
                        <flux:link :href="route('vdr.batches.show', $batch)" class="tabular" wire:navigate>{{ $batch->batch_no }}</flux:link>
                        <div class="mt-1">
                            <flux:badge size="sm" :color="$batch->stageColor()">{{ $batch->stageLabel() }}</flux:badge>
                        </div>
                    </flux:table.cell>
                    <flux:table.cell class="cell-name">
                        <flux:text variant="strong">{{ $worker->name }}</flux:text>
                        <flux:text size="sm">{{ $worker->passport_no }} · {{ $worker->nationality }}{{ $worker->is_ptm ? ' · PTM' : ($worker->no_plks_at ? ' · No PLKS' : '') }}</flux:text>
                    </flux:table.cell>
                    @foreach (array_keys(\App\Support\VdrProgress::STEPS) as $step)
                        @php
                            $submitted = \App\Support\VdrProgress::submittedOn($worker, $step);
                            $printed = $worker->{"{$step}_printed_at"};
                            $count = \App\Support\VdrProgress::countDay($worker, $step);
                        @endphp
                        <flux:table.cell class="tabular">{{ $submitted?->format('d M Y') ?? '—' }}</flux:table.cell>
                        <flux:table.cell>
                            @if ($printed)
                                <div class="tabular">{{ $printed->format('d M Y') }}</div>
                            @endif
                            @if ($count && $printed)
                                <flux:text size="sm"><x-count-day :days="$count['days']" /></flux:text>
                            @elseif ($count)
                                <x-count-day :days="$count['days']" :age="$count['age']" />
                            @elseif (! $printed)
                                —
                            @endif
                        </flux:table.cell>
                    @endforeach
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="9">
                        <div class="table-empty">
                            <flux:heading>No workers found</flux:heading>
                            <flux:text>{{ $filtering ? 'Try a different search, period or filter.' : 'No worker was applied for in this period.' }}</flux:text>
                            @if ($filtering)
                                <flux:button size="sm" wire:click="clearFilters">Clear filters</flux:button>
                            @endif
                        </div>
                    </flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>
</flux:card>
