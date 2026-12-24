{{-- A renewal's Workers tab: the runaway workers of the contractors it asks (App\Livewire\Concerns\AsksAboutRunaways), once
     their ePass is ready, with each one's Cancel Permit fee and answer. With more than one contractor, each worker's is named. --}}
@if (($runawayRows = $this->runawayRows)->isNotEmpty())
    @php
        $fees = \App\Support\OptionLists::cancelPermitFees();
        $runawayContractors = $runawayRows->pluck('worker.contractor')->filter()->unique('id');
        $oneContractor = $runawayContractors->count() === 1 ? $runawayContractors->first() : null;
    @endphp
    <flux:card size="sm" class="table-card">
        <div class="card-header">
            <div>
                <flux:heading>Runaway workers</flux:heading>
                <flux:text class="card-header-text">
                    {{ $oneContractor ? $oneContractor->name.'\'s workers' : 'Workers of the contractors in this renewal' }} who are Runaway in SKIM, asked about with the ePass. Each still with them is set back to Hired; for each no longer with them, CLAB cancels the permit at JIM once the police report and fee are in.
                </flux:text>
            </div>

            @if ($editsRenewals && $this->runawaysToAsk->isNotEmpty())
                <flux:button size="sm" wire:click="startRunawayAnswers">Record answers</flux:button>
            @endif
        </div>

        <flux:table bleed container:class="directors-table" class="table-compact">
            <flux:table.columns>
                <flux:table.column>Worker</flux:table.column>
                @unless ($oneContractor)
                    <flux:table.column>Contractor</flux:table.column>
                @endunless
                <flux:table.column>Nationality</flux:table.column>
                <flux:table.column align="end">Cancel Permit fee</flux:table.column>
                <flux:table.column>Answer</flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @foreach ($runawayRows as $row)
                    @php [$runaway, $check] = [$row['worker'], $row['check']]; @endphp
                    <flux:table.row :key="'runaway-'.$runaway->id">
                        <flux:table.cell>
                            <flux:link :href="route('labour.workers.show', $runaway)" wire:navigate variant="subtle" class="font-medium">{{ $runaway->name }}</flux:link>
                            <flux:text size="sm">{{ $runaway->passport_no }}</flux:text>
                        </flux:table.cell>
                        @unless ($oneContractor)
                            <flux:table.cell class="cell-wrap">{{ $runaway->contractor?->name ?? '—' }}</flux:table.cell>
                        @endunless
                        <flux:table.cell>{{ $runaway->nationality }}</flux:table.cell>
                        <flux:table.cell align="end" class="tabular">{{ $fees[$runaway->nationality] ?? '—' }}</flux:table.cell>
                        <flux:table.cell>
                            @if ($check)
                                <flux:badge size="sm" :color="$check->badge()['color']" inset="top bottom">{{ $check->badge()['label'] }}</flux:badge>
                                <flux:text size="sm">{{ $check->note($runaway) }}</flux:text>
                            @else
                                <flux:badge size="sm" color="zinc" inset="top bottom">Not asked yet</flux:badge>
                            @endif
                        </flux:table.cell>
                    </flux:table.row>
                @endforeach
            </flux:table.rows>
        </flux:table>
    </flux:card>
@endif
