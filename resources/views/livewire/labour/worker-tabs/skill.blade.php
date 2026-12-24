{{-- Skill tab: trade and skill accreditation (SKK) and CIDB Green Card --}}
@php
    $greenCardTone = \App\Models\Contractor::expiryTone($worker->green_card_expires_at);
    [$greenCardColor, $greenCardState] = match (true) {
        ! $worker->green_card_expires_at => ['zinc', 'Not registered'],
        $greenCardTone === 'expired' => ['red', 'Expired'],
        $greenCardTone === 'soon' => ['amber', 'Expiring'],
        default => ['green', 'Valid'],
    };
@endphp

<flux:card size="sm" class="table-card">
    @php $trades = $worker->trades; @endphp
    <div>
        <flux:heading>Trade and skill</flux:heading>
        <flux:text class="card-header-text">Each of the worker's trades, with its CIDB skill competency certificate (SKK) once accredited.</flux:text>
    </div>

    <flux:table bleed container:class="directors-table" class="table-compact">
        <flux:table.columns>
            <flux:table.column>Work trade</flux:table.column>
            <flux:table.column>Skill certificate (SKK)</flux:table.column>
            <flux:table.column>Date accredited</flux:table.column>
            <flux:table.column>Certificate no.</flux:table.column>
        </flux:table.columns>

        <flux:table.rows>
            @forelse ($trades as $trade)
                <flux:table.row :key="'trade-'.$trade->id">
                    <flux:table.cell variant="strong">{{ $trade->label() }}</flux:table.cell>
                    <flux:table.cell>
                        <flux:badge size="sm" inset="top bottom" :color="$trade->isAccredited() ? 'green' : 'zinc'">{{ $trade->isAccredited() ? 'Accredited' : 'Not accredited' }}</flux:badge>
                    </flux:table.cell>
                    <flux:table.cell>{{ $trade->accredited_at?->format('d M Y') ?? '—' }}</flux:table.cell>
                    <flux:table.cell>{{ $trade->certificate_no ?? '—' }}</flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="4">
                        <div class="table-empty">
                            <flux:heading>No trade on record</flux:heading>
                            <flux:text>Each trade the worker has shows here, with its skill certificate once accredited.</flux:text>
                        </div>
                    </flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>
</flux:card>

<flux:card size="sm">
    <div class="card-header">
        <div>
            <flux:heading>CIDB Green Card</flux:heading>
            <flux:text class="card-header-text">CIDB registration for construction personnel, needed to work on site.</flux:text>
        </div>
    </div>
    <div>
        <div>
            <flux:text>Status</flux:text>
            <flux:badge size="sm" :color="$greenCardColor">{{ $greenCardState }}</flux:badge>
        </div>

        <div>
            <flux:text>Expiry</flux:text>
            <x-expiry-date :date="$worker->green_card_expires_at" field />
        </div>
    </div>
</flux:card>
