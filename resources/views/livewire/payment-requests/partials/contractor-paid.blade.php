{{-- A new PLKS FOMEMA request: what the contractor paid it with, as it pays before CLAB does (the user, 29 Dec 2026): a CLAB
     receipt still covering workers, or e-CLAB's receipt no., which SKIM can't check --}}
@php
    $covers = $purpose === 'fomema' ? 'FOMEMA medical' : 'FOMEMA appeal';
    $receipts = $this->receipts;
@endphp
<flux:card size="sm">
    <flux:heading>Paid by the contractor</flux:heading>
    <flux:text class="card-header-text">The contractor pays for its workers' FOMEMA first: a request needs the receipt.</flux:text>

    <div class="form-grid card-form">
        <flux:radio.group wire:model.live="paidThrough" variant="segmented" label="Paid with">
            @foreach (\App\Livewire\PaymentRequests\Create::PAID_THROUGH as $key => $label)
                <flux:radio :value="$key" :label="$label" wire:key="paid-{{ $key }}" />
            @endforeach
        </flux:radio.group>

        @if ($paidThrough === 'eclab')
            <flux:field>
                <flux:label>e-CLAB receipt no.</flux:label>
                <flux:input wire:model.live.blur="eclabReceiptNo" />
                @if ($this->eclabReceiptUses->isNotEmpty())
                    <flux:description>Already on {{ $this->eclabReceiptUses->map(fn ($request) => "{$request->reference_no} ({$request->workers_count} ".str('worker')->plural($request->workers_count).')')->join(', ', ' and ') }}: check that it covers these workers too.</flux:description>
                @endif
                <flux:error name="eclabReceiptNo" />
            </flux:field>
        @elseif ($receipts->isNotEmpty())
            <flux:field>
                <flux:label>Receipt</flux:label>
                <flux:select wire:model.live="receiptId" variant="listbox" placeholder="Choose the receipt">
                    @foreach ($receipts as $receipt)
                        <flux:select.option :value="(string) $receipt->id" wire:key="receipt-{{ $receipt->id }}">{{ $receipt->receipt_no }} · {{ $receipt->received_on->format('d M Y') }} · {{ \App\Models\PaymentRequest::leftLabel($receipt, $purpose) }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:error name="receiptId" />
            </flux:field>
        @endif
    </div>

    @if ($paidThrough === 'receipt' && $receipts->isEmpty())
        <div class="worker-callout">
            <flux:callout color="amber" icon="triangle-exclamation-point" heading="No receipt to use"
                :text="'No receipt of the last '.\App\Models\PaymentRequest::RECEIPT_MONTHS.' months for this contractor has a '.$covers.' fee still to use. Once it pays, Finance issue the receipt, and it can be chosen here.'" />
        </div>
        <flux:error name="receiptId" />
    @endif
</flux:card>
