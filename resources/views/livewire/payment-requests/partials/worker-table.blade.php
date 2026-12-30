{{-- One contractor's card on a new payment request (outsource-renewals.partials.contractor-tables, inside its checkbox
     group): its tick-all, then a row a worker of a renewal, or a green card replacement, with what the payment is worked out from. $varies: an amount
     box for each worker ticked ($tickedIds), at workerAmounts.{ID} --}}
@php
    $plks = $kind === 'plks';
    $replacements = $kind === 'replacement';
    $fomema = in_array($purpose, \App\Models\PaymentRequest::FOMEMA_PURPOSES, true);
@endphp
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
        @unless ($replacements)
            <flux:table.column>New passport no.</flux:table.column>
        @endunless
        @if ($replacements)
            <flux:table.column>Workorder no.</flux:table.column>
            <flux:table.column>Reason</flux:table.column>
        @elseif ($plks)
            <flux:table.column>Renewal</flux:table.column>
            <flux:table.column>Nationality</flux:table.column>
            <flux:table.column align="end">Year of renewal</flux:table.column>
        @elseif ($fomema)
            <flux:table.column>Date of birth</flux:table.column>
            <flux:table.column>FOMEMA</flux:table.column>
        @endif
        @if ($varies)
            <flux:table.column>Amount (RM)</flux:table.column>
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
                @unless ($replacements)
                    <flux:table.cell>{{ $worker->new_passport_no ?? '—' }}</flux:table.cell>
                @endunless
                @if ($replacements)
                    <flux:table.cell>
                        <flux:link :href="route('green-cards.show', $worker)" variant="ghost" target="_blank">{{ $worker->workorder_no }}</flux:link>
                    </flux:table.cell>
                    <flux:table.cell>{{ $worker->reasonLabel() }}</flux:table.cell>
                @elseif ($plks)
                    <flux:table.cell>
                        <flux:link :href="route('renewals.show', $worker->renewal)" variant="ghost" target="_blank">{{ $worker->renewal->workorder_no }}</flux:link>
                        @if ($purpose === 'lanjutan' && $worker->renewal->isSpecialPass())
                            <flux:text size="sm">Special Pass</flux:text>
                        @endif
                    </flux:table.cell>
                    <flux:table.cell>{{ $worker->nationality }}</flux:table.cell>
                    <flux:table.cell align="end" class="tabular">{{ $worker->renewal_year ?? '—' }}</flux:table.cell>
                @elseif ($fomema)
                    <flux:table.cell>{{ $worker->date_of_birth?->format('d M Y') ?? '—' }}</flux:table.cell>
                    <flux:table.cell class="cell-wrap">
                        <flux:badge size="sm" :color="$worker->fomemaColor()" :inset="$worker->fomemaDetail() ? null : 'top bottom'">{{ $worker->fomemaLabel() }}</flux:badge>
                        @if ($detail = $worker->fomemaDetail())
                            <flux:text size="sm">{{ $detail }}</flux:text>
                        @endif
                    </flux:table.cell>
                @endif
                @if ($varies)
                    <flux:table.cell class="appeal-amount-cell">
                        @include('livewire.payment-requests.partials.amount-box', ['id' => $worker->id])
                    </flux:table.cell>
                @endif
            </flux:table.row>
        @endforeach
    </flux:table.rows>
</flux:table>
