{{-- VDR dashboard > Summary: the workers' CVs, eVisas and PLKS, processed, printed and not printed yet (VdrProgress), by
     the date they were submitted. Each figure opens Summary by Details with its workers. --}}
@php
    $figures = $this->figures;
    $of = fn (string $step) => 'Of '.number_format($figures["{$step}_processed"]).' processed';
@endphp

<div class="list-filters items-center">
    <flux:select wire:model.live="period" variant="listbox" class="list-status" aria-label="Batches applied for in">
        @foreach ($this->periods as $key => $label)
            <flux:select.option :value="(string) $key">{{ $label }}</flux:select.option>
        @endforeach
    </flux:select>

    <div class="flex flex-wrap items-center gap-x-1.5">
        <flux:text inline>Batches applied for in this period.</flux:text>
        <x-info about="the figures">
            <p>CV processed: the worker's batch was submitted to FWCMS. eVisa processed: their eVisa was submitted.</p>
            <p>Printed and not printed add up to processed. A worker whose application ended before the print (rejected, closed or did not turn up) is left out.</p>
            <p>A worker who comes on an eVisa has no CV to wait for: outsource workers count under CV only until their eVisa is submitted.</p>
        </x-info>
    </div>
</div>

@if ($this->waitingOutside)
    <flux:callout color="amber" icon="clock" inline
        :heading="$this->waitingOutside.' '.str('worker')->plural($this->waitingOutside).' from outside this period '.($this->waitingOutside === 1 ? 'is' : 'are').' still waiting for a CV, eVisa or PLKS'">
        <x-slot name="actions">
            <flux:button size="sm" :href="$this->detailsUrl('waiting', period: 'all')" wire:navigate>View all waiting</flux:button>
        </x-slot>
    </flux:callout>
@endif

{{-- One card, two rows: processed, printed and not printed line up, the CVs above and the eVisas below --}}
<flux:card class="stat-strip">
    <x-stat label="Total workers" icon="users" color="violet" :value="number_format($figures['total'])">
        {{ $figures['left_out'] ? number_format($figures['left_out']).' more ended without a visa' : 'CV or eVisa, printed or to come' }}
    </x-stat>
    <x-stat label="CV processed" icon="file-text" color="blue" :value="number_format($figures['cv_processed'])" :href="$this->detailsUrl('cv_processed')">
        Submitted to FWCMS
    </x-stat>
    <x-stat label="CV printed" icon="printer" color="green" :value="number_format($figures['cv_printed'])" :href="$this->detailsUrl('cv_printed')">
        {{ $of('cv') }}
    </x-stat>
    <x-stat label="CV not printed" icon="clock" color="pink" :value="number_format($figures['cv_waiting'])" :href="$this->detailsUrl('cv_waiting')">
        {{ $of('cv') }}
    </x-stat>
    <x-stat label="CV not processed" icon="circle-x" color="pink" :value="number_format($figures['cv_not_processed'])" :href="$this->detailsUrl('cv_not_processed')">
        Not submitted to FWCMS yet
    </x-stat>
    <x-stat label="eVisa processed" icon="globe" color="blue" :value="number_format($figures['evisa_processed'])" :href="$this->detailsUrl('evisa_processed')">
        eVisa submitted
    </x-stat>
    <x-stat label="eVisa printed" icon="printer" color="green" :value="number_format($figures['evisa_printed'])" :href="$this->detailsUrl('evisa_printed')">
        {{ $of('evisa') }}
    </x-stat>
    <x-stat label="eVisa not printed" icon="clock" color="pink" :value="number_format($figures['evisa_waiting'])" :href="$this->detailsUrl('evisa_waiting')">
        {{ $of('evisa') }}
    </x-stat>
</flux:card>

<div class="flex flex-wrap items-center gap-2">
    <flux:text variant="strong" inline>Count Day</flux:text>
    @foreach (\App\Support\VdrProgress::AGES as $age)
        <flux:badge size="sm" :color="$age['color']">{{ $age['days'] }}: {{ $age['label'] }}</flux:badge>
    @endforeach
    <x-info about="Count Day">
        <p>CV: from the CV submission date to the date the CV was printed.</p>
        <p>eVisa: from the eVisa submission date to the date the eVisa was printed.</p>
        <p>PLKS (JIM): from the date submitted to JIM to the date the PLKS was printed.</p>
        <p>For a date with workers not printed yet, it counts to today, in colour.</p>
    </x-info>
</div>

<div class="dashboard-grid dashboard-grid-2">
    @include('livewire.vdr.partials.submissions', ['step' => 'cv', 'title' => 'CV Processed by Date Submission'])
    @include('livewire.vdr.partials.submissions', ['step' => 'evisa', 'title' => 'eVisa Processed by Date Submission'])
    @include('livewire.vdr.partials.submissions', ['step' => 'plks', 'title' => 'Submission JIM (PLKS)'])

    <flux:card size="sm" class="table-card">
        <div>
            <flux:heading>Quota Approval</flux:heading>
            <flux:text class="card-header-text">Valid quotas today, whatever the period.</flux:text>
        </div>

        <flux:table bleed container:class="directors-table" class="table-compact">
            <flux:table.columns>
                <flux:table.column>Quota</flux:table.column>
                <flux:table.column align="end">Total quota</flux:table.column>
                <flux:table.column align="end">Used</flux:table.column>
                <flux:table.column align="end">Balance</flux:table.column>
            </flux:table.columns>
            <flux:table.rows>
                @foreach (['quota-clab' => 'CLAB', 'quota-majikan' => 'Majikan'] as $key => $label)
                    @php $totals = $this->quotaTotals(\App\Livewire\Vdr\Dashboard::TABS[$key]['quota']); @endphp
                    <flux:table.row :key="$key" class="hover-row">
                        <flux:table.cell>
                            <flux:link :href="route('vdr.dashboard', ['tab' => $key])" wire:navigate>{{ $label }}</flux:link>
                        </flux:table.cell>
                        <flux:table.cell align="end" class="tabular">{{ number_format($totals['total']) }}</flux:table.cell>
                        <flux:table.cell align="end" class="tabular">{{ number_format($totals['used']) }}</flux:table.cell>
                        <flux:table.cell align="end" variant="strong" class="tabular">{{ number_format($totals['balance']) }}</flux:table.cell>
                    </flux:table.row>
                @endforeach
            </flux:table.rows>
        </flux:table>
    </flux:card>
</div>
