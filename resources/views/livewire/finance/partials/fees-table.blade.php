{{-- The fees on a payment advice or receipt ($of), under whom each is paid to, with what they come to --}}
<flux:card size="sm" class="table-card">
    <flux:heading>Fees</flux:heading>
    <flux:table bleed container:class="directors-table" class="table-compact">
        <flux:table.columns>
            <flux:table.column>Paid to</flux:table.column>
            <flux:table.column>Fee</flux:table.column>
            <flux:table.column align="end">Amount (RM)</flux:table.column>
            <flux:table.column align="end">SST (RM)</flux:table.column>
            <flux:table.column align="end">Total (RM)</flux:table.column>
        </flux:table.columns>

        <flux:table.rows>
            @foreach ($of->linesByPayee() as $group)
                @foreach ($group['lines'] as $line)
                    <flux:table.row :key="'line-'.$line->fee">
                        <flux:table.cell variant="strong">{{ $loop->first ? $group['payee'] : '' }}</flux:table.cell>
                        <flux:table.cell>{{ $line->label() }}{{ $line->description ? ': '.$line->description : '' }}</flux:table.cell>
                        <flux:table.cell align="end" class="tabular">{{ $rm($line->amount) }}</flux:table.cell>
                        <flux:table.cell align="end" class="tabular">{{ (float) $line->sst ? $rm($line->sst) : '–' }}</flux:table.cell>
                        <flux:table.cell align="end" class="tabular">{{ $rm($line->total()) }}</flux:table.cell>
                    </flux:table.row>
                @endforeach
            @endforeach
            {{-- As on the printed receipt: an insurer's SST is before service tax, which is CLAB's own --}}
            @foreach (array_filter([
                'Total before service tax' => $rm($of->amount),
                'Service tax @ '.$of->sstRate().'%' => $rm($of->sst),
                'Discount: '.$of->discount_reason => (float) $of->discount ? '−'.$rm($of->discount) : null,
                'Total' => $rm($of->total),
            ]) as $label => $amount)
                <flux:table.row :key="'total-'.$loop->index">
                    <flux:table.cell colspan="4" :variant="$loop->last ? 'strong' : null">{{ $label }}</flux:table.cell>
                    <flux:table.cell :variant="$loop->last ? 'strong' : null" align="end" class="tabular">{{ $amount }}</flux:table.cell>
                </flux:table.row>
            @endforeach
        </flux:table.rows>
    </flux:table>
</flux:card>
