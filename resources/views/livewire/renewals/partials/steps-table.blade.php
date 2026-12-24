{{-- Steps ticked on a renewal's page, or recorded worker by worker: where each stands, by whom and when. Read only.
     rows: [label, status: [label, colour], by, date, comment], in order; a comment column only if one has a comment. --}}
@php $withComments = collect($rows)->contains(fn ($row) => $row['comment'] ?? null); @endphp
<flux:card size="sm" class="table-card">
    <div class="card-header">
        <div>
            <flux:heading>{{ $heading }}</flux:heading>
            <flux:text class="card-header-text">{{ $text }}</flux:text>
        </div>
    </div>

    <flux:table bleed container:class="directors-table" class="table-compact">
        <flux:table.columns>
            <flux:table.column>Step</flux:table.column>
            <flux:table.column>Status</flux:table.column>
            <flux:table.column>Done by</flux:table.column>
            <flux:table.column>Date</flux:table.column>
            @if ($withComments)
                <flux:table.column>Comment</flux:table.column>
            @endif
        </flux:table.columns>

        <flux:table.rows>
            @foreach ($rows as $row)
                <flux:table.row :key="str($heading.' '.$row['label'])->slug()->toString()">
                    <flux:table.cell variant="strong">{{ $loop->iteration }}. {{ $row['label'] }}</flux:table.cell>
                    <flux:table.cell>
                        <flux:badge size="sm" :color="$row['status'][1]" inset="top bottom">{{ $row['status'][0] }}</flux:badge>
                    </flux:table.cell>
                    <flux:table.cell>{{ $row['by'] ?? '—' }}</flux:table.cell>
                    <flux:table.cell class="tabular">{{ $row['date'] ?? '—' }}</flux:table.cell>
                    @if ($withComments)
                        <flux:table.cell class="cell-wrap">{{ $row['comment'] ?? '—' }}</flux:table.cell>
                    @endif
                </flux:table.row>
            @endforeach
        </flux:table.rows>
    </flux:table>
</flux:card>
