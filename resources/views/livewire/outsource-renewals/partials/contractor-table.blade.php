{{-- One contractor's card in livewire.outsource-renewals.partials.contractor-tables, inside its checkbox group: the
     contractor's tick-all with how many workers beside the name, then a row a worker: passport, new passport (if any),
     date of birth and where FOMEMA stands --}}
<div class="card-header contractor-card-header">
    <flux:field variant="inline">
        <flux:checkbox.all />
        <flux:label>{{ $group['name'] }} <span class="beside-name">{{ $group['workers']->count() }} {{ str('worker')->plural($group['workers']->count()) }}</span></flux:label>
    </flux:field>
</div>

<flux:table bleed container:class="directors-table" class="table-compact">
    <flux:table.columns>
        <flux:table.column class="check-col"><span class="sr-only">Ticked</span></flux:table.column>
        <flux:table.column>Worker</flux:table.column>
        <flux:table.column>Passport no.</flux:table.column>
        <flux:table.column>New passport no.</flux:table.column>
        <flux:table.column>Date of birth</flux:table.column>
        <flux:table.column>FOMEMA</flux:table.column>
        @if ($amounts ?? false)
            <flux:table.column>Appeal amount (RM)</flux:table.column>
        @endif
    </flux:table.columns>

    <flux:table.rows>
        @foreach ($group['workers'] as $worker)
            <flux:table.row :key="'tick-'.$worker->id">
                <flux:table.cell class="check-col">
                    <flux:checkbox :value="(string) $worker->id" :aria-label="'Tick '.$worker->name" />
                </flux:table.cell>
                <flux:table.cell variant="strong">{{ $worker->name }}</flux:table.cell>
                <flux:table.cell>{{ $worker->passport_no }}</flux:table.cell>
                <flux:table.cell>{{ $worker->new_passport_no ?? '—' }}</flux:table.cell>
                <flux:table.cell>{{ $worker->date_of_birth?->format('d M Y') ?? '—' }}</flux:table.cell>
                <flux:table.cell class="cell-wrap">
                    <flux:badge size="sm" :color="$worker->fomemaColor()" :inset="$worker->fomemaDetail() ? null : 'top bottom'">{{ $worker->fomemaLabel() }}</flux:badge>
                    @if ($detail = $worker->fomemaDetail())
                        <flux:text size="sm">{{ $detail }}</flux:text>
                    @endif
                </flux:table.cell>
                @if ($amounts ?? false)
                    <flux:table.cell class="appeal-amount-cell">
                        @if (in_array((string) $worker->id, $tickedIds, true))
                            <flux:input size="sm" wire:model.live.debounce.400ms="appealAmounts.{{ $worker->id }}" type="number" step="0.01" min="0"
                                placeholder="0.00" :aria-label="'Appeal amount for '.$worker->name.' (RM)'" />
                        @else
                            <flux:text>—</flux:text>
                        @endif
                    </flux:table.cell>
                @endif
            </flux:table.row>
        @endforeach
    </flux:table.rows>
</flux:table>
