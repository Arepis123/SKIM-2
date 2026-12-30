{{-- A renewal's Payment Requests tab, PLKS or outsource, a green card replacement's or a VDR batch's: its requests ($payments), only listed. They are asked for, paid
     and cancelled in Payment Requests of its module, where a reference opens; $requestFor: a button to ask for one, for this
     purpose first, with the renewal ($renewal) chosen, or null for none; $none: what to say while there is none --}}
@php $module = $renewal instanceof \App\Models\VdrBatch ? 'vdr' : 'renewal'; @endphp
<flux:card size="sm" class="table-card">
    <div class="card-header">
        <div>
            <flux:heading>Payment requests</flux:heading>
            <flux:text class="card-header-text">What CLAB pays out for {{ $renewal instanceof \App\Models\GreenCardReplacement ? 'it' : 'its workers' }}. Asked for, paid and cancelled in <flux:link :href="\App\Models\PaymentRequest::pageIn($module, 'index')" wire:navigate>Payment Requests</flux:link>.</flux:text>
        </div>
        @if ($requestFor)
            <flux:button size="sm" :href="$renewal->paymentPage($requestFor)" wire:navigate>New payment request</flux:button>
        @endif
    </div>

    <flux:table bleed container:class="directors-table" class="table-compact">
        <flux:table.columns>
            <flux:table.column>Reference no.</flux:table.column>
            <flux:table.column>For</flux:table.column>
            <flux:table.column>Workers</flux:table.column>
            <flux:table.column align="end">Amount</flux:table.column>
            <flux:table.column>Status</flux:table.column>
            <flux:table.column>Requested</flux:table.column>
        </flux:table.columns>

        <flux:table.rows>
            @forelse ($payments as $request)
                <flux:table.row :key="'pr-'.$request->id" class="hover-row">
                    <flux:table.cell variant="strong">
                        <flux:link :href="$request->page()" variant="ghost" wire:navigate>{{ $request->reference_no }}</flux:link>
                    </flux:table.cell>
                    <flux:table.cell>
                        {{ $request->purposeLabel() }}
                        @if ($contractorName = $request->contractorName())
                            <flux:text size="sm">{{ $contractorName }}</flux:text>
                        @endif
                    </flux:table.cell>
                    <flux:table.cell class="cell-wrap">
                        {{ $request->workers_count }}: {{ $request->lines->take(2)->pluck('name')->join(', ') }}{{ $request->lines->count() > 2 ? ' and '.($request->lines->count() - 2).' more' : '' }}
                    </flux:table.cell>
                    <flux:table.cell align="end" class="tabular">
                        {{ $request->amountLabel() }}
                        <flux:text size="sm">{{ $request->amountDetail() }}</flux:text>
                    </flux:table.cell>
                    <flux:table.cell class="cell-wrap">
                        @include('livewire.payment-requests.partials.status')
                    </flux:table.cell>
                    <flux:table.cell>
                        {{ $request->requested_by }}
                        <flux:text size="sm">{{ $request->created_at->format('d M Y') }}</flux:text>
                    </flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="6">
                        <div class="table-empty">
                            <flux:heading>No payment requests yet</flux:heading>
                            <flux:text>{{ $none }}</flux:text>
                        </div>
                    </flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>
</flux:card>
